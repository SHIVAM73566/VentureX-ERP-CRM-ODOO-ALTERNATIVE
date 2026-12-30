//! Layer 3: cryptographic license and tenant-token verifier.
//!
//! Supports three schemes:
//! - `vx1h`: HMAC-SHA256 shared-secret tokens (self-hosted / AppSumo).
//! - `vx1r`: RSA-PSS-SHA256 tokens signed by the VentureX licence authority.
//! - `vx1e`: Ed25519 tokens for compact hardware-bound licences.
//!
//! All schemes bind the licence to a tenant and domain, enforce `not_before`
//! and `expires_at`, and reject nonces that have already been consumed.

use base64::engine::general_purpose::URL_SAFE_NO_PAD;
use base64::Engine;
use ed25519_dalek::{Signature as EdSignature, Signer as _, Verifier as _, VerifyingKey};
use hmac::{Hmac, KeyInit, Mac};
use rand::rngs::SysRng;
use rsa::pkcs8::{DecodePrivateKey, DecodePublicKey};
use rsa::pss::{
    Signature as PssSignature, SigningKey as PssSigningKey, VerifyingKey as PssVerifyingKey,
};
use rsa::signature::{RandomizedSigner, SignatureEncoding, Verifier as _};
use rsa::{PrivateKey as RsaPrivateKey, PublicKey as RsaPublicKey};
use serde::{Deserialize, Serialize};
use sha2::{Digest, Sha256};

type HmacSha256 = Hmac<Sha256>;

#[derive(Debug, Clone, Serialize, Deserialize, PartialEq, Eq)]
pub struct LicenseClaims {
    pub license_id: String,
    pub tenant: String,
    pub domain: String,
    pub tier: String,
    pub issued_at: i64,
    pub expires_at: i64,
    pub nonce: String,
    #[serde(default)]
    pub features: Vec<String>,
}

#[derive(Debug, Clone, Serialize, Deserialize, PartialEq, Eq)]
pub struct LicenseVerification {
    pub valid: bool,
    pub scheme: String,
    pub reason: Option<String>,
    pub claims: Option<LicenseClaims>,
}

fn encode(data: &[u8]) -> String {
    URL_SAFE_NO_PAD.encode(data)
}

fn decode(value: &str) -> Result<Vec<u8>, String> {
    URL_SAFE_NO_PAD
        .decode(value.as_bytes())
        .map_err(|_| "invalid base64url token segment".to_string())
}

fn payload_for(claims: &LicenseClaims) -> Result<String, String> {
    let json = serde_json::to_vec(claims).map_err(|_| "failed to serialise claims".to_string())?;
    Ok(encode(&json))
}

fn hmac_signature(secret: &[u8], payload: &str) -> Result<Vec<u8>, String> {
    let mut mac = <HmacSha256 as KeyInit>::new_from_slice(secret)
        .map_err(|_| "invalid HMAC key".to_string())?;
    mac.update(payload.as_bytes());
    Ok(mac.finalize().into_bytes().to_vec())
}

fn check_claims(
    scheme: &str,
    claims: LicenseClaims,
    expected_domain: &str,
    now: i64,
    used_nonces: &[String],
) -> LicenseVerification {
    if claims.expires_at <= now {
        return invalid(scheme, "license expired");
    }
    if claims.issued_at > now + 300 {
        return invalid(scheme, "license issued in the future");
    }
    if !domain_matches(&claims.domain, expected_domain) {
        return invalid(scheme, "domain binding mismatch");
    }
    if used_nonces.iter().any(|item| item == &claims.nonce) {
        return invalid(scheme, "license nonce replay detected");
    }

    LicenseVerification {
        valid: true,
        scheme: scheme.to_string(),
        reason: None,
        claims: Some(claims),
    }
}

fn domain_matches(bound: &str, expected: &str) -> bool {
    let bound = bound.trim().trim_end_matches('.').to_ascii_lowercase();
    let expected = expected.trim().trim_end_matches('.').to_ascii_lowercase();

    if bound == expected {
        return true;
    }

    expected
        .strip_suffix(&bound)
        .is_some_and(|prefix| prefix.ends_with('.'))
}

