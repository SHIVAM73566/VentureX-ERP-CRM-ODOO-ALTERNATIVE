//! Billing and AppSumo policy guards for VentureX ERP & CRM.
//!
//! These helpers never store, log or print raw AppSumo codes or payment
//! secrets. They only decide whether a policy is safe and resolve endpoint
//! URLs without ever accepting a redirect to an untrusted host.

use serde::{Deserialize, Serialize};

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
pub enum BillingMode {
    Sandbox,
    Live,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct AppSumoPolicyInput {
    pub codes_to_redeem: usize,
    pub existing_redeemed_codes: usize,
    pub requires_card: bool,
    pub preserves_erp_data: bool,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct PolicyDecision {
    pub allowed: bool,
    pub reason: String,
    pub resolved_url: Option<String>,
}

fn blocked(reason: &str) -> PolicyDecision {
    PolicyDecision {
        allowed: false,
        reason: reason.to_string(),
        resolved_url: None,
    }
}

/// AppSumo redemption is card-free, capped at two stacked codes, and may
/// never delete ERP or customer data.
pub fn evaluate_appsumo_redemption(input: &AppSumoPolicyInput) -> PolicyDecision {
    const MAX_CODES: usize = 2;

    if !input.preserves_erp_data {
        return blocked("blocked: erp and customer data must never be deleted");
    }
    if input.requires_card {
        return blocked("blocked: appsumo redemption must remain card-free");
    }
    if input.codes_to_redeem == 0 {
        return blocked("blocked: at least one code is required");
    }
    if input.codes_to_redeem > MAX_CODES {
        return blocked("blocked: maximum 2 stacked appsumo codes allowed");
    }
    // saturating_add prevents an integer-overflow panic on hostile input.
    if input
        .existing_redeemed_codes
        .saturating_add(input.codes_to_redeem)
        > MAX_CODES
    {
        return blocked("blocked: maximum 2 stacked appsumo codes allowed");
    }

    PolicyDecision {
        allowed: true,
        reason: "approved: valid appsumo policy".to_string(),
        resolved_url: None,
    }
}

/// Normalise a path so it always begins with exactly one slash and contains
/// no traversal segments or control characters.
fn normalize_path(path: &str) -> Option<String> {
    let trimmed = path.trim();
    if trimmed.chars().any(char::is_control) {
        return None;
    }
    if trimmed.is_empty() {
        return Some("/".to_string());
    }

    let collapsed = format!("/{}", trimmed.trim_start_matches('/'));
    if collapsed.to_ascii_lowercase().contains("%2e%2e") {
        return None;
    }
    if collapsed.split('/').any(|part| part == "." || part == "..") {
        return None;
    }
    Some(collapsed)
}

/// Resolve a billing endpoint URL.
///
/// Live mode always returns an HTTPS URL on the configured host, even when
/// the caller supplied a mixed-case `HTTP://` scheme. Non-HTTP schemes,
/// embedded credentials, empty hosts, traversal paths and control characters
/// are rejected rather than silently passed through.
pub fn resolve_endpoint_url(base_url: &str, path: &str, mode: BillingMode) -> PolicyDecision {
    let base = base_url.trim();
    if base.is_empty() {
        return blocked("blocked: empty base url");
    }
    if base.chars().any(|c| c.is_control() || c.is_whitespace()) {
        return blocked("blocked: whitespace or control characters in base url");
    }

    let Some(scheme_end) = base.find("://") else {
        return blocked("blocked: base url must include http or https scheme");
    };

    let scheme = base[..scheme_end].to_ascii_lowercase();
    if scheme != "http" && scheme != "https" {
        return blocked("blocked: only http and https schemes are allowed");
    }

    let authority_raw = &base[scheme_end + 3..];
    if authority_raw.is_empty() {
        return blocked("blocked: base url has no host");
    }
    if authority_raw.contains('@') {
        return blocked("blocked: credentials in base url are not allowed");
    }

    let authority = authority_raw.trim_end_matches('/');
    let host = authority.split(['/', '?', '#']).next().unwrap_or("");
    if host.is_empty() {
        return blocked("blocked: base url has no host");
    }

    let Some(clean_path) = normalize_path(path) else {
        return blocked("blocked: unsafe endpoint path");
    };

    let final_scheme = match mode {
        BillingMode::Live => "https",
        BillingMode::Sandbox => {
            if scheme == "http" {
                "http"
            } else {
                "https"
            }
        }
    };

    PolicyDecision {
        allowed: true,
        reason: "ok".to_string(),
        resolved_url: Some(format!("{final_scheme}://{authority}{clean_path}")),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn input(codes: usize, existing: usize, card: bool, preserves: bool) -> AppSumoPolicyInput {
        AppSumoPolicyInput {
            codes_to_redeem: codes,
            existing_redeemed_codes: existing,
            requires_card: card,
            preserves_erp_data: preserves,
        }
    }

    #[test]
    fn enforces_max_two_codes_and_card_free() {
        assert!(evaluate_appsumo_redemption(&input(1, 1, false, true)).allowed);
        assert!(evaluate_appsumo_redemption(&input(2, 0, false, true)).allowed);
        assert!(!evaluate_appsumo_redemption(&input(1, 2, false, true)).allowed);
        assert!(!evaluate_appsumo_redemption(&input(3, 0, false, true)).allowed);
    }

    #[test]
    fn blocks_card_data_loss_and_empty_redeems() {
        assert!(!evaluate_appsumo_redemption(&input(1, 0, true, true)).allowed);
        assert!(!evaluate_appsumo_redemption(&input(1, 0, false, false)).allowed);
        assert!(!evaluate_appsumo_redemption(&input(0, 0, false, true)).allowed);
    }

    #[test]
    fn hostile_code_counts_do_not_overflow() {
        let decision = evaluate_appsumo_redemption(&input(2, usize::MAX, false, true));
        assert!(!decision.allowed);
        assert!(decision.resolved_url.is_none());
    }

    #[test]
    fn upgrades_live_url_to_https_cleanly() {
        let res = resolve_endpoint_url(
            "http://erp.example.com",
            "/billing/stripe/webhook",
            BillingMode::Live,
        );
        assert!(res.allowed);
        assert_eq!(
            res.resolved_url.as_deref(),
            Some("https://erp.example.com/billing/stripe/webhook")
        );
    }

    #[test]
    fn upgrades_mixed_case_http_scheme_in_live_mode() {
        let res = resolve_endpoint_url(
            "HTTP://erp.example.com/",
            "billing/stripe/webhook",
            BillingMode::Live,
        );
        assert!(res.allowed);
        assert_eq!(
            res.resolved_url.as_deref(),
            Some("https://erp.example.com/billing/stripe/webhook")
        );
    }

    #[test]
    fn sandbox_keeps_http_but_live_never_emits_http() {
        let sandbox = resolve_endpoint_url("http://localhost:8000", "up", BillingMode::Sandbox);
        assert_eq!(
            sandbox.resolved_url.as_deref(),
            Some("http://localhost:8000/up")
        );

        let live = resolve_endpoint_url("http://localhost:8000", "up", BillingMode::Live);
        assert_eq!(
            live.resolved_url.as_deref(),
            Some("https://localhost:8000/up")
        );
        assert!(!live.resolved_url.unwrap().contains("http://"));
    }

    #[test]
    fn rejects_non_http_schemes_credentials_and_empty_hosts() {
        for base in [
            "javascript:alert(1)",
            "//erp.example.com",
            "http://",
            "https://",
            "https://user:pass@erp.example.com",
            "https://erp.example.com\nX-Injected: 1",
        ] {
            let res = resolve_endpoint_url(base, "/hook", BillingMode::Live);
            assert!(!res.allowed, "expected rejection for {base:?}");
            assert!(res.resolved_url.is_none());
        }
    }

    #[test]
    fn rejects_traversal_and_normalises_slashes() {
        let traversal =
            resolve_endpoint_url("https://erp.example.com", "../admin", BillingMode::Live);
        assert!(!traversal.allowed);

        let encoded = resolve_endpoint_url(
            "https://erp.example.com",
            "/%2e%2e/admin",
            BillingMode::Live,
        );
        assert!(!encoded.allowed);

        let normal = resolve_endpoint_url("https://erp.example.com/", "//hook", BillingMode::Live);
        assert_eq!(
            normal.resolved_url.as_deref(),
            Some("https://erp.example.com/hook")
        );
    }

    #[test]
    fn decisions_are_serde_round_trippable() {
        let decision = PolicyDecision {
            allowed: true,
            reason: "ok".to_string(),
            resolved_url: Some("https://erp.example.com/hook".to_string()),
        };
        let json = serde_json::to_string(&decision).unwrap();
        let back: PolicyDecision = serde_json::from_str(&json).unwrap();
        assert_eq!(decision, back);
    }
}
