//! Command line JSON stdin/stdout interface for the VentureX security engine.

use std::fs;
use std::io::Read;
use std::path::{Path, PathBuf};
use std::time::{SystemTime, UNIX_EPOCH};

use serde_json::{json, Value};
use venturex_security_engine::audit::{self, AuditEntry, UnsignedAuditEntry};
use venturex_security_engine::crypto::{self, Envelope, DEFAULT_RSA_BITS};
use venturex_security_engine::decimal::{self, LedgerRequest};
use venturex_security_engine::license;
use venturex_security_engine::sanitize::{self, SanitizeRequest};
use venturex_security_engine::ENGINE_VERSION;

fn main() {
    match run() {
        Ok(output) => {
            println!(
                "{}",
                serde_json::to_string(&output).unwrap_or_else(|_| "{}".to_string())
            );
        }
        Err(error) => {
            println!("{}", json!({ "ok": false, "error": error }));
            std::process::exit(1);
        }
    }
}

fn run() -> Result<Value, String> {
    let command = std::env::args()
        .nth(1)
        .unwrap_or_else(|| "health-check".to_string());

    if command == "health-check" {
        return Ok(json!({
            "ok": true,
            "engine": "venturex-security-engine",
            "version": ENGINE_VERSION,
            "layers": [
                "hybrid-rsa4096-aes256gcm",
                "sha256-hmac-sha512-audit-ledger",
                "license-verifier-hmac-rsapss-ed25519",
                "csv-json-sanitizer",
                "exact-decimal-finance"
            ]
        }));
    }

    let input = read_stdin()?;

    match command.as_str() {
        "rsa-keygen" => rsa_keygen(&input),
        "e2e-encrypt" => e2e_encrypt(&input),
        "e2e-decrypt" => e2e_decrypt(&input),
        "sign-audit" => sign_audit(&input),
        "verify-audit" => verify_audit(&input),
        "verify-license" => verify_license(&input),
        "verify-detached-ed25519" => verify_detached_ed25519(&input),
        "sanitize-import" => sanitize_import(&input),
        "calc-ledger" => calc_ledger(&input),
        other => Err(format!("unknown command: {other}")),
    }
}

fn read_stdin() -> Result<String, String> {
    let mut buffer = String::new();
    std::io::stdin()
        .read_to_string(&mut buffer)
        .map_err(|_| "failed to read stdin".to_string())?;
    if buffer.trim().is_empty() {
        Ok("{}".to_string())
    } else {
        Ok(buffer)
    }
}

fn parse(input: &str) -> Result<Value, String> {
    serde_json::from_str(input).map_err(|_| "invalid JSON input".to_string())
}

fn text(value: &Value, key: &str) -> Result<String, String> {
    value
        .get(key)
        .and_then(Value::as_str)
        .map(ToString::to_string)
        .ok_or_else(|| format!("missing string field: {key}"))
}

fn optional_text(value: &Value, key: &str) -> Option<String> {
    value
        .get(key)
        .and_then(Value::as_str)
        .map(ToString::to_string)
}

fn read_pem(value: &Value, inline_key: &str, path_key: &str) -> Result<String, String> {
    if let Some(pem) = optional_text(value, inline_key) {
        return Ok(pem);
    }
    if let Some(path) = optional_text(value, path_key) {
        return fs::read_to_string(path).map_err(|_| format!("failed to read {path_key}"));
    }
    Err(format!("missing {inline_key} or {path_key}"))
}

fn rsa_keygen(input: &str) -> Result<Value, String> {
    let value = parse(input)?;
    let bits = value
        .get("bits")
        .and_then(Value::as_u64)
        .map(|item| item as usize)
        .unwrap_or(DEFAULT_RSA_BITS);
    let out_dir = optional_text(&value, "out_dir").unwrap_or_else(|| ".".to_string());
    let out_dir = PathBuf::from(out_dir);
    fs::create_dir_all(&out_dir)
        .map_err(|_| "failed to create key output directory".to_string())?;

    let (private, public) = crypto::generate_keypair(bits)?;
    let private_pem = crypto::private_key_to_pem(&private)?;
    let public_pem = crypto::public_key_to_pem(&public)?;
    let fingerprint = crypto::public_key_fingerprint(&public)?;

    let private_path = out_dir.join("venturex_private.pem");
    let public_path = out_dir.join("venturex_public.pem");
    write_private(&private_path, private_pem.as_bytes())?;
    fs::write(&public_path, public_pem.as_bytes())
        .map_err(|_| "failed to write public key".to_string())?;

    Ok(json!({
        "ok": true,
        "algorithm": "RSA-OAEP-SHA256",
        "bits": bits,
        "private_path": private_path.display().to_string(),
        "public_path": public_path.display().to_string(),
        "public_fingerprint_sha256": fingerprint
    }))
}

