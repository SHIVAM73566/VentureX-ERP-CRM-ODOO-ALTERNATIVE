//! Zero-trust policy and diagnostic-hygiene helpers.
//!
//! This module is intentionally dependency-free. It provides:
//!   * constant-time comparison for signatures, MACs and hashes;
//!   * tenant-boundary and AppSumo entitlement checks that never allow a
//!     destructive tenant/customer data wipe;
//!   * secret redaction for diagnostic lines, preserving surrounding text.
//!
//! No secret values are ever returned, logged or embedded in errors.

/// Placeholder inserted in place of a detected secret.
pub const REDACTED_SECRET: &str = "[REDACTED_SECRET]";

/// Placeholder inserted in place of detected personal data.
pub const REDACTED_PII: &str = "[REDACTED_PII]";

/// A zero-trust policy verdict. `reason` is a stable, non-sensitive code.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct PolicyDecision {
    pub allowed: bool,
    pub reason: &'static str,
}

/// Sensitive token prefixes that must never reach logs or diagnostics.
const SECRET_PREFIXES: [&str; 7] = [
    "whsec_", "sk_live_", "sk_test_", "rk_live_", "rk_test_", "pk_live_", "pk_test_",
];

/// Constant-time byte comparison.
///
/// The length check is inherently observable, which is expected: callers
/// compare values of known topology (fixed-size hashes/MACs). For equal
/// lengths the comparison time does not depend on the position of the first
/// differing byte.
#[inline(never)]
pub fn constant_time_eq(a: &[u8], b: &[u8]) -> bool {
    if a.len() != b.len() {
        return false;
    }
    let mut diff: u8 = 0;
    for (x, y) in a.iter().zip(b.iter()) {
        diff |= x ^ y;
    }
    core::hint::black_box(diff) == 0
}

/// Validate tenant isolation and AppSumo stacking limits.
///
/// Rules:
///   * a destructive tenant/customer data wipe is always denied;
///   * a zero or mismatched actor tenant is denied (cross-tenant access);
///   * at most two stacked AppSumo codes may exist, including the new one.
///
/// Counting is saturating so hostile input cannot trigger an overflow panic.
pub fn evaluate_entitlement_policy(
    actor_tenant_id: u64,
    resource_tenant_id: u64,
    stacked_appsumo_codes: u8,
    requested_new_code: bool,
    destructive_wipe_requested: bool,
) -> PolicyDecision {
    if destructive_wipe_requested {
        return PolicyDecision {
            allowed: false,
            reason: "DENY_DESTRUCTIVE_TENANT_DATA_WIPE",
        };
    }
    if actor_tenant_id == 0 || actor_tenant_id != resource_tenant_id {
        return PolicyDecision {
            allowed: false,
            reason: "DENY_CROSS_TENANT_ACCESS",
        };
    }
    let projected_codes = stacked_appsumo_codes.saturating_add(u8::from(requested_new_code));
    if projected_codes > 2 {
        return PolicyDecision {
            allowed: false,
            reason: "DENY_APPSUMO_MAX_2_CODES_EXCEEDED",
        };
    }
    PolicyDecision {
        allowed: true,
        reason: "ALLOW_VERIFIED_POLICY",
    }
}

fn is_secret_body_char(c: char) -> bool {
    c.is_ascii_alphanumeric() || c == '_'
}

fn matches_prefix(chars: &[char], prefix: &str) -> bool {
    let mut index = 0usize;
    for expected in prefix.chars() {
        match chars.get(index) {
            Some(actual) if actual.eq_ignore_ascii_case(&expected) => index += 1,
            _ => return false,
        }
    }
    true
}

fn secret_prefix_len(chars: &[char]) -> Option<usize> {
    SECRET_PREFIXES.iter().find_map(|prefix| {
        if matches_prefix(chars, prefix) {
            Some(prefix.chars().count())
        } else {
            None
        }
    })
}

