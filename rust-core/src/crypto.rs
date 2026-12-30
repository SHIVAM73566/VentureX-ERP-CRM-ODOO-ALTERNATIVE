//! Layer 1: hybrid RSA-4096 OAEP (SHA-256) + AES-256-GCM E2EE bridge.
//!
//! A fresh 256-bit AES-GCM key and 96-bit nonce are generated for every
//! message. The AES key is wrapped with RSA-OAEP and the payload is sealed
//! with AES-256-GCM, which authenticates both ciphertext and associated data.
//! All raw keys and plaintext buffers are zeroized immediately after use.

use aes_gcm::aead::{Aead, KeyInit, Payload};
use aes_gcm::{Aes256Gcm, Nonce};
use base64::engine::general_purpose::STANDARD;
use base64::Engine;
use rand::rngs::SysRng;
use rand_core::TryRng;
use rsa::pkcs8::{
    DecodePrivateKey, DecodePublicKey, EncodePrivateKey, EncodePublicKey, LineEnding,
};
use rsa::{Oaep, PrivateKey as RsaPrivateKey, PublicKey as RsaPublicKey};
use serde::{Deserialize, Serialize};
use sha2::{Digest, Sha256};
use zeroize::Zeroize;

pub const DEFAULT_RSA_BITS: usize = 4096;
pub const AES_KEY_BYTES: usize = 32;
pub const GCM_NONCE_BYTES: usize = 12;
pub const E2EE_AAD: &[u8] = b"venturex-e2ee-v1";

#[derive(Debug, Clone, Serialize, Deserialize, PartialEq, Eq)]
pub struct Envelope {
    pub algorithm: String,
    pub wrapped_key: String,
    pub nonce: String,
    pub ciphertext: String,
}

/// Generate an RSA keypair. Callers should use 4096 bits in production.
pub fn generate_keypair(bits: usize) -> Result<(RsaPrivateKey, RsaPublicKey), String> {
    if bits < 2048 {
        return Err("RSA modulus must be at least 2048 bits".to_string());
    }

    let mut rng = SysRng;
    let private = RsaPrivateKey::new(&mut rng, bits)
        .map_err(|_| "failed to generate RSA private key".to_string())?;
    let public = RsaPublicKey::from(&private);

    Ok((private, public))
}

pub fn private_key_to_pem(private: &RsaPrivateKey) -> Result<String, String> {
    private
        .to_pkcs8_pem(LineEnding::LF)
        .map(|pem| pem.to_string())
        .map_err(|_| "failed to encode RSA private key".to_string())
}

pub fn public_key_to_pem(public: &RsaPublicKey) -> Result<String, String> {
    public
        .to_public_key_pem(LineEnding::LF)
        .map_err(|_| "failed to encode RSA public key".to_string())
}

pub fn private_key_from_pem(pem: &str) -> Result<RsaPrivateKey, String> {
    RsaPrivateKey::from_pkcs8_pem(pem)
        .map_err(|_| "invalid RSA private key (expected PKCS#8 PEM)".to_string())
}

pub fn public_key_from_pem(pem: &str) -> Result<RsaPublicKey, String> {
    RsaPublicKey::from_public_key_pem(pem)
        .map_err(|_| "invalid RSA public key (expected SubjectPublicKeyInfo PEM)".to_string())
}

/// SHA-256 fingerprint of a PEM encoded public key.
pub fn public_key_fingerprint(public: &RsaPublicKey) -> Result<String, String> {
    let pem = public_key_to_pem(public)?;
    Ok(hex::encode(Sha256::digest(pem.as_bytes())))
}