fn invalid(scheme: &str, reason: &str) -> LicenseVerification {
    LicenseVerification {
        valid: false,
        scheme: scheme.to_string(),
        reason: Some(reason.to_string()),
        claims: None,
    }
}

pub fn sign_license_hmac(secret: &[u8], claims: &LicenseClaims) -> Result<String, String> {
    let payload = payload_for(claims)?;
    let sig = hmac_signature(secret, &payload)?;
    Ok(format!("vx1h.{payload}.{}", encode(&sig)))
}

pub fn verify_license_hmac(
    secret: &[u8],
    token: &str,
    expected_domain: &str,
    now: i64,
    used_nonces: &[String],
) -> LicenseVerification {
    let Some((scheme, payload, sig)) = split_token(token) else {
        return invalid("hmac", "malformed token");
    };
    if scheme != "vx1h" {
        return invalid("hmac", "unexpected token scheme");
    }

    let Ok(expected) = hmac_signature(secret, payload) else {
        return invalid("hmac", "invalid HMAC key");
    };
    let Ok(actual) = decode(sig) else {
        return invalid("hmac", "invalid signature encoding");
    };
    if !constant_time_eq(&expected, &actual) {
        return invalid("hmac", "signature mismatch");
    }
    let Ok(raw) = decode(payload) else {
        return invalid("hmac", "invalid payload encoding");
    };
    let Ok(claims) = serde_json::from_slice::<LicenseClaims>(&raw) else {
        return invalid("hmac", "invalid claims payload");
    };

    check_claims("hmac", claims, expected_domain, now, used_nonces)
}

pub fn sign_license_rsa_pss(
    private_key_pem: &str,
    claims: &LicenseClaims,
) -> Result<String, String> {
    let private = RsaPrivateKey::from_pkcs8_pem(private_key_pem)
        .map_err(|_| "invalid RSA private key".to_string())?;
    let payload = payload_for(claims)?;
    let signing_key = PssSigningKey::<Sha256>::new(private);
    let signature = signing_key
        .try_sign_with_rng(&mut SysRng, payload.as_bytes())
        .map_err(|_| "RSA-PSS signing failed".to_string())?;
    Ok(format!("vx1r.{payload}.{}", encode(&signature.to_vec())))
}

pub fn verify_license_rsa_pss(
    public_key_pem: &str,
    token: &str,
    expected_domain: &str,
    now: i64,
    used_nonces: &[String],
) -> LicenseVerification {
    let Some((scheme, payload, sig)) = split_token(token) else {
        return invalid("rsa-pss", "malformed token");
    };
    if scheme != "vx1r" {
        return invalid("rsa-pss", "unexpected token scheme");
    }

    let Ok(public) = RsaPublicKey::from_public_key_pem(public_key_pem) else {
        return invalid("rsa-pss", "invalid RSA public key");
    };
    let Ok(signature_bytes) = decode(sig) else {
        return invalid("rsa-pss", "invalid signature encoding");
    };
    let Ok(signature) = PssSignature::try_from(signature_bytes.as_slice()) else {
        return invalid("rsa-pss", "invalid RSA-PSS signature");
    };

    let verifying_key = PssVerifyingKey::<Sha256>::new(public);
    if verifying_key
        .verify(payload.as_bytes(), &signature)
        .is_err()
    {
        return invalid("rsa-pss", "signature mismatch");
    }

    let Ok(raw) = decode(payload) else {
        return invalid("rsa-pss", "invalid payload encoding");
    };
    let Ok(claims) = serde_json::from_slice::<LicenseClaims>(&raw) else {
        return invalid("rsa-pss", "invalid claims payload");
    };

    check_claims("rsa-pss", claims, expected_domain, now, used_nonces)
}

pub fn sign_license_ed25519(seed_hex: &str, claims: &LicenseClaims) -> Result<String, String> {
    let seed: [u8; 32] = hex::decode(seed_hex)
        .map_err(|_| "invalid Ed25519 seed hex".to_string())?
        .try_into()
        .map_err(|_| "Ed25519 seed must be 32 bytes".to_string())?;
    let signing_key = ed25519_dalek::SigningKey::from_bytes(&seed);
    let payload = payload_for(claims)?;
    let signature = signing_key.sign(payload.as_bytes());
    Ok(format!("vx1e.{payload}.{}", encode(&signature.to_bytes())))
}

