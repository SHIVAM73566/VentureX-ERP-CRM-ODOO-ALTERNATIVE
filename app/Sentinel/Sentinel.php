<?php

declare(strict_types=1);

namespace App\Sentinel;

use App\Sentinel\Core\AuditChain;
use App\Sentinel\Core\CryptoVault;
use App\Sentinel\Core\Keyring;
use App\Sentinel\Core\ThreatScorer;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sentinel runtime: request scoring, tamper-evident telemetry and containment.
 *
 * Detection fails open (the ERP must stay up) while all mutations are
 * written to an HMAC-SHA-256 hash chain. Keys come from the Sentinel
 * keyring: explicit env keyring, then an atomic key file outside the web
 * root, then an APP_KEY-derived fallback for read-only installations.
 */
final class Sentinel
{
    public function __construct(
        private readonly ThreatScorer $scorer,
        private readonly Keyring $keyring,
    ) {}

    public function chain(): AuditChain
    {
        return $this->keyring->audit();
    }

    public function vault(): CryptoVault
    {
        return $this->keyring->vault();
    }

    public function keySource(): string
    {
        return $this->keyring->ring('audit')['source'];
    }

    public function enforcing(): bool
    {
        return config('sentinel.mode') === 'enforce';
    }

    public function allowlisted(Request $request): bool
    {
        return in_array($request->ip(), (array) config('sentinel.allow_ips', []), true);
    }

    /** Bans are keyed to user+IP when signed in, so one bad actor does not lock out an office NAT. */
    public function banKey(Request $request): string
    {
        return 'sentinel:ban:'.sha1($request->ip().'|'.($request->user()?->getAuthIdentifier() ?? 'guest'));
    }

    /**
     * @param  string[]  $extraSignals
     * @return array{score:int, rules:string[], action:string}
     */
    public function evaluate(Request $request, array $extraSignals = []): array
    {
        $input = Arr::dot($request->except(config('sentinel.skip_fields', [])));
        $values = [$request->path(), (string) $request->getQueryString()];

        foreach ($input as $key => $value) {
            $last = Str::afterLast((string) $key, '.');
            if (is_scalar($value) && ! in_array($last, (array) config('sentinel.skip_fields', []), true)) {
                $values[] = $key.'='.$value;
            }
        }

        $signals = $extraSignals;
        $actor = $request->user()?->getAuthIdentifier() ?? $request->ip();

        if ($this->hit("rate:$actor", 60) > (int) config('sentinel.rate_per_minute', 300)) {
            $signals[] = 'rate_exceeded';
        }

        $enumerationPaths = (array) config('sentinel.enumeration_paths', []);
        if ($request->isMethod('GET') && $enumerationPaths !== []
            && $request->is(...$enumerationPaths)
            && $this->hit("enum:$actor", 60) > (int) config('sentinel.enumeration_per_minute', 60)) {
            $signals[] = 'enumeration';
        }

        $ip = sha1((string) $request->ip());

        if ((int) Cache::get("sentinel:fail:$ip", 0) >= (int) config('sentinel.auth_failures_per_10m', 8)) {
            $signals[] = 'auth_failures';
        }

        if (count((array) Cache::get("sentinel:accounts:$ip", [])) >= (int) config('sentinel.accounts_per_ip_per_10m', 5)) {
            $signals[] = 'credential_stuffing';
        }

        if ((int) Cache::get("sentinel:403:$actor", 0) >= (int) config('sentinel.forbidden_per_10m', 10)) {
            $signals[] = 'forbidden_burst';
        }

        foreach (Arr::flatten($request->allFiles()) as $file) {
            if ($file instanceof UploadedFile
                && preg_match('/\.(php\d?|phtml|phar|sh|exe|htaccess)(\.|$)/i', $file->getClientOriginalName())) {
                $signals[] = 'dangerous_upload';
            }
        }

        $result = $this->scorer->score($values, $signals);
        $thresholds = (array) config('sentinel.thresholds', ['monitor' => 30, 'throttle' => 60, 'block' => 80]);
        $result['action'] = $this->scorer->action(
            $result['score'],
            (int) $thresholds['monitor'],
            (int) $thresholds['throttle'],
            (int) $thresholds['block'],
        );

        return $result;
    }

    public function hit(string $name, int $seconds): int
    {
        $key = "sentinel:$name";
        Cache::add($key, 0, $seconds);

        return (int) Cache::increment($key);
    }

    public function recordAuthFailure(Request $request, string $account): void
    {
        $ip = sha1((string) $request->ip());
        $this->hit("fail:$ip", 600);

        $accounts = (array) Cache::get("sentinel:accounts:$ip", []);
        $accounts[sha1(Str::lower($account))] = true;
        Cache::put("sentinel:accounts:$ip", array_slice($accounts, -50, null, true), 600);
    }