/// Encrypt a UTF-8 payload with a fresh AES-256-GCM key wrapped by RSA-OAEP.
pub fn encrypt(public_key_pem: &str, plaintext: &str) -> Result<Envelope, String> {
    let public = public_key_from_pem(public_key_pem)?;
    let mut rng = SysRng;

    let mut key = [0u8; AES_KEY_BYTES];
    rng.try_fill_bytes(&mut key)
        .map_err(|_| "OS randomness unavailable for AES key".to_string())?;

    let mut nonce_bytes = [0u8; GCM_NONCE_BYTES];
    rng.try_fill_bytes(&mut nonce_bytes)
        .map_err(|_| "OS randomness unavailable for AES-GCM nonce".to_string())?;

    let cipher = Aes256Gcm::new_from_slice(&key)
        .map_err(|_| "failed to initialise AES-256-GCM".to_string())?;

    let mut plaintext_bytes = plaintext.as_bytes().to_vec();
    let ciphertext = cipher
        .encrypt(
            Nonce::from_slice(&nonce_bytes),
            Payload {
                msg: &plaintext_bytes,
                aad: E2EE_AAD,
            },
        )
        .map_err(|_| "AES-256-GCM encryption failed".to_string())?;
    plaintext_bytes.zeroize();

    let wrapped_key = public
        .encrypt(&mut rng, Oaep::<Sha256>::new(), &key)
        .map_err(|_| "RSA-OAEP key wrapping failed".to_string())?;
    key.zeroize();

    Ok(Envelope {
        algorithm: "RSA-4096-OAEP-SHA256+AES-256-GCM".to_string(),
        wrapped_key: STANDARD.encode(wrapped_key),
        nonce: STANDARD.encode(nonce_bytes),
        ciphertext: STANDARD.encode(ciphertext),
    })
}

/// Decrypt an envelope produced by [`encrypt`].
pub fn decrypt(private_key_pem: &str, envelope: &Envelope) -> Result<String, String> {
    if envelope.algorithm != "RSA-4096-OAEP-SHA256+AES-256-GCM" {
        return Err("unsupported envelope algorithm".to_string());
    }

    let private = private_key_from_pem(private_key_pem)?;

    let wrapped_key = STANDARD
        .decode(envelope.wrapped_key.as_bytes())
        .map_err(|_| "invalid wrapped key encoding".to_string())?;
    let nonce_bytes = STANDARD
        .decode(envelope.nonce.as_bytes())
        .map_err(|_| "invalid nonce encoding".to_string())?;
    let ciphertext = STANDARD
        .decode(envelope.ciphertext.as_bytes())
        .map_err(|_| "invalid ciphertext encoding".to_string())?;

    if nonce_bytes.len() != GCM_NONCE_BYTES {
        return Err("invalid AES-GCM nonce length".to_string());
    }

    let mut key = private
        .decrypt(Oaep::<Sha256>::new(), &wrapped_key)
        .map_err(|_| "RSA-OAEP key unwrapping failed".to_string())?;

    let cipher = Aes256Gcm::new_from_slice(&key)
        .map_err(|_| "failed to initialise AES-256-GCM".to_string())?;

    let mut plaintext = cipher
        .decrypt(
            Nonce::from_slice(&nonce_bytes),
            Payload {
                msg: ciphertext.as_slice(),
                aad: E2EE_AAD,
            },
        )
        .map_err(|_| "AES-256-GCM authentication failed".to_string())?;

    let result = String::from_utf8(plaintext.clone())
        .map_err(|_| "decrypted payload is not valid UTF-8".to_string());
    plaintext.zeroize();
    key.zeroize();

    result
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn hybrid_roundtrip_preserves_plaintext() {
        let (private, public) = generate_keypair(2048).expect("keypair");
        let private_pem = private_key_to_pem(&private).expect("private pem");
        let public_pem = public_key_to_pem(&public).expect("public pem");

        let envelope = encrypt(&public_pem, "invoice total: 1234.56 USD").expect("encrypt");
        let plaintext = decrypt(&private_pem, &envelope).expect("decrypt");

        assert_eq!(plaintext, "invoice total: 1234.56 USD");
    }

    #[test]
    fn tampered_ciphertext_is_rejected() {
        let (private, public) = generate_keypair(2048).expect("keypair");
        let private_pem = private_key_to_pem(&private).expect("private pem");
        let public_pem = public_key_to_pem(&public).expect("public pem");

        let mut envelope = encrypt(&public_pem, "sensitive payroll data").expect("encrypt");
        let mut raw = STANDARD
            .decode(envelope.ciphertext.as_bytes())
            .expect("b64");
        raw[0] ^= 0x01;
        envelope.ciphertext = STANDARD.encode(raw);

        assert!(decrypt(&private_pem, &envelope).is_err());
    }

    #[test]
    fn nonce_is_unique_per_message() {
        let (_, public) = generate_keypair(2048).expect("keypair");
        let public_pem = public_key_to_pem(&public).expect("public pem");

        let a = encrypt(&public_pem, "same payload").expect("encrypt");
        let b = encrypt(&public_pem, "same payload").expect("encrypt");

        assert_ne!(a.nonce, b.nonce);
        assert_ne!(a.ciphertext, b.ciphertext);
    }
}
