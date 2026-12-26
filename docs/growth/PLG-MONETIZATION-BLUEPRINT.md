# VentureX + V Office — CRO & Viral PLG Monetization Blueprint

**Owner:** Revenue / Growth · **Target release:** VentureX ERP & CRM v2.7+
**Core hook:** $1.00 Activation Pass (5 days) → $1.99 repeatable passes (hard 30-day DB cap) → flat-rate organizational plans ($39 / $89 / $179 per month, zero per-seat tax).
**Guardrail:** trial expiry, downgrade, refund and cancellation NEVER delete tenant records. Every number below maps to an existing config key or a copy-ready addition in `config/plans.php`.

---

## 1. Competitive pricing math (psychology + hard numbers)

Published list prices used as 2026 benchmarks (verify at campaign launch):
- **Bitrix24 Cloud:** flat per organization — Basic $69/mo monthly ($49 annual, 5 users), Standard $144/mo monthly ($99 annual, 50 users), Professional $289/mo monthly ($199 annual, 100 users).
- **Zoho One:** All-Employee $37/employee/mo billed annually ($45 monthly; $30 first-year promo) OR Flexible User $67/user/mo annual ($90 monthly). Every payroll employee must be licensed on All-Employee.
- **Salesforce + Slack:** Starter Suite $25/user/mo **includes Slack**; Pro Suite $100/user/mo + Slack Pro ≈ $8.75/user/mo = **$108.75/user/mo**.

### Monthly cost by team size (USD)

| Team size | VentureX Starter $39 | VentureX Growth $89 | VentureX Scale $179 | Bitrix24 (monthly / annual) | Zoho One All-Employee (annual) | Salesforce Starter + Slack | Salesforce Pro + Slack |
|---|---|---|---|---|---|---|---|
| 3 users | $39 ($13.00/user) | $89 ($29.67/user) | $179 ($59.67/user) | $69 / $49 (Basic) | $111 ($37/user) | $75 ($25/user) | $326.25 |
| 10 users | **$39 ($3.90/user)** | $89 ($8.90/user) | $179 ($17.90/user) | $144 / $99 (Standard) | $370 ($37/user) | $250 ($25/user) | $1,087.50 |
| 50 users | Growth wins | **$89 ($1.78/user)** | $179 ($3.58/user) | $144 / $99 (Standard) | $1,850 ($37/user) | $1,250 ($25/user) | $5,437.50 |
| 100 users | — | Growth covers ≤50 | **$179 ($1.79/user)** | $289 / $199 (Professional) | $3,700 ($37/user) | $2,500 ($25/user) | $10,875 |

### Savings headlines (use verbatim in ROI lock modals)
- **10-person team on Starter ($39/mo):** **73% cheaper than Zoho One** ($370), **84% cheaper than Salesforce Starter + Slack** ($250), **73% cheaper than Bitrix24 Standard monthly** ($144).
- **50-person team on Growth ($89/mo):** **95% cheaper than Zoho One** ($1,850), **93% cheaper than Salesforce Starter + Slack** ($1,250), **38% cheaper than Bitrix24 Standard** ($144) — while adding full ERP accounting, multi-warehouse FIFO, HR attendance and 50 robots that Bitrix24 Standard does not include.
- **100-person team on Scale ($179/mo):** **95% cheaper than Zoho One** ($3,700), **93% cheaper than Salesforce Starter + Slack** ($2,500), **38% cheaper than Bitrix24 Professional** ($289), **98% cheaper than Salesforce Pro + Slack** ($10,875).
- **3-year TCO at 50 seats:** VentureX Growth **$3,204** vs Bitrix24 Standard annual $3,564, Zoho One $66,600, Salesforce Starter $45,000, Salesforce Pro + Slack $195,750.

**Why the flat-rate hook converts:** buyers mentally price per seat. Showing "$89/mo for 50 people — $1.78 per person" removes the *seat tax anxiety* that makes Zoho One and Salesforce feel like a hiring penalty. The $1.00 entry removes card-friction and approval friction (expense reports rarely require sign-off for $1).

### Offer 1 — 30-Day Trial Credit Rebate (already live)
`config/plans.php`: `rebate_percent => 100`; `TrialEntitlementService::syncRebate()` / `applyRebate()`; table `trial_credit_rebates`.
- Max trial spend is **$1.00 + 4 × $1.99 = $8.96** (5 + 7 + 7 + 7 + 4 = 30 cumulative days, DB-enforced).
- 100% of every pass is credited and applied to the first paid month: Growth first month **$89.00 − $8.96 = $80.04**; Starter **$39.00 − $8.96 = $30.04**; Scale **$179.00 − $8.96 = $170.04**.
- **Psychology:** "Your trials were free, not a sunk cost" — removes the fear of paying twice and raises Day-28 conversion.