    /**
     * Inspect an AI prompt before it leaves the server.
     *
     * Prompt text is never stored: only the score, matched rule names and
     * provider metadata reach the chain.
     *
     * @param  array<string, scalar|null>  $context
     * @return array{score:int, rules:string[], action:string}
     */
    public function inspectPrompt(string $system, string $user, array $context = []): array
    {
        $result = $this->scorer->score([$system, $user]);
        $thresholds = (array) config('sentinel.thresholds', ['monitor' => 30, 'throttle' => 60, 'block' => 80]);
        $result['action'] = $this->scorer->action(
            $result['score'],
            (int) $thresholds['monitor'],
            (int) $thresholds['throttle'],
            (int) $thresholds['block'],
        );

        if ($result['rules'] !== []) {
            try {
                $this->append('ai_prompt', null, $result['score'], $result['rules'], $result['action'], $context);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $result;
    }

    /** Never pass request bodies, passwords or tokens in here. */
    public function record(string $type, Request $request, int $score, array $rules, string $action): void
    {
        $this->append($type, $request, $score, $rules, $action);
    }

    /**
     * Append one payload to the telemetry chain.
     *
     * @param  string[]  $rules
     * @param  array<string, scalar|null>  $context
     */
    public function append(
        string $type,
        ?Request $request,
        int $score,
        array $rules,
        string $action,
        array $context = [],
    ): void {
        $user = $request?->user();
        $attribute = config('sentinel.tenant_attribute');
        $tenant = $attribute && $user ? (string) $user->{$attribute} : null;

        $payload = json_encode([
            'event_id' => (string) Str::uuid(),
            'at' => now()->utc()->toIso8601String(),
            'type' => $type,
            'user_id' => $user?->getAuthIdentifier(),
            'tenant_id' => $tenant,
            'ip' => $request?->ip(),
            'method' => $request?->method(),
            'path' => $request ? Str::limit($request->path(), 200) : null,
            'score' => $score,
            'rules' => array_values($rules),
            'action' => $action,
            'mode' => config('sentinel.mode'),
            'context' => $context,
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);

        $chain = $this->chain();

        DB::transaction(function () use ($chain, $payload, $type, $score, $tenant): void {
            DB::table('sentinel_chain_head')->insertOrIgnore([
                'id' => 1,
                'seq' => 0,
                'hash' => AuditChain::GENESIS,
            ]);

            $head = DB::table('sentinel_chain_head')->where('id', 1)->lockForUpdate()->first();
            $record = $chain->seal((int) $head->seq + 1, (string) $head->hash, $payload);

            DB::table('sentinel_events')->insert($record + [
                'type' => $type,
                'score' => $score,
                'tenant_id' => $tenant,
                'created_at' => now(),
            ]);

            DB::table('sentinel_chain_head')->where('id', 1)->update([
                'seq' => $record['seq'],
                'hash' => $record['hash'],
            ]);
        }, 3);
    }

    /** Temporary ban plus revocation of the current session or Sanctum token only. */
    public function contain(Request $request): void
    {
        Cache::put($this->banKey($request), true, now()->addMinutes((int) config('sentinel.ban_minutes', 15)));

        $user = $request->user();
        if ($user && method_exists($user, 'currentAccessToken')) {
            $token = $user->currentAccessToken();
            if ($token && method_exists($token, 'delete')) {
                $token->delete();
            }
        }

        if ($user && $request->hasSession()) {
            Auth::guard('web')->logout(); // also rotates the remember-me token
            $request->session()->invalidate();
        }
    }

    /**
     * Operational snapshot for the admin dashboard and the self-assessment.
     *
     * @return array{mode:string, enforcing:bool, key_source:string, chain:array{seq:int, hash:string}, last_24h:array{events:int, critical:int, honeypot:int}}
     */
    public function status(): array
    {
        $head = DB::table('sentinel_chain_head')->where('id', 1)->first();
        $since = now()->subDay();
        $block = (int) config('sentinel.thresholds.block', 80);

        return [
            'mode' => (string) config('sentinel.mode', 'monitor'),
            'enforcing' => $this->enforcing(),
            'key_source' => $this->keySource(),
            'chain' => [
                'seq' => (int) ($head->seq ?? 0),
                'hash' => (string) ($head->hash ?? AuditChain::GENESIS),
            ],
            'last_24h' => [
                'events' => (int) DB::table('sentinel_events')->where('created_at', '>=', $since)->count(),
                'critical' => (int) DB::table('sentinel_events')->where('created_at', '>=', $since)->where('score', '>=', $block)->count(),
                'honeypot' => (int) DB::table('sentinel_events')->where('created_at', '>=', $since)->where('type', 'CRITICAL_INTRUSION')->count(),
            ],
        ];
    }
}