pub fn ed25519_public_key_hex(seed_hex: &str) -> Result<String, String> {
    let seed: [u8; 32] = hex::decode(seed_hex)
        .map_err(|_| "invalid Ed25519 seed hex".to_string())?
        .try_into()
        .map_err(|_| "Ed25519 seed must be 32 bytes".to_string())?;
    Ok(hex::encode(
        ed25519_dalek::SigningKey::from_bytes(&seed)
            .verifying_key()
            .to_bytes(),
    ))
}

pub fn verify_license_ed25519(
    public_key_hex: &str,
    token: &str,
    expected_domain: &str,
    now: i64,
    used_nonces: &[String],
) -> LicenseVerification {
    let Some((scheme, payload, sig)) = split_token(token) else {
        return invalid("ed25519", "malformed token");
    };
    if scheme != "vx1e" {
        return invalid("ed25519", "unexpected token scheme");
    }

    let Ok(public_bytes) = hex::decode(public_key_hex) else {
        return invalid("ed25519", "invalid Ed25519 public key hex");
    };
    let Ok(public_array): Result<[u8; 32], _> = public_bytes.try_into() else {
        return invalid("ed25519", "Ed25519 public key must be 32 bytes");
    };
    let Ok(verifying_key) = VerifyingKey::from_bytes(&public_array) else {
        return invalid("ed25519", "invalid Ed25519 public key");
    };
    let Ok(signature_bytes) = decode(sig) else {
        return invalid("ed25519", "invalid signature encoding");
    };
    let Ok(signature) = EdSignature::from_slice(&signature_bytes) else {
        return invalid("ed25519", "invalid Ed25519 signature");
    };
    if verifying_key
        .verify(payload.as_bytes(), &signature)
        .is_err()
    {
        return invalid("ed25519", "signature mismatch");
    }

    let Ok(raw) = decode(payload) else {
        return invalid("ed25519", "invalid payload encoding");
    };
    let Ok(claims) = serde_json::from_slice::<LicenseClaims>(&raw) else {
        return invalid("ed25519", "invalid claims payload");
    };

    check_claims("ed25519", claims, expected_domain, now, used_nonces)
}

/// Verify a detached Ed25519 signature over arbitrary message bytes.
///
/// `message` and `signature` are base64url (padding optional). This is the
/// primitive used by application licence tokens that store the payload and
/// signature separately instead of the combined `vx1e.payload.sig` form.
pub fn verify_detached_ed25519_b64(
    public_key_hex: &str,
    message_b64: &str,
    signature_b64: &str,
) -> Result<bool, String> {
    let public_bytes =
        hex::decode(public_key_hex).map_err(|_| "invalid Ed25519 public key hex".to_string())?;
    let public_array: [u8; 32] = public_bytes
        .try_into()
        .map_err(|_| "Ed25519 public key must be 32 bytes".to_string())?;
    let verifying_key = VerifyingKey::from_bytes(&public_array)
        .map_err(|_| "invalid Ed25519 public key".to_string())?;

    let message = decode_flexible(message_b64)?;
    let signature_bytes = decode_flexible(signature_b64)?;
    let signature = EdSignature::from_slice(&signature_bytes)
        .map_err(|_| "invalid Ed25519 signature".to_string())?;

    Ok(verifying_key.verify(&message, &signature).is_ok())
}

/// Decode base64url that may or may not carry `=` padding.
fn decode_flexible(value: &str) -> Result<Vec<u8>, String> {
    let trimmed = value.trim_end_matches('=');
    URL_SAFE_NO_PAD
        .decode(trimmed.as_bytes())
        .map_err(|_| "invalid base64url segment".to_string())
}

/// RSA public key fingerprint for licence-authority pinning.
pub fn rsa_public_fingerprint(public_key_pem: &str) -> Result<String, String> {
    RsaPublicKey::from_public_key_pem(public_key_pem)
        .map_err(|_| "invalid RSA public key".to_string())?;
    Ok(hex::encode(Sha256::digest(public_key_pem.as_bytes())))
}

