<x-layouts.app title="Billing &amp; Growth" :breadcrumbs="[['label' => 'Settings'], ['label' => 'Billing & Trial Extension']]">
    @if (! $banner['paid'])
        <div class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">
            <p class="font-bold">Trial status — {{ $banner['days_remaining'] }} day(s) left ({{ $banner['cumulative_trial_days'] }} / {{ $banner['cap_days'] }} cumulative trial days)</p>
            <p class="mt-1">{{ $banner['message'] }}</p>
        </div>
    @endif

    <div class="mt-6 grid gap-6 lg:grid-cols-3">
        @foreach ($tiers as $key => $tier)
            <div class="card">
                <h3 class="text-base font-bold text-ink-900 dark:text-ink-50">{{ $tier['name'] }} — ${{ number_format($tier['price_usd'], 2) }}</h3>
                @isset($tier['days'])
                    <p class="mt-1 text-xs text-ink-500">{{ $tier['days'] }} days · {{ $tier['repeatable'] ? 'Repeatable up to 30 cumulative trial days' : 'One-time activation' }}</p>
                @endisset
                <ul class="mt-3 space-y-1 text-xs text-ink-600 dark:text-ink-300">
                    @foreach ($tier['features'] as $feature)
                        <li>✓ {{ ucwords(str_replace('_', ' ', $feature)) }}</li>
                    @endforeach
                    @foreach ($tier['locks'] ?? [] as $locked)
                        <li class="text-ink-400">○ {{ $roi[$locked]['label'] ?? ucwords(str_replace('_', ' ', $locked)) }} — {{ $roi[$locked]['roi'] ?? 'Available on higher plans' }}</li>
                    @endforeach
                </ul>
                @if (in_array($key, ['trial_0a', 'trial_0b'], true))
                    <form method="POST" action="{{ route($key === 'trial_0a' ? 'billing.trial.activate' : 'billing.trial.extend') }}" class="mt-4">
                        @csrf
                        <button class="btn-secondary">{{ $key === 'trial_0a' ? 'Start $1 Activation Pass' : 'Extend with $1.99 Pass' }}</button>
                    </form>
                    @if ($key === 'trial_0a')
                        <p class="mt-2 text-xs text-ink-500">{{ $tier['day5_copy'] }}</p>
                    @else
                        <p class="mt-2 text-xs text-ink-500">{{ $tier['day28_copy'] }}</p>
                    @endif
                @else
                    <form method="POST" action="{{ route('billing.plan.activate') }}" class="mt-4 space-y-2">
                        @csrf
                        <input type="hidden" name="plan_key" value="{{ $key }}">
                        <select name="billing_provider" class="input w-full text-xs">
                            <option value="stripe">Stripe</option>
                            <option value="razorpay">Razorpay</option>
                            <option value="manual">Manual / Owner setup</option>
                        </select>
                        <label class="flex items-center gap-2 text-xs"><input type="checkbox" name="annual" value="1"> Annual lock-in guarantee</label>
                        <button class="btn-accent">Choose {{ $tier['name'] }}</button>
                    </form>
                @endif
            </div>
        @endforeach
    </div>

    <div class="card mt-6">
        <h3 class="text-sm font-bold">Feature Lock Modals — ROI Savings</h3>
        <div class="mt-3 grid gap-3 sm:grid-cols-2">
            @foreach ($roi as $key => $info)
                <details class="rounded-lg border border-navy-200 p-3 text-xs">
                    <summary class="cursor-pointer font-semibold">{{ $info['label'] }}</summary>
                    <p class="mt-2 text-ink-500">{{ $info['roi'] }}</p>
                    <p class="mt-1 text-ink-500">Unlock with Growth ($89/mo) or Scale ($179/mo). Your data is never deleted when a feature is locked.</p>
                </details>
            @endforeach
        </div>
    </div>

    <div class="mt-6 grid gap-6 lg:grid-cols-3">
        <div class="card">
            <h3 class="text-sm font-bold">30-Day Trial Credit Rebate</h3>
            <p class="mt-2 text-xs text-ink-500">
                Credited: ${{ $rebate->credited_usd ?? '0.00' }} · Applied: ${{ $rebate->applied_usd ?? '0.00' }}
                (100% of $1.00 + $1.99 passes applied to your first full month).
            </p>
            <p class="mt-2 text-xs text-ink-500">{{ $bundles['annual_guarantee'] }}</p>
        </div>
        <div class="card">
            <h3 class="text-sm font-bold">In-App Referral Widget</h3>
            <form method="POST" action="{{ route('billing.referrals.store') }}" class="mt-3 space-y-2">
                @csrf
                <label class="text-xs">Your referral code<input name="referral_code" placeholder="Auto-generated if blank" class="input mt-1 w-full"></label>
                <label class="text-xs">Friend's email<input name="referred_email" type="email" class="input mt-1 w-full"></label>
                <button class="btn-secondary">Create Referral (${{ config('plans.plg.referral_sender_reward_usd') }} two-sided)</button>
            </form>
            <ul class="mt-2 space-y-1 text-xs text-ink-500">
                @foreach ($referrals as $ref)
                    <li>{{ $ref->referral_code }} — {{ $ref->status }}</li>
                @endforeach
            </ul>
        </div>
        <div class="card">
            <h3 class="text-sm font-bold">Vendor Portal Invite &amp; Template Marketplace</h3>
            <form method="POST" action="{{ route('billing.vendor-invites.store') }}" class="mt-3 space-y-2">
                @csrf
                <input type="hidden" name="document_type" value="purchase_order">
                <label class="text-xs">Vendor Email<input name="vendor_email" type="email" required class="input mt-1 w-full"></label>
                <button class="btn-secondary">One-Click Vendor Invite</button>
            </form>
            <form method="POST" action="{{ route('billing.templates.store') }}" class="mt-3 space-y-2 border-t border-navy-200 pt-3">
                @csrf
                <label class="text-xs">Template Slug<input name="slug" required class="input mt-1 w-full"></label>
                <label class="text-xs">Title<input name="title" required class="input mt-1 w-full"></label>
                <label class="text-xs">Referral Code<input name="referral_code" class="input mt-1 w-full"></label>
                <button class="btn-accent">Publish Template</button>
            </form>
        </div>
    </div>

    <div class="mt-6 text-center text-xs text-ink-400">{{ config('plans.plg.viral_footer_text') }}</div>
</x-layouts.app>
