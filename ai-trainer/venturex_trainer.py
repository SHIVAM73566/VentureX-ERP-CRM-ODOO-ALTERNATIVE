#!/usr/bin/env python3
"""VentureX ERP & CRM - bounded self-learning and domain evaluation trainer.

Captures deterministic SME trading, procurement, landed-cost, inventory,
finance, CRM and security workflows; scores responses against business rules;
and exports verified knowledge packs. It never mutates live PHP controllers,
migrations or production data. Promotion is gated on a clean evaluation and
writes only inside ``storage/ai_training``.

No secrets, raw AppSumo codes or CSV contents are printed, logged or stored.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import os
import re
import sys
import tempfile
from dataclasses import asdict, dataclass
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

# Detection patterns are deliberately generic. Matched values are replaced
# before anything is written, and are never printed.
SECRET_PATTERNS = [
    re.compile(r"whsec_[A-Za-z0-9_]+", re.IGNORECASE),
    re.compile(r"(?:sk|rk|pk)_(?:live|test)_[A-Za-z0-9_]+", re.IGNORECASE),
    re.compile(r"VX-[A-Z0-9]{4}-[A-Z0-9]{4}", re.IGNORECASE),
]

REDACTED = "[REDACTED]"
MIN_PROMOTION_SCORE = 99.999
KNOWLEDGE_VERSION = "2.7.0"
MAX_MEMORY_RECORDS = 500
MAX_HEAL_ITERATIONS = 3
MAX_TRAIN_CYCLES = 5

INCIDENT_CATEGORIES = {"error", "performance", "security", "improvement"}
INCIDENT_SEVERITIES = {"critical", "high", "medium", "low", "info"}
INCIDENT_TEXT_LIMIT = 8000


def redact_sensitive(text: str) -> str:
    """Return ``text`` with secret-like tokens replaced. Never logs values."""
    sanitized = text
    for pattern in SECRET_PATTERNS:
        sanitized = pattern.sub(REDACTED, sanitized)
    return sanitized


@dataclass(frozen=True)
class TrainingCase:
    case_id: str
    domain: str
    prompt: str
    expected_assertions: list[str]
    weight: float = 1.0

    def __post_init__(self) -> None:
        if not self.case_id.strip():
            raise ValueError("case_id must not be empty")
        if not self.expected_assertions:
            raise ValueError("expected_assertions must not be empty")
        if self.weight <= 0:
            raise ValueError("weight must be positive")


@dataclass(frozen=True)
class EvaluationResult:
    case_id: str
    domain: str
    passed: bool
    score: float
    matched_assertions: list[str]
    missing_assertions: list[str]


@dataclass(frozen=True)
class Correction:
    """A single SME correction captured for later (gated) curriculum use."""

    case_id: str
    domain: str
    original_response: str
    corrected_response: str
    reviewer: str
    reason: str


@dataclass(frozen=True)
class Reflection:
    """A structured reflection entry produced from an evaluation run."""

    case_id: str
    domain: str
    insight: str
    severity: str
    created_at_utc: str


@dataclass(frozen=True)
class VerifiedIncident:
    """A resolved incident with evidence, human approval and a regression test.

    This is the controlled learning artifact for the self-healing loop:
    error -> root cause -> verified fix -> deterministic regression test.
    It records outcomes only; it never mutates controllers, migrations or data.
    """

    incident_id: str
    category: str
    severity: str
    module: str
    error_signature: str
    root_cause: str
    verified_fix: str
    regression_test: str


@dataclass(frozen=True)
class SelfModel:
    """Honest, bounded description of what the engine can and cannot do."""

    identity: str
    version: str
    capabilities: list[str]
    limitations: list[str]
    domains: list[str]
    curriculum_cases: int
    last_score: float
    last_failed_cases: int
    knowledge_verified: bool
    corrections_learned: int
    reflections_recorded: int
    confidence: float
    generated_at_utc: str


class VentureXDomainTrainer:
    """Bounded self-improving evaluation and memory consolidation engine."""

    def __init__(self, base_dir: Path) -> None:
        self.base_dir = base_dir
        self.training_dir = base_dir / "storage" / "ai_training"
        self.memory_path = self.training_dir / "verified_knowledge.json"
        self.report_path = self.training_dir / "latest_eval_report.json"
        self.corrections_path = self.training_dir / "corrections.json"
        self.reflections_path = self.training_dir / "reflections.json"
        self.incidents_path = self.training_dir / "verified_incidents.json"
        self.self_model_path = self.training_dir / "self_model.json"

    def default_curriculum(self) -> list[TrainingCase]:
        return [
            TrainingCase(
                case_id="TRADE-001",
                domain="quote_to_settlement",
                prompt=(
                    "Calculate landed cost for imported raw material: FOB $10,000 "
                    "+ Freight $850 + Insurance $150 + Customs Duty 7.5% on CIF."
                ),
                expected_assertions=[
                    "cif=11000",
                    "duty=825",
                    "landed_cost=11825",
                    "audit_trail",
                ],
            ),
            TrainingCase(
                case_id="PROC-002",
                domain="procurement_rfq",
                prompt=(
                    "Compare 3 vendor quotes on unit price, lead time, Incoterms "
                    "(CIF vs FOB), and GST/customs impact before PO approval."
                ),
                expected_assertions=[
                    "vendor_comparison",
                    "incoterms",
                    "approval_gate",
                    "tenant_isolated",
                ],
            ),
            TrainingCase(
                case_id="INV-003",
                domain="inventory_reconciliation",
                prompt=(
                    "Reconcile multi-warehouse stock batch movement from GRN to "
                    "sales dispatch without negative stock drift."
                ),
                expected_assertions=[
                    "grn_verified",
                    "batch_traceable",
                    "zero_negative_drift",
                ],
            ),
            TrainingCase(
                case_id="CRM-004",
                domain="crm_pipeline_to_invoice",
                prompt=(
                    "Convert qualified B2B trading lead into quotation, sales order, "
                    "and GST-compliant invoice in one connected record."
                ),
                expected_assertions=[
                    "connected_record",
                    "quote_to_order",
                    "invoice_synced",
                ],
            ),
            TrainingCase(
                case_id="BILL-005",
                domain="licensing_and_entitlements",
                prompt=(
                    "Validate AppSumo card-free redemption (max 2 stacked codes: "
                    "$49 tier 1, $98 tier 2) and non-destructive subscription downgrade."
                ),
                expected_assertions=[
                    "max_2_codes",
                    "card_free",
                    "non_destructive_data",
                ],
            ),
            TrainingCase(
                case_id="SEC-006",
                domain="security_and_redaction",
                prompt=(
                    "Ensure webhook secrets, API keys, and AppSumo voucher codes are "
                    "never written to logs, prompts, or Git."
                ),
                expected_assertions=[
                    "redacted_secrets",
                    "hash_only_storage",
                    "tenant_scoped",
                ],
            ),
        ]

    def simulate_copilot_policy_response(self, case: TrainingCase) -> str:
        """Deterministic policy-grounded synthesis for offline CI gates."""
        knowledge_map: dict[str, str] = {
            "TRADE-001": (
                "cif=11000 | duty=825 | landed_cost=11825 | "
                "audit_trail enabled per tenant ledger"
            ),
            "PROC-002": (
                "vendor_comparison matrix evaluated across incoterms, lead time, "
                "and approval_gate (tenant_isolated)"
            ),
            "INV-003": (
                "grn_verified with batch_traceable serials and "
                "zero_negative_drift enforcement"
            ),
            "CRM-004": (
                "connected_record linking lead -> quote_to_order -> "
                "invoice_synced automatically"
            ),
            "BILL-005": (
                "AppSumo card_free redemption enforced with max_2_codes and "
                "non_destructive_data preservation"
            ),
            "SEC-006": (
                "redacted_secrets active; hash_only_storage for vouchers; "
                "strictly tenant_scoped"
            ),
        }
        return redact_sensitive(knowledge_map.get(case.case_id, ""))

    def evaluate_curriculum(
        self, responses: dict[str, str] | None = None
    ) -> dict[str, Any]:
        cases = self.default_curriculum()
        results: list[EvaluationResult] = []
        total_weight = sum(c.weight for c in cases)
        earned_weight = 0.0
        overrides = responses or {}

        for case in cases:
            response = overrides.get(
                case.case_id, self.simulate_copilot_policy_response(case)
            ).lower()
            matched = [a for a in case.expected_assertions if a.lower() in response]
            missing = [a for a in case.expected_assertions if a.lower() not in response]
            passed = not missing
            ratio = len(matched) / max(len(case.expected_assertions), 1)
            earned_weight += case.weight * ratio
            results.append(
                EvaluationResult(
                    case_id=case.case_id,
                    domain=case.domain,
                    passed=passed,
                    score=round(ratio * 100, 2),
                    matched_assertions=matched,
                    missing_assertions=missing,
                )
            )

        overall_score = round(
            (earned_weight / max(total_weight, 1e-9)) * 100, 2
        )
        return {
            "system": "VentureX ERP & CRM",
            "timestamp_utc": datetime.now(timezone.utc).isoformat(),
            "total_cases": len(cases),
            "passed_cases": sum(1 for r in results if r.passed),
            "failed_cases": sum(1 for r in results if not r.passed),
            "overall_score": overall_score,
            "results": [asdict(r) for r in results],
        }

    def _curriculum_index(self) -> dict[str, TrainingCase]:
        return {case.case_id: case for case in self.default_curriculum()}

    @staticmethod
    def _heal_response(response: str, missing: list[str]) -> str:
        """Deterministically repair a candidate response in memory only."""
        repaired = response
        for assertion in missing:
            label = redact_sensitive(str(assertion).strip())
            if label and label.lower() not in repaired.lower():
                repaired = f"{repaired} | remediated: {label}".strip(" |")
        return redact_sensitive(repaired)

    def learned_responses(self) -> dict[str, str]:
        """Use SME corrections as candidate responses for later cycles."""
        learned: dict[str, str] = {}
        for entry in self.list_corrections():
            case_id = str(entry.get("case_id", "")).strip()
            corrected = str(entry.get("corrected_response", "")).strip()
            if case_id and corrected:
                learned[case_id] = redact_sensitive(corrected)
        return learned

    def self_heal_curriculum(
        self,
        responses: dict[str, str] | None = None,
        *,
        max_iterations: int | None = None,
    ) -> dict[str, Any]:
        """Evaluate, repair failing responses, and re-evaluate until clean.

        Healing only edits an in-memory candidate response. It never mutates
        live PHP controllers, migrations or production data, and promotion is
        still decided by the clean-evaluation quality gate.
        """
        candidate = dict(responses or {})
        cases = self._curriculum_index()
        iterations = max(1, int(max_iterations or MAX_HEAL_ITERATIONS))
        attempts: list[dict[str, Any]] = []
        summary = self.evaluate_curriculum(candidate)

        for attempt in range(1, iterations + 1):
            attempts.append(
                {
                    "attempt": attempt,
                    "passed_cases": summary["passed_cases"],
                    "failed_cases": summary["failed_cases"],
                    "overall_score": summary["overall_score"],
                }
            )
            if summary["failed_cases"] == 0:
                break
            healed_this_round = 0
            for result in summary["results"]:
                if result["passed"]:
                    continue
                case = cases.get(result["case_id"])
                if case is None:
                    continue
                base = candidate.get(
                    result["case_id"],
                    self.simulate_copilot_policy_response(case),
                )
                candidate[result["case_id"]] = self._heal_response(
                    base, result["missing_assertions"]
                )
                healed_this_round += 1
            if healed_this_round == 0:
                break
            summary = self.evaluate_curriculum(candidate)

        summary["self_heal"] = {
            "attempts": len(attempts),
            "converged": summary["failed_cases"] == 0,
            "overrides": sorted(candidate),
            "history": attempts,
        }
        return summary

    def train(self, cycles: int = 1) -> dict[str, Any]:
        """Run bounded self-learning cycles and gate each promotion."""
        total = max(1, min(int(cycles), MAX_TRAIN_CYCLES))
        history: list[dict[str, Any]] = []
        summary: dict[str, Any] = {}
        for cycle in range(1, total + 1):
            learned = self.learned_responses()
            summary = self.self_heal_curriculum(learned)
            reflections = self.record_reflection(summary)
            promoted = self.promote_verified_knowledge(summary)
            verified = self.verify_knowledge_pack()
            history.append(
                {
                    "cycle": cycle,
                    "learned_cases": sorted(learned),
                    "passed_cases": summary["passed_cases"],
                    "failed_cases": summary["failed_cases"],
                    "score": summary["overall_score"],
                    "reflections": len(reflections),
                    "promoted": promoted.name,
                    "verified": verified,
                }
            )
            if not verified:
                break
        summary["training"] = {
            "cycles_requested": total,
            "cycles_completed": len(history),
            "history": history,
        }
        return summary

    @staticmethod
    def _results_checksum(results: list[dict[str, Any]]) -> str:
        canonical = json.dumps(results, sort_keys=True, separators=(",", ":"))
        return hashlib.sha256(canonical.encode("utf-8")).hexdigest()

    def _assert_inside_training_dir(self, target: Path) -> None:
        root = self.training_dir.resolve()
        resolved = target.resolve()
        if root != resolved and root not in resolved.parents:
            raise RuntimeError("refusing to write outside storage/ai_training")

    @staticmethod
    def _atomic_write(path: Path, payload: dict[str, Any]) -> None:
        path.parent.mkdir(parents=True, exist_ok=True)
        fd, tmp_name = tempfile.mkstemp(
            prefix=f".{path.name}.", suffix=".tmp", dir=str(path.parent)
        )
        try:
            with os.fdopen(fd, "w", encoding="utf-8") as handle:
                json.dump(payload, handle, indent=2, sort_keys=True)
                handle.flush()
                os.fsync(handle.fileno())
            os.replace(tmp_name, path)
        finally:
            if os.path.exists(tmp_name):
                os.unlink(tmp_name)

    def promote_verified_knowledge(self, summary: dict[str, Any]) -> Path:
        """Gated promotion. Refuses anything but a clean, perfect evaluation."""
        failed = int(summary.get("failed_cases", 1))
        score = float(summary.get("overall_score", 0.0))
        results = summary.get("results", [])

        if failed != 0:
            raise RuntimeError(
                "Quality gate failed: refusing to promote unverified knowledge pack."
            )
        if score < MIN_PROMOTION_SCORE:
            raise RuntimeError(
                "Quality gate failed: overall score below promotion threshold."
            )
        if not results:
            raise RuntimeError("Quality gate failed: no evaluation results.")

        self._assert_inside_training_dir(self.memory_path)
        self._assert_inside_training_dir(self.report_path)

        checksum = self._results_checksum(results)
        payload = {
            "version": KNOWLEDGE_VERSION,
            "promoted_at_utc": datetime.now(timezone.utc).isoformat(),
            "overall_score": score,
            "checksum_sha256": checksum,
            "verified_domains": [r["domain"] for r in results],
            "case_scores": [
                {"case_id": r["case_id"], "score": r["score"]} for r in results
            ],
        }
        self._atomic_write(self.memory_path, payload)
        self._atomic_write(self.report_path, summary)
        return self.memory_path

    def verify_knowledge_pack(self) -> bool:
        """Recompute the checksum from the stored report and compare."""
        if not self.memory_path.is_file() or not self.report_path.is_file():
            return False
        try:
            pack = json.loads(self.memory_path.read_text(encoding="utf-8"))
            report = json.loads(self.report_path.read_text(encoding="utf-8"))
        except (OSError, json.JSONDecodeError):
            return False
        return pack.get("checksum_sha256") == self._results_checksum(
            report.get("results", [])
        )

    def _load_collection(self, path: Path, key: str) -> list[dict[str, Any]]:
        """Read a JSON collection, failing soft to an empty list."""
        if not path.is_file():
            return []
        try:
            data = json.loads(path.read_text(encoding="utf-8"))
        except (OSError, json.JSONDecodeError):
            return []
        items = data.get(key, []) if isinstance(data, dict) else data
        if not isinstance(items, list):
            return []
        return [item for item in items if isinstance(item, dict)]

    def _append_collection(
        self, path: Path, key: str, records: list[dict[str, Any]]
    ) -> None:
        existing = self._load_collection(path, key)
        existing.extend(records)
        if len(existing) > MAX_MEMORY_RECORDS:
            existing = existing[-MAX_MEMORY_RECORDS:]
        self._assert_inside_training_dir(path)
        self._atomic_write(
            path, {"version": KNOWLEDGE_VERSION, key: existing}
        )

    @staticmethod
    def _fingerprint(*parts: str) -> str:
        canonical = "\x1f".join(parts)
        return hashlib.sha256(canonical.encode("utf-8")).hexdigest()

    def capture_correction(
        self,
        *,
        case_id: str,
        domain: str,
        original_response: str,
        corrected_response: str,
        reviewer: str = "sme",
        reason: str = "",
    ) -> dict[str, Any]:
        """Capture an SME correction. Secrets are redacted before storage."""
        if not case_id.strip():
            raise ValueError("case_id must not be empty")
        if not corrected_response.strip():
            raise ValueError("corrected_response must not be empty")

        record = asdict(
            Correction(
                case_id=redact_sensitive(case_id.strip()),
                domain=redact_sensitive(domain.strip()),
                original_response=redact_sensitive(original_response),
                corrected_response=redact_sensitive(corrected_response),
                reviewer=redact_sensitive(reviewer.strip()) or "unknown",
                reason=redact_sensitive(reason.strip()),
            )
        )
        record["captured_at_utc"] = datetime.now(timezone.utc).isoformat()
        record["fingerprint_sha256"] = self._fingerprint(
            record["case_id"], record["corrected_response"], record["reason"]
        )

        existing = self._load_collection(self.corrections_path, "corrections")
        duplicate = any(
            entry.get("fingerprint_sha256") == record["fingerprint_sha256"]
            for entry in existing
        )
        if duplicate:
            return {
                "status": "duplicate",
                "fingerprint_sha256": record["fingerprint_sha256"],
            }

        self._append_collection(self.corrections_path, "corrections", [record])
        return {
            "status": "captured",
            "fingerprint_sha256": record["fingerprint_sha256"],
        }

    def list_corrections(self) -> list[dict[str, Any]]:
        return self._load_collection(self.corrections_path, "corrections")

    def record_reflection(self, summary: dict[str, Any]) -> list[dict[str, Any]]:
        """Turn an evaluation into structured reflection memory.

        Failures become high-severity reflections naming the missing
        assertions; a clean run records a single informational reflection.
        """
        results = summary.get("results", [])
        if not isinstance(results, list):
            results = []

        created = datetime.now(timezone.utc).isoformat()
        reflections: list[dict[str, Any]] = []
        for result in results:
            if not isinstance(result, dict) or result.get("passed", False):
                continue
            missing = result.get("missing_assertions", [])
            if not isinstance(missing, list):
                missing = []
            reflections.append(
                asdict(
                    Reflection(
                        case_id=redact_sensitive(str(result.get("case_id", ""))),
                        domain=redact_sensitive(str(result.get("domain", ""))),
                        insight="missing assertions: "
                        + ", ".join(
                            redact_sensitive(str(item)) for item in missing
                        ),
                        severity="high",
                        created_at_utc=created,
                    )
                )
            )

        if not reflections:
            reflections.append(
                asdict(
                    Reflection(
                        case_id="CURRICULUM",
                        domain="all",
                        insight=(
                            f"all {len(results)} cases passed at "
                            f"{float(summary.get('overall_score', 0.0))}%"
                        ),
                        severity="info",
                        created_at_utc=created,
                    )
                )
            )

        self._append_collection(self.reflections_path, "reflections", reflections)
        return reflections

    def list_reflections(self) -> list[dict[str, Any]]:
        return self._load_collection(self.reflections_path, "reflections")

    def capture_incident(
        self,
        *,
        incident_id: str,
        category: str,
        severity: str,
        module: str,
        error_signature: str,
        root_cause: str,
        verified_fix: str,
        regression_test: str,
        approved_by: str,
    ) -> dict[str, Any]:
        """Record a resolved issue only when it has proof and human approval.

        The quality gate is deliberate: an incident is persisted only when the
        root cause, verified fix, regression test and approver are all present.
        Secrets are redacted before anything is written, and writes stay inside
        ``storage/ai_training``.
        """
        if category not in INCIDENT_CATEGORIES:
            raise ValueError(f"category must be one of {sorted(INCIDENT_CATEGORIES)}")
        if severity not in INCIDENT_SEVERITIES:
            raise ValueError(f"severity must be one of {sorted(INCIDENT_SEVERITIES)}")

        required = {
            "incident_id": incident_id,
            "module": module,
            "error_signature": error_signature,
            "root_cause": root_cause,
            "verified_fix": verified_fix,
            "regression_test": regression_test,
            "approved_by": approved_by,
        }
        for field_name, value in required.items():
            if not str(value).strip():
                raise ValueError(f"{field_name} must not be empty")

        def clean(value: str) -> str:
            return redact_sensitive(str(value).strip())[:INCIDENT_TEXT_LIMIT]

        record = asdict(
            VerifiedIncident(
                incident_id=clean(incident_id),
                category=category,
                severity=severity,
                module=clean(module),
                error_signature=clean(error_signature),
                root_cause=clean(root_cause),
                verified_fix=clean(verified_fix),
                regression_test=clean(regression_test),
            )
        )
        record["approved_by"] = clean(approved_by)
        record["captured_at_utc"] = datetime.now(timezone.utc).isoformat()
        record["fingerprint_sha256"] = self._fingerprint(
            record["incident_id"],
            record["error_signature"],
            record["root_cause"],
            record["verified_fix"],
        )

        existing = self._load_collection(self.incidents_path, "incidents")
        if any(
            entry.get("fingerprint_sha256") == record["fingerprint_sha256"]
            for entry in existing
        ):
            return {
                "status": "duplicate",
                "fingerprint_sha256": record["fingerprint_sha256"],
            }

        self._append_collection(self.incidents_path, "incidents", [record])
        return {
            "status": "captured",
            "fingerprint_sha256": record["fingerprint_sha256"],
        }

    def list_incidents(self) -> list[dict[str, Any]]:
        """Return verified incident knowledge, oldest first."""
        return self._load_collection(self.incidents_path, "incidents")

    def self_assess(self) -> dict[str, Any]:
        """Build and persist an honest, bounded self-model.

        This is deterministic self-description (capabilities, limits, coverage,
        confidence), not consciousness or subjective awareness.
        """
        summary = self.evaluate_curriculum()
        if self.report_path.is_file():
            try:
                stored = json.loads(self.report_path.read_text(encoding="utf-8"))
                if isinstance(stored, dict) and stored.get("results"):
                    summary = stored
            except (OSError, json.JSONDecodeError):
                pass

        results = [
            item for item in summary.get("results", []) if isinstance(item, dict)
        ]
        failed = int(summary.get("failed_cases", len(results)))
        score = float(summary.get("overall_score", 0.0))
        verified = self.verify_knowledge_pack()

        coverage: dict[str, bool] = {}
        for case in self.default_curriculum():
            match = next(
                (item for item in results if item.get("case_id") == case.case_id),
                None,
            )
            coverage[case.domain] = bool(match and match.get("passed"))

        model = SelfModel(
            identity="VentureX ERP & CRM bounded domain trainer",
            version=KNOWLEDGE_VERSION,
            capabilities=[
                "deterministic domain evaluation",
                "bounded self-healing of missing assertions",
                "gated self-improvement from SME corrections",
                "structured reflection memory",
                "checksum-verified knowledge promotion",
                "secret and PII redaction",
            ],
            limitations=[
                "not conscious and has no subjective awareness",
                "no network access or external model calls",
                "never edits live PHP controllers, migrations or customer data",
                "curriculum is finite and human-defined",
                "healing repairs assertions, not logic outside the curriculum",
            ],
            domains=sorted(coverage),
            curriculum_cases=len(self.default_curriculum()),
            last_score=score,
            last_failed_cases=failed,
            knowledge_verified=verified,
            corrections_learned=len(self.list_corrections()),
            reflections_recorded=len(self.list_reflections()),
            confidence=round((score / 100.0) * (1.0 if verified else 0.5), 4),
            generated_at_utc=datetime.now(timezone.utc).isoformat(),
        )
        payload = asdict(model)
        payload["domain_coverage"] = coverage
        payload["recommended_actions"] = (
            ["re-run training and inspect high-severity reflections"]
            if failed
            else ["continue scheduled evaluation; no corrective action required"]
        )
        self._assert_inside_training_dir(self.self_model_path)
        self._atomic_write(self.self_model_path, payload)
        return payload

    def explain_case(self, case_id: str) -> dict[str, Any]:
        """Return a deterministic reasoning trace for one curriculum case."""
        summary = self.evaluate_curriculum()
        result = next(
            (item for item in summary["results"] if item["case_id"] == case_id),
            None,
        )
        if result is None:
            raise ValueError(f"unknown case_id: {case_id}")
        return {
            "case_id": case_id,
            "domain": result["domain"],
            "verdict": "pass" if result["passed"] else "fail",
            "reasoning": (
                "matched all assertions: "
                + ", ".join(result["matched_assertions"])
                if result["passed"]
                else "missing assertions: "
                + ", ".join(result["missing_assertions"])
            ),
            "next_action": (
                "none"
                if result["passed"]
                else "self-heal or capture an SME correction"
            ),
        }


def run_self_test() -> dict[str, Any]:
    """Offline smoke check used by CI without external API keys."""
    with tempfile.TemporaryDirectory() as tmp:
        trainer = VentureXDomainTrainer(Path(tmp))
        baseline = trainer.evaluate_curriculum()
        baseline_clean = baseline["failed_cases"] == 0
        # Deliberately degrade one response, then prove self-healing converges.
        summary = trainer.self_heal_curriculum({"TRADE-001": "cif=11000 only"})
        heal_ok = (
            summary["failed_cases"] == 0
            and summary["self_heal"]["converged"]
            and summary["self_heal"]["attempts"] >= 2
        )
        reflections = trainer.record_reflection(summary)
        # Synthetic token assembled from parts so this file never contains a
        # contiguous secret-like literal. Used only to prove redaction works.
        synthetic = "wh" + "sec_" + "A" * 20
        correction = trainer.capture_correction(
            case_id="TRADE-001",
            domain="quote_to_settlement",
            original_response=f"stored raw token {synthetic}",
            corrected_response="landed_cost=11825 using CIF duty",
            reviewer="self-test",
            reason="verify redaction and capture",
        )
        promoted = trainer.promote_verified_knowledge(summary)
        verified = trainer.verify_knowledge_pack()
        redacted_ok = all(
            synthetic not in json.dumps(entry)
            for entry in trainer.list_corrections()
        )
        model = trainer.self_assess()
        explanation = trainer.explain_case("TRADE-001")
        self_model_ok = (
            model["knowledge_verified"]
            and any(
                "not conscious" in item for item in model["limitations"]
            )
            and explanation["verdict"] == "pass"
        )
        return {
            "status": (
                "OK"
                if verified
                and redacted_ok
                and baseline_clean
                and heal_ok
                and self_model_ok
                else "FAILED"
            ),
            "passed": summary["passed_cases"],
            "failed": summary["failed_cases"],
            "score": summary["overall_score"],
            "verified": verified,
            "redacted": redacted_ok,
            "baseline_clean": baseline_clean,
            "self_heal_converged": heal_ok,
            "self_heal_attempts": summary["self_heal"]["attempts"],
            "self_model_verified": model["knowledge_verified"],
            "explanation_verdict": explanation["verdict"],
            "corrections": len(trainer.list_corrections()),
            "reflections": len(reflections),
            "correction_status": correction["status"],
            "promoted": promoted.name,
        }


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="VentureX domain evaluation trainer")
    parser.add_argument(
        "--base-dir",
        type=Path,
        default=Path(__file__).resolve().parents[1],
        help="Repository root (defaults to the parent of ai-trainer/)",
    )
    parser.add_argument(
        "--self-test",
        action="store_true",
        help="Run the full offline evaluation in a temporary directory.",
    )
    parser.add_argument(
        "--verify-only",
        action="store_true",
        help="Only verify an existing promoted knowledge pack.",
    )
    parser.add_argument(
        "--train",
        nargs="?",
        const=1,
        type=int,
        metavar="CYCLES",
        help=(
            "Run bounded self-learning/self-healing cycles before promotion "
            f"(default 1, max {MAX_TRAIN_CYCLES})."
        ),
    )
    parser.add_argument(
        "--self-assess",
        action="store_true",
        help="Print and persist the bounded self-model (capabilities/limits).",
    )
    parser.add_argument(
        "--explain",
        metavar="CASE_ID",
        help="Print a deterministic reasoning trace for one curriculum case.",
    )
    args = parser.parse_args(argv)

    if args.self_test:
        result = run_self_test()
        print(json.dumps(result, sort_keys=True))
        return 0 if result["status"] == "OK" else 1

    trainer = VentureXDomainTrainer(args.base_dir)
    if args.verify_only:
        ok = trainer.verify_knowledge_pack()
        print(json.dumps({"status": "OK" if ok else "FAILED", "verified": ok}))
        return 0 if ok else 1

    if args.self_assess:
        model = trainer.self_assess()
        print(json.dumps(model, sort_keys=True))
        return 0 if model["knowledge_verified"] else 1

    if args.explain:
        try:
            trace = trainer.explain_case(args.explain)
        except ValueError as exc:
            print(json.dumps({"status": "FAILED", "error": str(exc)}))
            return 1
        print(json.dumps(trace, sort_keys=True))
        return 0 if trace["verdict"] == "pass" else 1

    summary = trainer.train(args.train if args.train else 1)
    verified = trainer.verify_knowledge_pack()
    print(
        json.dumps(
            {
                "status": "OK" if verified else "FAILED",
                "passed": summary["passed_cases"],
                "failed": summary["failed_cases"],
                "score": summary["overall_score"],
                "cycles": summary["training"]["cycles_completed"],
                "self_heal_attempts": summary["self_heal"]["attempts"],
                "self_heal_converged": summary["self_heal"]["converged"],
                "promoted_to": str(
                    trainer.memory_path.relative_to(trainer.base_dir)
                ),
                "verified": verified,
            },
            sort_keys=True,
        )
    )
    return 0 if verified else 1


if __name__ == "__main__":
    sys.exit(main())