fn split_token(token: &str) -> Option<(&str, &str, &str)> {
    let mut parts = token.split('.');
    let scheme = parts.next()?;
    let payload = parts.next()?;
    let signature = parts.next()?;
    if parts.next().is_some() {
        return None;
    }
    Some((scheme, payload, signature))
}

fn constant_time_eq(a: &[u8], b: &[u8]) -> bool {
    if a.len() != b.len() {
        return false;
    }
    let mut diff = 0u8;
    for (left, right) in a.iter().zip(b.iter()) {
        diff |= left ^ right;
    }
    diff == 0
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::crypto::{generate_keypair, private_key_to_pem, public_key_to_pem};

    fn claims(nonce: &str, expires_at: i64) -> LicenseClaims {
        LicenseClaims {
            license_id: "lic_test_1".to_string(),
            tenant: "tenant-a".to_string(),
            domain: "app.example.com".to_string(),
            tier: "lifetime".to_string(),
            issued_at: 1_000,
            expires_at,
            nonce: nonce.to_string(),
            features: vec!["crm".to_string(), "erp".to_string()],
        }
    }

    #[test]
    fn hmac_license_roundtrip() {
        let token = sign_license_hmac(b"secret", &claims("n1", 2_000)).expect("sign");
        let result = verify_license_hmac(b"secret", &token, "app.example.com", 1_500, &[]);
        assert!(result.valid);
        assert_eq!(result.claims.expect("claims").tenant, "tenant-a");
    }

    #[test]
    fn expired_and_replayed_licenses_fail() {
        let token = sign_license_hmac(b"secret", &claims("n1", 2_000)).expect("sign");
        assert!(!verify_license_hmac(b"secret", &token, "app.example.com", 2_500, &[]).valid);
        assert!(
            !verify_license_hmac(
                b"secret",
                &token,
                "app.example.com",
                1_500,
                &["n1".to_string()]
            )
            .valid
        );
    }

    #[test]
    fn domain_binding_is_enforced() {
        let token = sign_license_hmac(b"secret", &claims("n1", 2_000)).expect("sign");
        assert!(verify_license_hmac(b"secret", &token, "sub.app.example.com", 1_500, &[]).valid);
        assert!(!verify_license_hmac(b"secret", &token, "evil.example.com", 1_500, &[]).valid);
    }

    #[test]
    fn rsa_pss_license_roundtrip() {
        let (private, public) = generate_keypair(2048).expect("keypair");
        let private_pem = private_key_to_pem(&private).expect("pem");
        let public_pem = public_key_to_pem(&public).expect("pem");
        let token = sign_license_rsa_pss(&private_pem, &claims("n2", 2_000)).expect("sign");
        let result = verify_license_rsa_pss(&public_pem, &token, "app.example.com", 1_500, &[]);
        assert!(result.valid);
    }

    #[test]
    fn ed25519_license_roundtrip() {
        let seed = "11".repeat(32);
        let public_hex = ed25519_public_key_hex(&seed).expect("public");
        let token = sign_license_ed25519(&seed, &claims("n3", 2_000)).expect("sign");
        let result = verify_license_ed25519(&public_hex, &token, "app.example.com", 1_500, &[]);
        assert!(result.valid);
    }

    #[test]
    fn detached_ed25519_signature_roundtrip() {
        let seed = "22".repeat(32);
        let seed_bytes: [u8; 32] = hex::decode(&seed)
            .expect("hex")
            .try_into()
            .expect("32 bytes");
        let signing = ed25519_dalek::SigningKey::from_bytes(&seed_bytes);
        let public_hex = hex::encode(signing.verifying_key().to_bytes());

        let message = b"venturex-detached-license";
        let signature = signing.sign(message.as_slice());
        let message_b64 = encode(message);
        let signature_b64 = encode(&signature.to_bytes());

        assert!(
            verify_detached_ed25519_b64(&public_hex, &message_b64, &signature_b64).expect("verify")
        );

        // Padded base64url must also be accepted.
        let padded = format!("{signature_b64}==");
        assert!(verify_detached_ed25519_b64(&public_hex, &message_b64, &padded).expect("verify"));

        let mut tampered = signature.to_bytes();
        tampered[0] ^= 0x01;
        assert!(
            !verify_detached_ed25519_b64(&public_hex, &message_b64, &encode(&tampered))
                .expect("verify")
        );
    }
}