### Offer 2 — VentureX + V Office All-In-One Founders Bundle
`config/plans.php`: `bundles.founders_bundle` (Scale + V Office workspace pack + priority onboarding + annual lock-in).
- **Anchor price:** Scale $179/mo + V Office workplace pack (indicative $49/mo) + priority onboarding ($299 one-time) = **$227/mo + $299**.
- **Bundle price:** **$199/mo billed annually ($2,388/yr)** — save $336/yr vs monthly components and waive the $299 onboarding fee (total first-year value $3,023).
- **Copy:** *"One invoice. ERP + CRM + Workplace. 100+ seats, 1 TB, unlimited robots. Lock $199/mo for 12 months."*
- **Target:** 25–100 employee organizations comparing Bitrix24 Professional ($289/mo) + separate payroll/inventory tools.

### Offer 3 — Pay-As-You-Grow Add-on Packs
`config/plans.php`: `bundles.addon_packs` — 25 GB Storage **$9**, 1,000 AI Credits **$15**, 25 Robots **$19**.
- **Psychology:** packs are priced *below* the equivalent competitor seat: 25 GB for $9 vs Bitrix24 storage upgrade tiers; 1,000 AI credits for $15 = $0.015/credit vs paying for a whole extra Salesforce seat ($25/mo) just to try automation.
- **Rule:** packs never unlock core compliance features; they expand capacity only, so the upscale path to Growth/Scale stays clean. No pack ever removes or locks existing data.

### Offer 4 — Annual Lock-In Price Guarantee
`config/plans.php`: `bundles.annual_guarantee`; checkbox `annual` in `resources/views/billing/growth.blade.php`; `TrialEntitlementService::activatePaidPlan()` sets 12-month `ends_at`.
- **Offer:** pay 10 months, get 12 ("2 months free" = 16.7% discount) OR keep monthly price locked for 12 months with no rate hike.
- **Economics:** Growth $89 × 10 = **$890/yr** (vs $1,068 monthly); Scale $179 × 10 = **$1,790/yr** (vs $2,148 monthly).
- **Trust line:** *"Your flat rate is frozen for 12 months. Your records remain yours even if you cancel."*

---

## 2. Six customer-led viral marketing loops

| # | Loop | Codebase hook | Reward / math |
|---|---|---|---|
| 1 | **Powered-By Viral Footers** | `resources/views/sales/quotations/pdf.blade.php`, `resources/views/sales/invoices/pdf.blade.php` (live); `config('plans.plg.viral_footer_text')` | Every quote/invoice sent to a customer carries *"Powered by VentureX ERP & CRM — Get your $1 pass"*. Click → $1 Activation Pass; sender receives **$10 credit** (`referral_sender_reward_usd`) or 5 GB storage. 20 invoices/mo × 3% click = 0.6 new $1 passes/mo/account; 1,000 accounts = 600 passes/mo at $0 CAC. |
| 2 | **Two-Sided Referral Rewards** | `Referral` model, `TrialEntitlementService::createReferral()`, `/billing/referrals` POST, billing Growth widget | Sender **$10 credit / 1,000 AI credits / 25 GB**; friend **$10 off first month or 2 free months** on $1 pass activation. Break-even CAC: $20 for a customer worth $89–$179/mo = **<1 month payback** at 100% 12-month retention. |
| 3 | **B2B Supplier / Client Network Effect** | `VendorPortalInvite`, `/billing/vendor-invites` POST (`document_type = purchase_order`), one-click invite on POs/invoices | Every PO/invoice is a distribution event to a real business. Supplier joins a free Vendor Portal inside VentureX/V Office → sees orders, submits invoices, joins chat → converts to $1 pass. 10 POs/mo × 5 suppliers = 50 warm B2B impressions/mo per account. |
| 4 | **Template Marketplace with Embedded Referral Code** | `TemplateListing`, `/billing/templates` POST, `template_referral_code_prefix => 'VX-REF'` | Power users publish CRM pipelines, robots, SOPs; every template export includes `VX-REF-...`. 100 installs × 8% activation = 8 $1 passes + 8 × $10 sender rewards; publisher builds recurring credit balance. |
| 5 | **V Office External Guest Chat & Booking Links** *(next sprint wiring)* | Reuse `config('plans.plg.viral_footer_text')` on guest chat header, web-form footer and booking confirmation | Guest sees *"Powered by V Office — start your $1 pass"*. Same $10 two-sided reward via `Referral` table; no new tables needed. |
| 6 | **ROI Lock Modals → Shareable Savings Card** *(next sprint wiring)* | `config('plans.feature_roi')` already renders per-feature dollar savings in `billing/growth.blade.php` | Every locked feature shows *"Save ~$180/mo on payroll"* + *"Send this savings estimate to your boss / teammate"* button that prefills the referral link — turns upgrade friction into an internal champion loop. |