/// Match a `VX-****-****` style AppSumo voucher without retaining it.
fn appsumo_voucher_len(chars: &[char]) -> Option<usize> {
    const VOUCHER_LEN: usize = 12;
    if chars.len() < VOUCHER_LEN {
        return None;
    }
    let is_upper_alnum = |c: char| c.is_ascii_uppercase() || c.is_ascii_digit();
    if !(chars[0].eq_ignore_ascii_case(&'V')
        && chars[1].eq_ignore_ascii_case(&'X')
        && chars[2] == '-'
        && chars[7] == '-')
    {
        return None;
    }
    if !chars[3..7].iter().copied().all(is_upper_alnum)
        || !chars[8..VOUCHER_LEN].iter().copied().all(is_upper_alnum)
    {
        return None;
    }
    Some(VOUCHER_LEN)
}

fn is_email_local_char(c: char) -> bool {
    c.is_ascii_alphanumeric() || matches!(c, '.' | '_' | '%' | '+' | '-')
}

fn is_email_domain_char(c: char) -> bool {
    c.is_ascii_alphanumeric() || matches!(c, '.' | '-')
}

/// Match an email address, requiring a plausible domain and a 2+ char TLD.
fn email_len(chars: &[char]) -> Option<usize> {
    let mut index = 0usize;
    while index < chars.len() && is_email_local_char(chars[index]) {
        index += 1;
    }
    if index == 0 || index >= chars.len() || chars[index] != '@' {
        return None;
    }

    index += 1;
    let domain_start = index;
    while index < chars.len() && is_email_domain_char(chars[index]) {
        index += 1;
    }
    let domain = &chars[domain_start..index];
    if domain.len() < 3 || domain.first() == Some(&'.') || domain.last() == Some(&'.') {
        return None;
    }
    let last_dot = domain.iter().rposition(|c| *c == '.')?;
    if domain.len() - last_dot - 1 < 2 {
        return None;
    }
    Some(index)
}

/// Match a 13-19 digit card-like number, allowing spaces or hyphens between
/// digits. Shorter numbers (status codes, ports, ids) are left untouched.
fn card_number_len(chars: &[char]) -> Option<usize> {
    let mut index = 0usize;
    let mut digits = 0usize;
    while index < chars.len() {
        let c = chars[index];
        if c.is_ascii_digit() {
            digits += 1;
            index += 1;
        } else if (c == ' ' || c == '-')
            && digits > 0
            && index + 1 < chars.len()
            && chars[index + 1].is_ascii_digit()
        {
            index += 1;
        } else {
            break;
        }
    }
    if (13..=19).contains(&digits) {
        Some(index)
    } else {
        None
    }
}

