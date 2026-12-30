//! Layer 2: tamper-evident SHA-256 hash-chained audit ledger.
//!
//! Every mutation is represented by an [`AuditEntry`]. The entry hash is
//! `SHA-256(canonical fields || previous hash)` and the MAC is
//! `HMAC-SHA512(secret, entry hash)`. Altering any field, reordering entries,
//! or removing an entry breaks the chain and is reported by [`verify_chain`].

use hmac::{Hmac, KeyInit, Mac};
use serde::{Deserialize, Serialize};
use sha2::{Digest, Sha256, Sha512};

type HmacSha512 = Hmac<Sha512>;

#[derive(Debug, Clone, Serialize, Deserialize, PartialEq, Eq)]
pub struct AuditEntry {
    pub id: i64,
    pub timestamp: i64,
    pub actor: String,
    pub action: String,
    pub entity: String,
    pub payload_hash: String,
    pub prev_hash: Option<String>,
    pub hash: String,
    pub mac: String,
}

#[derive(Debug, Clone, Serialize, Deserialize, PartialEq, Eq)]
pub struct UnsignedAuditEntry {
    pub id: i64,
    pub timestamp: i64,
    pub actor: String,
    pub action: String,
    pub entity: String,
    pub payload_hash: String,
}

#[derive(Debug, Clone, Serialize, Deserialize, PartialEq, Eq)]
pub struct AuditVerification {
    pub valid: bool,
    pub length: usize,
    pub head_hash: Option<String>,
    pub reason: Option<String>,
}

fn canonical(entry: &UnsignedAuditEntry, prev_hash: Option<&str>) -> String {
    format!(
        "{}|{}|{}|{}|{}|{}|{}",
        entry.id,
        entry.timestamp,
        entry.actor,
        entry.action,
        entry.entity,
        entry.payload_hash,
        prev_hash.unwrap_or("GENESIS")
    )
}

fn hmac_hex(secret: &[u8], data: &[u8]) -> Result<String, String> {
    let mut mac = <HmacSha512 as KeyInit>::new_from_slice(secret)
        .map_err(|_| "invalid HMAC key".to_string())?;
    mac.update(data);
    Ok(hex::encode(mac.finalize().into_bytes()))
}

/// Sign one mutation, chaining it to the supplied previous hash.
pub fn sign_entry(
    secret: &[u8],
    entry: &UnsignedAuditEntry,
    prev_hash: Option<&str>,
) -> Result<AuditEntry, String> {
    let payload = canonical(entry, prev_hash);
    let hash = hex::encode(Sha256::digest(payload.as_bytes()));
    let mac = hmac_hex(secret, hash.as_bytes())?;

    Ok(AuditEntry {
        id: entry.id,
        timestamp: entry.timestamp,
        actor: entry.actor.clone(),
        action: entry.action.clone(),
        entity: entry.entity.clone(),
        payload_hash: entry.payload_hash.clone(),
        prev_hash: prev_hash.map(ToString::to_string),
        hash,
        mac,
    })
}

/// Append a new entry to an existing chain.
pub fn append(
    secret: &[u8],
    chain: &mut Vec<AuditEntry>,
    entry: &UnsignedAuditEntry,
) -> Result<AuditEntry, String> {
    let prev = chain.last().map(|item| item.hash.as_str());
    let signed = sign_entry(secret, entry, prev)?;
    chain.push(signed.clone());
    Ok(signed)
}

/// Verify every hash, MAC and chain link. Constant-time MAC comparison is
/// used so verification does not leak timing information.
pub fn verify_chain(secret: &[u8], chain: &[AuditEntry]) -> AuditVerification {
    let mut expected_prev: Option<String> = None;

    for (index, entry) in chain.iter().enumerate() {
        if entry.prev_hash != expected_prev {
            return AuditVerification {
                valid: false,
                length: chain.len(),
                head_hash: chain.last().map(|item| item.hash.clone()),
                reason: Some(format!("broken chain link at index {index}")),
            };
        }

        let unsigned = UnsignedAuditEntry {
            id: entry.id,
            timestamp: entry.timestamp,
            actor: entry.actor.clone(),
            action: entry.action.clone(),
            entity: entry.entity.clone(),
            payload_hash: entry.payload_hash.clone(),
        };
        let payload = canonical(&unsigned, entry.prev_hash.as_deref());
        let expected_hash = hex::encode(Sha256::digest(payload.as_bytes()));

        if entry.hash != expected_hash {
            return AuditVerification {
                valid: false,
                length: chain.len(),
                head_hash: chain.last().map(|item| item.hash.clone()),
                reason: Some(format!("hash mismatch at index {index}")),
            };
        }

        let expected_mac = match hmac_hex(secret, entry.hash.as_bytes()) {
            Ok(value) => value,
            Err(reason) => {
                return AuditVerification {
                    valid: false,
                    length: chain.len(),
                    head_hash: chain.last().map(|item| item.hash.clone()),
                    reason: Some(reason),
                };
            }
        };

        if !constant_time_eq(expected_mac.as_bytes(), entry.mac.as_bytes()) {
            return AuditVerification {
                valid: false,
                length: chain.len(),
                head_hash: chain.last().map(|item| item.hash.clone()),
                reason: Some(format!("MAC mismatch at index {index}")),
            };
        }

        expected_prev = Some(entry.hash.clone());
    }

    AuditVerification {
        valid: true,
        length: chain.len(),
        head_hash: chain.last().map(|item| item.hash.clone()),
        reason: None,
    }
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

/// Compute the SHA-256 hash used for the `payload_hash` field.
pub fn payload_hash(payload: &str) -> String {
    hex::encode(Sha256::digest(payload.as_bytes()))
}

#[cfg(test)]
mod tests {
    use super::*;

    fn entry(id: i64, action: &str) -> UnsignedAuditEntry {
        UnsignedAuditEntry {
            id,
            timestamp: 1_700_000_000 + id,
            actor: "user:1".to_string(),
            action: action.to_string(),
            entity: "invoice:42".to_string(),
            payload_hash: payload_hash(&format!("payload-{id}")),
        }
    }

    #[test]
    fn signed_chain_verifies() {
        let secret = b"audit-secret";
        let mut chain = Vec::new();
        append(secret, &mut chain, &entry(1, "create")).expect("append");
        append(secret, &mut chain, &entry(2, "update")).expect("append");
        append(secret, &mut chain, &entry(3, "export")).expect("append");

        let result = verify_chain(secret, &chain);
        assert!(result.valid);
        assert_eq!(result.length, 3);
    }

    #[test]
    fn tampered_payload_is_detected() {
        let secret = b"audit-secret";
        let mut chain = Vec::new();
        append(secret, &mut chain, &entry(1, "create")).expect("append");
        append(secret, &mut chain, &entry(2, "update")).expect("append");

        chain[1].action = "delete".to_string();
        assert!(!verify_chain(secret, &chain).valid);
    }

    #[test]
    fn wrong_secret_is_detected() {
        let mut chain = Vec::new();
        append(b"correct", &mut chain, &entry(1, "create")).expect("append");
        assert!(!verify_chain(b"wrong", &chain).valid);
    }
}