**Loop economics (illustrative 1,000 active trial accounts/month):** 30% send ≥1 invoice/quote → 300 accounts × 15 documents = 4,500 external impressions/mo. At 4% footer CTR = 180 $1 passes ($180 revenue), plus 12% PO → Vendor Portal activation = 36 supplier workspaces, plus 8% referral conversion = 24 paid plans at blended $89 = **$2,136 new MRR from zero paid ads**.

---

## 3. Exact UI micro-copy & funnel scripts

### A. $1.00 Activation Checkout (`/billing/growth` → `billing.trial.activate`)
> **Start with $1.00. Keep every record you enter.**
> 5 days of full VentureX CRM + tasks + team chat for 3 people. 500 contacts, 2 GB, 10 AI credits.
> **No card required to try** — activate with UPI / wallet / card / manual owner setup, and we never charge you automatically. No auto-renewal. Your data is never deleted when your trial ends.
> **Button:** `Activate my $1 Pass →`
> **Reassurance line:** `100% of this $1 is credited back when you choose a monthly plan.`

### B. Day 5 → $1.99 Extension Nudge (`countdownBanner()` / `day5_copy`)
> **Day 5: your $1 Pass ends today. Don't lose momentum — or your data.**
> Extend for **$1.99** and keep working. Every contact, quotation, task and chat message stays exactly where you left it.
> Locked until you upgrade: Multi-Warehouse ERP, Payroll, SPA, Gantt/Scrum, Webhooks.
> **Button:** `Extend 7 days for $1.99` · **Secondary:** `See flat-rate plans from $39/mo`
> **Config key:** `plans.tiers.trial_0a.day5_copy`

### C. Day 28 → Full Upscale Conversion Offer (`day28_copy`, rebate applied)
> **Day 28: your 30-day trial cap is almost here. Time to grow, not restart.**
> You've spent **$8.96** on trial passes — we credit **100% ($8.96)** to your first full month.
> - **Starter $39/mo** → first month **$30.04** (10 users, 25 GB, 5 pipelines)
> - **Growth $89/mo** → first month **$80.04** (50 users, full ERP + multi-warehouse, 50 robots)
> - **Scale $179/mo** → first month **$170.04** (unlimited users, 1 TB, unlimited robots & SPA)
> **No per-seat tax. Annual lock-in available. Your data is never deleted.**
> **Config keys:** `plans.tiers.trial_0b.day28_copy`, `plans.rebate_percent`, `plans.bundles.annual_guarantee`

### D. In-App Referral & "Earn Free Months" Widget (`billing/growth.blade.php`)
> **Earn free months by inviting businesses like yours.**
> Share your link `VX-REF-XXXX`. When a friend activates a **$1 Pass**, you get **$10 credit** (or 1,000 AI credits / 25 GB storage) and they get **$10 off** their first month.
> 3 friends = **$30 credit** → nearly a free Starter month. 9 friends = **$90 credit** → a free Growth month.
> **Button:** `Copy my invite link` · **Input:** friend's email → `Send invite`

### E. One-Click Vendor Portal Invite (POs & invoices)
> **Send this PO to your supplier — they can join your free Vendor Portal in one click.**
> No email threads, no portal fees, no per-seat charges for vendors. Your supplier sees live order status and can submit their invoice directly into your ERP.

---

## 4. Execution checklist (already wired in v2.7+)

- [x] `config/plans.php` — tiers, caps, 100% rebate, bundles, add-ons, referral rewards, ROI copy.
- [x] `TrialEntitlementService` — DB cap of 30 cumulative days, non-destructive upscale, rebate ledger, referrals, templates, vendor invites.
- [x] `PlgBillingController` — billing UI, Stripe/Razorpay activation, HMAC-verified idempotent Razorpay webhook (`billing_events`).
- [x] `resources/views/billing/growth.blade.php` — countdown banner, ROI lock modals, rebate card, referral widget, vendor/template forms.
- [x] `resources/views/sales/quotations/pdf.blade.php` & `invoices/pdf.blade.php` — viral footers.
- [x] `tests/Feature/VenturexPhases234Test.php` — 7 tests / 87 assertions covering cap, rebate, webhook idempotency, tenant isolation, routes.
- [ ] Sprint next: extend viral footer to web forms, booking links and V Office external guest chat; add shareable ROI savings card.