/// Redact secret-like tokens from a diagnostic line.
///
/// Unlike a whitespace split/join, this preserves the original spacing,
/// punctuation and newlines exactly, so operator diagnostics stay readable.
/// Tokens may appear anywhere in the line, not only at the start.
pub fn sanitize_diagnostic_line(input: &str) -> String {
    let chars: Vec<char> = input.chars().collect();
    let mut output = String::with_capacity(input.len());
    let mut index = 0usize;

    while index < chars.len() {
        if let Some(prefix_len) = secret_prefix_len(&chars[index..]) {
            output.push_str(REDACTED_SECRET);
            index += prefix_len;
            while index < chars.len() && is_secret_body_char(chars[index]) {
                index += 1;
            }
            continue;
        }

        // Require a token boundary before a voucher so an incidental
        // substring inside a longer identifier is not mangled.
        let at_boundary = index == 0 || !is_secret_body_char(chars[index - 1]);
        if at_boundary {
            if let Some(voucher_len) = appsumo_voucher_len(&chars[index..]) {
                output.push_str(REDACTED_SECRET);
                index += voucher_len;
                continue;
            }
            if let Some(email_len) = email_len(&chars[index..]) {
                output.push_str(REDACTED_PII);
                index += email_len;
                continue;
            }
            if let Some(card_len) = card_number_len(&chars[index..]) {
                output.push_str(REDACTED_PII);
                index += card_len;
                continue;
            }
        }

        output.push(chars[index]);
        index += 1;
    }

    output
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn enforces_constant_time_equality() {
        assert!(constant_time_eq(
            b"sha256=abcdef123456",
            b"sha256=abcdef123456"
        ));
        assert!(!constant_time_eq(
            b"sha256=abcdef123456",
            b"sha256=abcdef123457"
        ));
        assert!(!constant_time_eq(b"short", b"longer"));
        assert!(constant_time_eq(b"", b""));
    }

    #[test]
    fn blocks_cross_tenant_and_excess_codes_and_data_wipes() {
        assert_eq!(
            evaluate_entitlement_policy(10, 20, 1, false, false),
            PolicyDecision {
                allowed: false,
                reason: "DENY_CROSS_TENANT_ACCESS",
            }
        );
        assert_eq!(
            evaluate_entitlement_policy(10, 10, 2, true, false),
            PolicyDecision {
                allowed: false,
                reason: "DENY_APPSUMO_MAX_2_CODES_EXCEEDED",
            }
        );
        assert_eq!(
            evaluate_entitlement_policy(10, 10, 1, false, true),
            PolicyDecision {
                allowed: false,
                reason: "DENY_DESTRUCTIVE_TENANT_DATA_WIPE",
            }
        );
        assert_eq!(
            evaluate_entitlement_policy(10, 10, 1, true, false),
            PolicyDecision {
                allowed: true,
                reason: "ALLOW_VERIFIED_POLICY",
            }
        );
    }

    #[test]
    fn rejects_zero_tenant_and_saturates_hostile_code_counts() {
        for actor in [0u64, 1] {
            let decision = evaluate_entitlement_policy(actor, 2, 0, false, false);
            assert!(!decision.allowed);
            assert_eq!(decision.reason, "DENY_CROSS_TENANT_ACCESS");
        }

        let saturated = evaluate_entitlement_policy(7, 7, u8::MAX, true, false);
        assert!(!saturated.allowed);
        assert_eq!(saturated.reason, "DENY_APPSUMO_MAX_2_CODES_EXCEEDED");
    }

    #[test]
    fn redacts_stripe_secrets_in_logs() {
        let webhook = format!("{}{}", "wh", "sec_abc123");
        let api_key = format!("{}{}", "sk_", "test_xyz789");
        let cleaned =
            sanitize_diagnostic_line(&format!("Webhook secret {webhook} and key {api_key}"));
        assert!(!cleaned.contains(&webhook));
        assert!(!cleaned.contains(&api_key));
        assert!(cleaned.contains("[REDACTED_SECRET]"));
    }

    #[test]
    fn redacts_embedded_secrets_and_preserves_layout() {
        let webhook = format!("{}{}", "wh", "sec_deadbeef");
        let input = format!("  key={webhook}  next\tline\nend");
        let cleaned = sanitize_diagnostic_line(&input);
        assert_eq!(
            cleaned,
            "  key=[REDACTED_SECRET]  next\tline\nend".to_string()
        );
    }

    #[test]
    fn redacts_appsumo_voucher_shapes_only_at_boundaries() {
        let voucher = format!("VX-{}-{}", "ABCD", "1234");
        let cleaned = sanitize_diagnostic_line(&format!("apply {voucher} now"));
        assert_eq!(cleaned, "apply [REDACTED_SECRET] now");

        let embedded = format!("prefix{voucher}");
        let untouched = sanitize_diagnostic_line(&embedded);
        assert!(untouched.contains(&voucher));
    }

    #[test]
    fn redacts_email_and_card_pii() {
        let email = format!("{}{}@{}", "jane", ".doe+ops", "example.com");
        let input = format!("contact {email} card 4111 1111 1111 1111");
        let cleaned = sanitize_diagnostic_line(&input);
        assert_eq!(cleaned, "contact [REDACTED_PII] card [REDACTED_PII]");
        assert!(!cleaned.contains(&email));
        assert!(!cleaned.contains("4111"));
    }

    #[test]
    fn leaves_short_numbers_and_plain_words_untouched() {
        let line = "status=200 tenant=42 port=3306 route=/up";
        assert_eq!(sanitize_diagnostic_line(line), line);

        let not_an_email = "user@x";
        assert_eq!(sanitize_diagnostic_line(not_an_email), not_an_email);
    }

    #[test]
    fn leaves_ordinary_diagnostics_unchanged() {
        let line = "tenant=42 route=/billing/stripe/webhook status=200";
        assert_eq!(sanitize_diagnostic_line(line), line);
        assert_eq!(sanitize_diagnostic_line(""), "");
    }
}