fn write_private(path: &Path, bytes: &[u8]) -> Result<(), String> {
    fs::write(path, bytes).map_err(|_| "failed to write private key".to_string())?;

    #[cfg(unix)]
    {
        use std::os::unix::fs::PermissionsExt;
        let permissions = fs::Permissions::from_mode(0o600);
        fs::set_permissions(path, permissions)
            .map_err(|_| "failed to restrict private key permissions".to_string())?;
    }

    Ok(())
}

fn e2e_encrypt(input: &str) -> Result<Value, String> {
    let value = parse(input)?;
    let public_pem = read_pem(&value, "public_key_pem", "public_key_path")?;
    let plaintext = text(&value, "plaintext")?;
    let envelope = crypto::encrypt(&public_pem, &plaintext)?;
    Ok(json!({ "ok": true, "envelope": envelope }))
}

fn e2e_decrypt(input: &str) -> Result<Value, String> {
    let value = parse(input)?;
    let private_pem = read_pem(&value, "private_key_pem", "private_key_path")?;
    let envelope: Envelope = serde_json::from_value(
        value
            .get("envelope")
            .cloned()
            .ok_or_else(|| "missing envelope".to_string())?,
    )
    .map_err(|_| "invalid envelope".to_string())?;
    let plaintext = crypto::decrypt(&private_pem, &envelope)?;
    Ok(json!({ "ok": true, "plaintext": plaintext }))
}

fn sign_audit(input: &str) -> Result<Value, String> {
    let value = parse(input)?;
    let secret = text(&value, "secret")?;
    let entry: UnsignedAuditEntry = serde_json::from_value(
        value
            .get("entry")
            .cloned()
            .ok_or_else(|| "missing entry".to_string())?,
    )
    .map_err(|_| "invalid audit entry".to_string())?;
    let prev_hash = optional_text(&value, "prev_hash");
    let signed = audit::sign_entry(secret.as_bytes(), &entry, prev_hash.as_deref())?;
    Ok(json!({ "ok": true, "entry": signed }))
}

fn verify_audit(input: &str) -> Result<Value, String> {
    let value = parse(input)?;
    let secret = text(&value, "secret")?;
    let entries: Vec<AuditEntry> = serde_json::from_value(
        value
            .get("entries")
            .cloned()
            .ok_or_else(|| "missing entries".to_string())?,
    )
    .map_err(|_| "invalid audit entries".to_string())?;
    let result = audit::verify_chain(secret.as_bytes(), &entries);
    Ok(json!({ "ok": true, "verification": result }))
}

fn verify_license(input: &str) -> Result<Value, String> {
    let value = parse(input)?;
    let token = text(&value, "token")?;
    let domain = text(&value, "domain")?;
    let scheme = optional_text(&value, "scheme").unwrap_or_else(|| "hmac".to_string());
    let now = value
        .get("now")
        .and_then(Value::as_i64)
        .unwrap_or_else(current_unix);
    let used_nonces: Vec<String> = value
        .get("used_nonces")
        .and_then(Value::as_array)
        .map(|items| {
            items
                .iter()
                .filter_map(Value::as_str)
                .map(ToString::to_string)
                .collect()
        })
        .unwrap_or_default();

    let result = match scheme.as_str() {
        "hmac" => {
            let secret = text(&value, "secret")?;
            license::verify_license_hmac(secret.as_bytes(), &token, &domain, now, &used_nonces)
        }
        "rsa-pss" => {
            let public_pem = read_pem(&value, "public_key_pem", "public_key_path")?;
            license::verify_license_rsa_pss(&public_pem, &token, &domain, now, &used_nonces)
        }
        "ed25519" => {
            let public_hex = text(&value, "public_key_hex")?;
            license::verify_license_ed25519(&public_hex, &token, &domain, now, &used_nonces)
        }
        other => return Err(format!("unsupported license scheme: {other}")),
    };

    Ok(json!({ "ok": true, "verification": result }))
}

fn verify_detached_ed25519(input: &str) -> Result<Value, String> {
    let value = parse(input)?;
    let public_hex = text(&value, "public_key_hex")?;
    let message = text(&value, "message")?;
    let signature = text(&value, "signature")?;
    let valid = license::verify_detached_ed25519_b64(&public_hex, &message, &signature)?;

    Ok(json!({ "ok": true, "valid": valid }))
}

fn sanitize_import(input: &str) -> Result<Value, String> {
    let request: SanitizeRequest =
        serde_json::from_str(input).map_err(|_| "invalid sanitize-import request".to_string())?;
    let report = sanitize::sanitize_import(&request)?;
    Ok(json!({ "ok": true, "report": report }))
}

fn calc_ledger(input: &str) -> Result<Value, String> {
    let request: LedgerRequest =
        serde_json::from_str(input).map_err(|_| "invalid calc-ledger request".to_string())?;
    let result = decimal::calculate(&request)?;
    Ok(json!({ "ok": true, "ledger": result }))
}

fn current_unix() -> i64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map(|duration| duration.as_secs() as i64)
        .unwrap_or(0)
}
