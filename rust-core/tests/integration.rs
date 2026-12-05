//! End-to-end integration tests covering all five security layers.

use venturex_security_engine::audit::{self, UnsignedAuditEntry};
use venturex_security_engine::crypto;
use venturex_security_engine::decimal::{self, LedgerItem, LedgerRequest};
use venturex_security_engine::license::{self, LicenseClaims};
use venturex_security_engine::sanitize::{self, SanitizeRequest};

#[test]
fn full_five_layer_pipeline() {
    // Layer 1: RSA + AES-GCM hybrid roundtrip.
    let (private, public) = crypto::generate_keypair(2048).expect("keypair");
    let private_pem = crypto::private_key_to_pem(&private).expect("private pem");
    let public_pem = crypto::public_key_to_pem(&public).expect("public pem");
    let envelope = crypto::encrypt(&public_pem, "PII: customer@example.com").expect("encrypt");
    let plaintext = crypto::decrypt(&private_pem, &envelope).expect("decrypt");
    assert_eq!(plaintext, "PII: customer@example.com");

    // Layer 2: signed, chained audit ledger.
    let secret = b"integration-audit-secret";
    let mut chain = Vec::new();
    for id in 1..=3 {
        let entry = UnsignedAuditEntry {
            id,
            timestamp: 1_700_000_000 + id,
            actor: "user:1".to_string(),
            action: "update".to_string(),
            entity: format!("invoice:{id}"),
            payload_hash: audit::payload_hash(&format!("payload-{id}")),
        };
        audit::append(secret, &mut chain, &entry).expect("append audit");
    }
    assert!(audit::verify_chain(secret, &chain).valid);

    // Layer 3: domain-bound, expiry-checked, replay-safe licence.
    let claims = LicenseClaims {
        license_id: "lic_integration".to_string(),
        tenant: "tenant-integration".to_string(),
        domain: "app.example.com".to_string(),
        tier: "lifetime".to_string(),
        issued_at: 1_000,
        expires_at: 4_000,
        nonce: "nonce-integration".to_string(),
        features: vec!["erp".to_string(), "crm".to_string()],
    };
    let token = license::sign_license_hmac(b"license-secret", &claims).expect("sign licence");
    let verification =
        license::verify_license_hmac(b"license-secret", &token, "app.example.com", 2_000, &[]);
    assert!(verification.valid);

    // Layer 4: streaming import sanitizer blocks formula injection.
    let report = sanitize::sanitize_import(&SanitizeRequest {
        format: "csv".to_string(),
        data: "name,email\n=1+1,a@example.com\n".to_string(),
        required_columns: vec!["name".to_string(), "email".to_string()],
        max_rows: 100,
        max_cell_chars: 1_024,
    })
    .expect("sanitize");
    assert!(report.sanitized.contains("'=1+1"));

    // Layer 5: exact decimal ledger.
    let ledger = decimal::calculate(&LedgerRequest {
        currency: "USD".to_string(),
        items: vec![LedgerItem {
            description: "Integration widget".to_string(),
            quantity: "3".to_string(),
            unit_price: "10.00".to_string(),
            tax_rate: "0.0500".to_string(),
        }],
    })
    .expect("ledger");
    assert_eq!(ledger.subtotal_cents, 3_000);
    assert_eq!(ledger.tax_cents, 150);
    assert_eq!(ledger.total_cents, 3_150);
}
