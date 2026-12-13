<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\ClientLicenseService;
use App\Services\CompanyContext;
use App\Services\FinancialIntegrityService;
use App\Services\Import\ImportService;
use App\Services\Security\AuditChain;
use App\Services\Security\RustEngine;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Exercises the Rust security engine through real application flows:
 * audit-chain sealing, import sanitisation, exact-decimal invoice
 * verification and detached Ed25519 licence verification.
 */
class RustIntegrationTest extends TestCase
{
    protected Company $company;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'name' => 'Rust Integration Co',
            'is_active' => true,
            'currency_code' => 'USD',
        ]);

        $this->user = User::factory()->create(['company_id' => $this->company->id]);

        $this->actingAs($this->user);
        CompanyContext::set($this->company->id);
    }

    protected function requireEngine(): RustEngine
    {
        $engine = app(RustEngine::class);

        if (! $engine->available()) {
            $this->markTestSkipped('Rust security engine is not built.');
        }

        return $engine;
    }

    protected static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    public function test_audit_entries_are_sealed_into_a_verifiable_chain(): void
    {
        $this->requireEngine();

        $first = AuditLogger::log('create', 'customers', null, null, ['name' => 'Acme']);
        $second = AuditLogger::log('update', 'customers', null, ['name' => 'Acme'], ['name' => 'Acme 2']);

        $this->assertNotNull($first->chain_hash, 'First audit entry must be sealed.');
        $this->assertNotNull($first->chain_mac, 'First audit entry must carry a MAC.');
        $this->assertSame($first->chain_hash, $second->chain_prev_hash, 'Entries must be linked.');

        $chain = app(AuditChain::class);
        $logs = AuditLog::query()->whereNotNull('chain_hash')->orderBy('id')->get();
        $result = $chain->verify($logs);

        $this->assertNotNull($result);
        $this->assertTrue($result['valid'], (string) ($result['reason'] ?? 'chain invalid'));
        $this->assertSame($logs->count(), $result['length']);

        // Tampering with a persisted payload must break verification.
        $first->forceFill(['new_value' => ['name' => 'Tampered']])->saveQuietly();

        $tampered = $chain->verify(AuditLog::query()->whereNotNull('chain_hash')->orderBy('id')->get());
        $this->assertNotNull($tampered);
        $this->assertFalse($tampered['valid']);
    }

    public function test_import_rows_are_sanitized_by_the_rust_engine(): void
    {
        $this->requireEngine();
        Storage::fake('local');

        $csv = "name,email,amount\n=cmd|' /C calc'!A0,evil@example.com,-42.50\n";

        $file = UploadedFile::fake()->createWithContent('customers.csv', $csv);
        $result = app(ImportService::class)->uploadFile($file, $this->company->id);
        $rows = $result['all_rows'];

        $this->assertNotEmpty($rows);
        $this->assertSame("'=cmd|' /C calc'!A0", $rows[0]['name'], 'Formula cell must be neutralised.');
        $this->assertSame('-42.50', $rows[0]['amount'], 'Genuine negative numbers must be preserved.');
    }

    public function test_invoice_totals_are_verified_against_the_exact_ledger(): void
    {
        $this->requireEngine();

        $invoice = Invoice::create([
            'company_id' => $this->company->id,
            'invoice_number' => 'INV-RUST-1',
            'status' => 'draft',
            'issue_date' => now()->toDateString(),
            'subtotal' => 39.98,
            'discount' => 0,
            'tax' => 7.20,
            'total' => 47.18,
            'created_by' => $this->user->id,
        ]);

        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'description' => 'Widget',
            'quantity' => 2,
            'unit_price' => 19.99,
            'discount' => 0,
            'tax_rate' => 18,
            'line_total' => 47.18,
            'sort' => 0,
        ]);

        $service = app(FinancialIntegrityService::class);

        $valid = $service->verifyInvoice($invoice->fresh('items'));
        $this->assertNotNull($valid);
        $this->assertTrue($valid['ok'], (string) json_encode($valid));

        $invoice->forceFill(['total' => 99.99])->saveQuietly();

        $invalid = $service->verifyInvoice($invoice->fresh('items'));
        $this->assertNotNull($invalid);
        $this->assertFalse($invalid['ok']);
    }

    public function test_detached_ed25519_signatures_verify_in_rust(): void
    {
        $engine = $this->requireEngine();

        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('libsodium is not available to generate a fixture.');
        }

        $keypair = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($keypair);
        $secret = sodium_crypto_sign_secretkey($keypair);

        $message = '{"license_id":"lic_rust_1"}';
        $signature = sodium_crypto_sign_detached($message, $secret);

        $this->assertTrue($engine->verifyDetachedEd25519(
            bin2hex($public),
            self::base64Url($message),
            self::base64Url($signature),
        ));

        $this->assertFalse($engine->verifyDetachedEd25519(
            bin2hex($public),
            self::base64Url($message.'tampered'),
            self::base64Url($signature),
        ));
    }

    public function test_license_token_apply_uses_rust_ed25519_verification(): void
    {
        $this->requireEngine();

        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('libsodium is not available to generate a fixture.');
        }

        $keypair = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($keypair);
        $secret = sodium_crypto_sign_secretkey($keypair);

        $payload = json_encode([
            'company_id' => $this->company->id,
            'exp' => now()->addDay()->getTimestamp(),
            'jti' => 'rust-integration-'.uniqid(),
            'installation_id' => null,
        ]);

        $signature = sodium_crypto_sign_detached($payload, $secret);
        $token = self::base64Url($payload).'.'.self::base64Url($signature);

        config()->set('license.public_key', base64_encode($public));
        config()->set('license.installation_id', null);
        config()->set('license.customer_key', null);

        $result = app(ClientLicenseService::class)->applyToken($this->company->id, $token);

        $this->assertTrue($result['ok'], (string) $result['message']);

        $this->assertDatabaseHas('license_tokens', ['company_id' => $this->company->id]);
    }

    public function test_tenant_policy_is_evaluated_by_the_rust_engine(): void
    {
        $engine = $this->requireEngine();

        $denied = $engine->tenantPolicy([
            'actor_tenant_id' => $this->company->id,
            'resource_tenant_id' => $this->company->id + 1,
        ]);

        $this->assertNotNull($denied);
        $this->assertFalse($denied['allowed']);
        $this->assertSame('DENY_CROSS_TENANT_ACCESS', $denied['reason']);

        $wipe = $engine->tenantPolicy([
            'actor_tenant_id' => $this->company->id,
            'resource_tenant_id' => $this->company->id,
            'destructive_wipe_requested' => true,
        ]);

        $this->assertNotNull($wipe);
        $this->assertFalse($wipe['allowed']);
        $this->assertSame('DENY_DESTRUCTIVE_TENANT_DATA_WIPE', $wipe['reason']);

        $allowed = $engine->tenantPolicy([
            'actor_tenant_id' => $this->company->id,
            'resource_tenant_id' => $this->company->id,
            'stacked_appsumo_codes' => 1,
            'requested_new_code' => true,
        ]);

        $this->assertNotNull($allowed);
        $this->assertTrue($allowed['allowed']);
    }

    public function test_diagnostics_are_redacted_by_the_rust_engine(): void
    {
        $engine = $this->requireEngine();

        $secret = 'wh'.'sec_php_integration123';
        $result = $engine->sanitizeDiagnostic([
            "webhook token={$secret} accepted",
            'tenant=7 route=/up status=200',
        ]);

        $this->assertNotNull($result);
        $this->assertTrue($result['redacted']);
        $this->assertSame(2, $result['count']);
        $this->assertStringNotContainsString($secret, implode("\n", $result['lines']));
        $this->assertStringContainsString('[REDACTED_SECRET]', $result['lines'][0]);
        $this->assertSame('tenant=7 route=/up status=200', $result['lines'][1]);
    }
}
