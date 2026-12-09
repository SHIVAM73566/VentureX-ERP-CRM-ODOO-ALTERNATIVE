//! VentureX ERP & CRM five-layer security engine.
//!
//! Layer 1: hybrid RSA-4096 OAEP + AES-256-GCM end-to-end encryption.
//! Layer 2: SHA-256 hash-chained, HMAC-SHA512 authenticated audit ledger.
//! Layer 3: offline/online license token verification (HMAC, RSA-PSS, Ed25519).
//! Layer 4: streaming CSV/JSON import sanitizer and schema validator.
//! Layer 5: exact integer financial and tax arithmetic.

pub mod audit;
pub mod billing_policy;
pub mod crypto;
pub mod decimal;
pub mod license;
pub mod sanitize;
pub mod zero_trust;

/// Engine result type. Errors are human-readable and never contain secrets.
pub type EngineResult<T> = Result<T, String>;

/// Marker used by the CLI health check.
pub const ENGINE_VERSION: &str = env!("CARGO_PKG_VERSION");
