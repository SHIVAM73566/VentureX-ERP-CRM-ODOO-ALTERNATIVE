//! Layer 5: exact decimal financial and tax engine.
//!
//! All arithmetic uses checked `i128` integers. Prices are stored in cents
//! (scale 2), quantities in thousandths (scale 3) and tax rates in basis
//! points of a percent (scale 4). No floating point value is ever created.

use serde::{Deserialize, Serialize};

pub const PRICE_SCALE: u32 = 2;
pub const QUANTITY_SCALE: u32 = 3;
pub const RATE_SCALE: u32 = 4;

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct LedgerItem {
    #[serde(default)]
    pub description: String,
    pub quantity: String,
    pub unit_price: String,
    #[serde(default = "default_tax_rate")]
    pub tax_rate: String,
}

fn default_tax_rate() -> String {
    "0".to_string()
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct LedgerRequest {
    #[serde(default = "default_currency")]
    pub currency: String,
    pub items: Vec<LedgerItem>,
}

fn default_currency() -> String {
    "USD".to_string()
}

#[derive(Debug, Clone, Serialize, Deserialize, PartialEq, Eq)]
pub struct LedgerLine {
    pub description: String,
    pub quantity: String,
    pub unit_price: String,
    pub tax_rate: String,
    pub subtotal: String,
    pub tax: String,
    pub total: String,
    pub quantity_milli: i128,
    pub unit_price_cents: i128,
    pub subtotal_cents: i128,
    pub tax_cents: i128,
    pub total_cents: i128,
}

#[derive(Debug, Clone, Serialize, Deserialize, PartialEq, Eq)]
pub struct LedgerResult {
    pub currency: String,
    pub lines: Vec<LedgerLine>,
    pub subtotal: String,
    pub tax: String,
    pub total: String,
    pub subtotal_cents: i128,
    pub tax_cents: i128,
    pub total_cents: i128,
}

pub fn calculate(request: &LedgerRequest) -> Result<LedgerResult, String> {
    if request.items.is_empty() {
        return Err("ledger requires at least one line item".to_string());
    }

    let mut lines = Vec::with_capacity(request.items.len());
    let mut subtotal_cents: i128 = 0;
    let mut tax_cents: i128 = 0;

    for item in &request.items {
        let quantity_milli = parse_scaled(&item.quantity, QUANTITY_SCALE)?;
        let unit_price_cents = parse_scaled(&item.unit_price, PRICE_SCALE)?;
        let rate = parse_scaled(&item.tax_rate, RATE_SCALE)?;

        if rate < 0 {
            return Err("tax rate must not be negative".to_string());
        }

        let line_subtotal = div_round_half_up(
            quantity_milli
                .checked_mul(unit_price_cents)
                .ok_or_else(|| "line subtotal overflow".to_string())?,
            10_i128.pow(QUANTITY_SCALE),
        )?;
        let line_tax = div_round_half_up(
            line_subtotal
                .checked_mul(rate)
                .ok_or_else(|| "line tax overflow".to_string())?,
            10_i128.pow(RATE_SCALE),
        )?;
        let line_total = line_subtotal
            .checked_add(line_tax)
            .ok_or_else(|| "line total overflow".to_string())?;

        subtotal_cents = subtotal_cents
            .checked_add(line_subtotal)
            .ok_or_else(|| "invoice subtotal overflow".to_string())?;
        tax_cents = tax_cents
            .checked_add(line_tax)
            .ok_or_else(|| "invoice tax overflow".to_string())?;

        lines.push(LedgerLine {
            description: item.description.clone(),
            quantity: format_scaled(quantity_milli, QUANTITY_SCALE),
            unit_price: format_scaled(unit_price_cents, PRICE_SCALE),
            tax_rate: format_scaled(rate, RATE_SCALE),
            subtotal: format_scaled(line_subtotal, PRICE_SCALE),
            tax: format_scaled(line_tax, PRICE_SCALE),
            total: format_scaled(line_total, PRICE_SCALE),
            quantity_milli,
            unit_price_cents,
            subtotal_cents: line_subtotal,
            tax_cents: line_tax,
            total_cents: line_total,
        });
    }

    let total_cents = subtotal_cents
        .checked_add(tax_cents)
        .ok_or_else(|| "invoice total overflow".to_string())?;

    Ok(LedgerResult {
        currency: request.currency.to_ascii_uppercase(),
        lines,
        subtotal: format_scaled(subtotal_cents, PRICE_SCALE),
        tax: format_scaled(tax_cents, PRICE_SCALE),
        total: format_scaled(total_cents, PRICE_SCALE),
        subtotal_cents,
        tax_cents,
        total_cents,
    })
}

/// Parse a decimal string into a fixed-scale integer without floats.
pub fn parse_scaled(input: &str, scale: u32) -> Result<i128, String> {
    let text = input.trim();
    if text.is_empty() {
        return Err("empty decimal value".to_string());
    }

    let (negative, digits) = match text.strip_prefix('-') {
        Some(rest) => (true, rest),
        None => (false, text.strip_prefix('+').unwrap_or(text)),
    };

    if digits.is_empty() || digits.len() > 40 {
        return Err("invalid decimal value".to_string());
    }

    let mut parts = digits.split('.');
    let whole = parts.next().unwrap_or_default();
    let fraction = parts.next().unwrap_or_default();
    if parts.next().is_some() {
        return Err("invalid decimal value".to_string());
    }
    if whole.is_empty() && fraction.is_empty() {
        return Err("invalid decimal value".to_string());
    }
    if !whole.chars().all(|c| c.is_ascii_digit()) || !fraction.chars().all(|c| c.is_ascii_digit()) {
        return Err("invalid decimal value".to_string());
    }
    if fraction.len() > scale as usize {
        return Err(format!("too many decimal places (max {scale})"));
    }

    let whole_value = if whole.is_empty() {
        0_i128
    } else {
        whole
            .parse::<i128>()
            .map_err(|_| "decimal value out of range".to_string())?
    };

    let mut fraction_value: i128 = if fraction.is_empty() {
        0
    } else {
        fraction
            .parse::<i128>()
            .map_err(|_| "decimal value out of range".to_string())?
    };
    for _ in fraction.len()..scale as usize {
        fraction_value *= 10;
    }

    let factor = 10_i128
        .checked_pow(scale)
        .ok_or_else(|| "decimal scale overflow".to_string())?;
    let scaled = whole_value
        .checked_mul(factor)
        .and_then(|value| value.checked_add(fraction_value))
        .ok_or_else(|| "decimal value out of range".to_string())?;

    Ok(if negative { -scaled } else { scaled })
}

pub fn format_scaled(value: i128, scale: u32) -> String {
    let factor = 10_i128.pow(scale);
    let sign = if value < 0 { "-" } else { "" };
    let absolute = value.unsigned_abs();
    let whole = absolute / factor.unsigned_abs();
    let fraction = absolute % factor.unsigned_abs();
    format!("{sign}{whole}.{fraction:0width$}", width = scale as usize)
}

fn div_round_half_up(numerator: i128, denominator: i128) -> Result<i128, String> {
    if denominator <= 0 {
        return Err("division by non-positive denominator".to_string());
    }
    let half = denominator / 2;
    if numerator >= 0 {
        numerator
            .checked_add(half)
            .map(|value| value / denominator)
            .ok_or_else(|| "rounding overflow".to_string())
    } else {
        let positive = numerator
            .checked_neg()
            .ok_or_else(|| "rounding overflow".to_string())?;
        positive
            .checked_add(half)
            .map(|value| -(value / denominator))
            .ok_or_else(|| "rounding overflow".to_string())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn exact_invoice_totals_and_tax_split() {
        let request = LedgerRequest {
            currency: "usd".to_string(),
            items: vec![LedgerItem {
                description: "Widget".to_string(),
                quantity: "2".to_string(),
                unit_price: "19.99".to_string(),
                tax_rate: "0.1800".to_string(),
            }],
        };

        let result = calculate(&request).expect("calculate");
        assert_eq!(result.subtotal_cents, 3_998);
        assert_eq!(result.tax_cents, 720);
        assert_eq!(result.total_cents, 4_718);
        assert_eq!(result.subtotal, "39.98");
        assert_eq!(result.tax, "7.20");
        assert_eq!(result.total, "47.18");
        assert_eq!(result.currency, "USD");
    }

    #[test]
    fn fractional_quantities_are_exact() {
        let request = LedgerRequest {
            currency: "USD".to_string(),
            items: vec![LedgerItem {
                description: "Cable".to_string(),
                quantity: "2.500".to_string(),
                unit_price: "4.00".to_string(),
                tax_rate: "0".to_string(),
            }],
        };
        let result = calculate(&request).expect("calculate");
        assert_eq!(result.subtotal_cents, 1_000);
        assert_eq!(result.total_cents, 1_000);
    }

    #[test]
    fn more_decimals_than_supported_is_rejected() {
        assert!(parse_scaled("1.999", 2).is_err());
        assert!(parse_scaled("abc", 2).is_err());
        assert!(parse_scaled("", 2).is_err());
    }

    #[test]
    fn overflow_is_rejected_instead_of_wrapping() {
        let request = LedgerRequest {
            currency: "USD".to_string(),
            items: vec![LedgerItem {
                description: "Overflow".to_string(),
                quantity: "999999999999999999999999999999".to_string(),
                unit_price: "999999999999999999999999999999".to_string(),
                tax_rate: "0".to_string(),
            }],
        };
        assert!(calculate(&request).is_err());
    }

    #[test]
    fn formatting_preserves_negative_values() {
        assert_eq!(format_scaled(-1_234, 2), "-12.34");
        assert_eq!(format_scaled(5, 2), "0.05");
        assert_eq!(format_scaled(1_000, 3), "1.000");
    }
}
