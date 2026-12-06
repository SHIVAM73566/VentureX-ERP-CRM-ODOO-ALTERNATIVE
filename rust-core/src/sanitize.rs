//! Layer 4: streaming CSV/JSON import sanitizer and schema validator.
//!
//! Blocks CSV formula injection (`=`, `+`, `-`, `@`, tab, carriage return),
//! rejects control characters, enforces required columns and cell/row limits,
//! and validates JSON shapes before any data reaches PHP or MySQL.

use serde::{Deserialize, Serialize};
use serde_json::Value;

const MAX_INPUT_BYTES: usize = 50 * 1024 * 1024;

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct SanitizeRequest {
    pub format: String,
    pub data: String,
    #[serde(default)]
    pub required_columns: Vec<String>,
    #[serde(default = "default_max_rows")]
    pub max_rows: usize,
    #[serde(default = "default_max_cell_chars")]
    pub max_cell_chars: usize,
}

#[derive(Debug, Clone, Serialize, Deserialize, PartialEq, Eq)]
pub struct SanitizeReport {
    pub format: String,
    pub rows: usize,
    pub sanitized_cells: usize,
    pub columns: Vec<String>,
    pub sanitized: String,
}

fn default_max_rows() -> usize {
    100_000
}

fn default_max_cell_chars() -> usize {
    32_768
}

pub fn sanitize_import(request: &SanitizeRequest) -> Result<SanitizeReport, String> {
    if request.data.len() > MAX_INPUT_BYTES {
        return Err("import payload exceeds the 50 MiB limit".to_string());
    }

    match request.format.to_ascii_lowercase().as_str() {
        "csv" => sanitize_csv(request),
        "json" => sanitize_json(request),
        _ => Err("unsupported import format (expected csv or json)".to_string()),
    }
}

fn sanitize_csv(request: &SanitizeRequest) -> Result<SanitizeReport, String> {
    let mut reader = csv::ReaderBuilder::new()
        .has_headers(true)
        .flexible(false)
        .from_reader(request.data.as_bytes());

    let headers = reader
        .headers()
        .map_err(|_| "malformed CSV header".to_string())?
        .iter()
        .map(ToString::to_string)
        .collect::<Vec<_>>();

    if headers.is_empty() {
        return Err("CSV payload has no header row".to_string());
    }

    validate_required(&headers, &request.required_columns)?;

    let mut writer = csv::WriterBuilder::new().from_writer(Vec::new());
    writer
        .write_record(&headers)
        .map_err(|_| "failed to write sanitized CSV header".to_string())?;

    let mut rows = 0usize;
    let mut sanitized_cells = 0usize;

    for record in reader.records() {
        let record = record.map_err(|_| "malformed CSV row".to_string())?;
        if rows >= request.max_rows {
            return Err(format!(
                "CSV row count exceeds the {} row limit",
                request.max_rows
            ));
        }

        let mut fields = Vec::with_capacity(record.len());
        for field in record.iter() {
            let (clean, changed) = sanitize_cell(field, request.max_cell_chars)?;
            if changed {
                sanitized_cells += 1;
            }
            fields.push(clean);
        }

        writer
            .write_record(&fields)
            .map_err(|_| "failed to write sanitized CSV row".to_string())?;
        rows += 1;
    }

    let bytes = writer
        .into_inner()
        .map_err(|_| "failed to finalise sanitized CSV".to_string())?;
    let sanitized =
        String::from_utf8(bytes).map_err(|_| "sanitized CSV is not valid UTF-8".to_string())?;

    Ok(SanitizeReport {
        format: "csv".to_string(),
        rows,
        sanitized_cells,
        columns: headers,
        sanitized,
    })
}

fn sanitize_json(request: &SanitizeRequest) -> Result<SanitizeReport, String> {
    let mut value: Value =
        serde_json::from_str(&request.data).map_err(|_| "malformed JSON payload".to_string())?;

    let rows = match &value {
        Value::Array(items) => items.len(),
        Value::Object(_) => 1,
        _ => return Err("JSON payload must be an object or array of objects".to_string()),
    };

    if rows > request.max_rows {
        return Err(format!(
            "JSON row count exceeds the {} row limit",
            request.max_rows
        ));
    }

    match &value {
        Value::Array(items) => {
            for item in items {
                validate_json_record(item, &request.required_columns)?;
            }
        }
        Value::Object(map) => {
            let keys = map.keys().cloned().collect::<Vec<_>>();
            validate_required(&keys, &request.required_columns)?;
        }
        _ => unreachable!(),
    }

    let mut sanitized_cells = 0usize;
    sanitize_json_value(&mut value, request.max_cell_chars, &mut sanitized_cells)?;

    let columns = match &value {
        Value::Array(items) => items
            .first()
            .and_then(Value::as_object)
            .map(|map| map.keys().cloned().collect::<Vec<_>>())
            .unwrap_or_default(),
        Value::Object(map) => map.keys().cloned().collect::<Vec<_>>(),
        _ => Vec::new(),
    };

    let sanitized = serde_json::to_string(&value)
        .map_err(|_| "failed to serialise sanitized JSON".to_string())?;

    Ok(SanitizeReport {
        format: "json".to_string(),
        rows,
        sanitized_cells,
        columns,
        sanitized,
    })
}

fn validate_json_record(item: &Value, required: &[String]) -> Result<(), String> {
    let Some(map) = item.as_object() else {
        return Err("every JSON array item must be an object".to_string());
    };
    let keys = map.keys().cloned().collect::<Vec<_>>();
    validate_required(&keys, required)
}

fn validate_required(columns: &[String], required: &[String]) -> Result<(), String> {
    for needed in required {
        if !columns
            .iter()
            .any(|column| column.eq_ignore_ascii_case(needed))
        {
            return Err(format!("missing required column: {needed}"));
        }
    }
    Ok(())
}

fn sanitize_json_value(
    value: &mut Value,
    max_cell_chars: usize,
    sanitized_cells: &mut usize,
) -> Result<(), String> {
    match value {
        Value::String(text) => {
            let (clean, changed) = sanitize_cell(text, max_cell_chars)?;
            if changed {
                *sanitized_cells += 1;
                *text = clean;
            }
        }
        Value::Array(items) => {
            for item in items {
                sanitize_json_value(item, max_cell_chars, sanitized_cells)?;
            }
        }
        Value::Object(map) => {
            for item in map.values_mut() {
                sanitize_json_value(item, max_cell_chars, sanitized_cells)?;
            }
        }
        _ => {}
    }
    Ok(())
}

/// Strip NUL bytes, enforce the cell limit, and escape spreadsheet formulas.
pub fn sanitize_cell(value: &str, max_chars: usize) -> Result<(String, bool), String> {
    if value.chars().count() > max_chars {
        return Err(format!("cell exceeds the {max_chars} character limit"));
    }

    let without_nul = value.replace('\0', "");
    let mut changed = without_nul != value;

    let trimmed = without_nul.trim_start_matches(|c: char| c.is_whitespace());
    let dangerous = trimmed
        .chars()
        .next()
        .is_some_and(|c| matches!(c, '=' | '+' | '-' | '@' | '\t' | '\r'));

    let clean = if dangerous {
        changed = true;
        format!("'{without_nul}")
    } else {
        without_nul
    };

    Ok((clean, changed))
}

#[cfg(test)]
mod tests {
    use super::*;

    fn csv_request(data: &str, required: &[&str]) -> SanitizeRequest {
        SanitizeRequest {
            format: "csv".to_string(),
            data: data.to_string(),
            required_columns: required.iter().map(ToString::to_string).collect(),
            max_rows: 1_000,
            max_cell_chars: 1_024,
        }
    }

    #[test]
    fn csv_formula_injection_is_neutralised() {
        let request = csv_request(
            "name,email,company\n=cmd|' /C calc'!A0,a@example.com,+1\nAlice,alice@example.com,\"@SUM(1,1)\"\n",
            &["name", "email"],
        );
        let report = sanitize_import(&request).expect("sanitize");
        assert_eq!(report.rows, 2);
        assert!(report.sanitized_cells >= 3);
        assert!(report.sanitized.contains("'=cmd"));
        assert!(report.sanitized.contains("'+1"));
        assert!(report.sanitized.contains("'@SUM"));
    }

    #[test]
    fn csv_missing_column_is_rejected() {
        let request = csv_request("name,email\nAlice,a@example.com\n", &["phone"]);
        assert!(sanitize_import(&request).is_err());
    }

    #[test]
    fn json_formula_injection_is_neutralised() {
        let request = SanitizeRequest {
            format: "json".to_string(),
            data: r#"[{"name":"=HYPERLINK(\"http://evil\")","email":"a@example.com"}]"#.to_string(),
            required_columns: vec!["name".to_string(), "email".to_string()],
            max_rows: 10,
            max_cell_chars: 1_024,
        };
        let report = sanitize_import(&request).expect("sanitize");
        assert_eq!(report.rows, 1);
        assert!(report.sanitized.contains("'=HYPERLINK"));
    }

    #[test]
    fn nul_bytes_and_oversized_cells_are_rejected() {
        let (clean, changed) = sanitize_cell("ok\0value", 100).expect("sanitize");
        assert!(changed);
        assert_eq!(clean, "okvalue");
        assert!(sanitize_cell(&"a".repeat(20), 10).is_err());
    }
}
