#!/usr/bin/env python3
"""Deterministic, offline unit tests for the VentureX domain trainer.

Run with either of:
    python ai-trainer/test_venturex_trainer.py
    python -m unittest discover -s ai-trainer -p "test_*.py"

No network access, API keys, secrets or real AppSumo codes are required.
"""

from __future__ import annotations

import json
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

import venturex_trainer as vt

TRAINER = Path(__file__).resolve().with_name("venturex_trainer.py")


def _synthetic_secret() -> str:
    """Assemble a secret-like token without embedding a contiguous literal."""
    return "wh" + "sec_" + "B" * 24


def _synthetic_voucher() -> str:
    return "VX-" + "ABCD" + "-" + "1234"


class RedactionTests(unittest.TestCase):
    def test_redacts_webhook_and_api_keys(self) -> None:
        secret = _synthetic_secret()
        key = "sk_" + "test_" + "C" * 24
        cleaned = vt.redact_sensitive(f"a={secret} b={key}")
        self.assertNotIn(secret, cleaned)
        self.assertNotIn(key, cleaned)
        self.assertIn(vt.REDACTED, cleaned)

    def test_redacts_appsumo_voucher_shape(self) -> None:
        voucher = _synthetic_voucher()
        cleaned = vt.redact_sensitive(f"code {voucher} applied")
        self.assertNotIn(voucher, cleaned)
        self.assertIn(vt.REDACTED, cleaned)

    def test_leaves_normal_text_untouched(self) -> None:
        text = "landed_cost=11825 cif=11000"
        self.assertEqual(vt.redact_sensitive(text), text)


class CurriculumTests(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.trainer = vt.VentureXDomainTrainer(Path(self.tmp.name))

    def test_curriculum_ids_are_unique_and_weighted(self) -> None:
        cases = self.trainer.default_curriculum()
        ids = [case.case_id for case in cases]
        self.assertEqual(len(ids), len(set(ids)))
        self.assertGreaterEqual(len(cases), 6)
        self.assertTrue(all(case.weight > 0 for case in cases))
        self.assertTrue(all(case.expected_assertions for case in cases))

    def test_evaluation_is_clean_and_perfect(self) -> None:
        summary = self.trainer.evaluate_curriculum()
        self.assertEqual(summary["failed_cases"], 0)
        self.assertEqual(summary["passed_cases"], summary["total_cases"])
        self.assertGreaterEqual(summary["overall_score"], vt.MIN_PROMOTION_SCORE)
        self.assertTrue(all(result["passed"] for result in summary["results"]))
        self.assertTrue(all(not r["missing_assertions"] for r in summary["results"]))

    def test_training_case_validation(self) -> None:
        with self.assertRaises(ValueError):
            vt.TrainingCase("", "d", "p", ["a"])
        with self.assertRaises(ValueError):
            vt.TrainingCase("c", "d", "p", [])
        with self.assertRaises(ValueError):
            vt.TrainingCase("c", "d", "p", ["a"], weight=0)


class PromotionTests(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name)
        self.trainer = vt.VentureXDomainTrainer(self.root)

    def test_promotion_writes_and_verifies(self) -> None:
        summary = self.trainer.evaluate_curriculum()
        promoted = self.trainer.promote_verified_knowledge(summary)
        self.assertTrue(promoted.is_file())
        self.assertTrue(self.trainer.report_path.is_file())
        self.assertTrue(self.trainer.verify_knowledge_pack())

    def test_promotion_refuses_failed_cases(self) -> None:
        summary = self.trainer.evaluate_curriculum()
        summary["failed_cases"] = 1
        with self.assertRaises(RuntimeError):
            self.trainer.promote_verified_knowledge(summary)
        self.assertFalse(self.trainer.memory_path.exists())

    def test_promotion_refuses_low_score(self) -> None:
        summary = self.trainer.evaluate_curriculum()
        summary["overall_score"] = 50.0
        with self.assertRaises(RuntimeError):
            self.trainer.promote_verified_knowledge(summary)

    def test_promotion_refuses_empty_results(self) -> None:
        with self.assertRaises(RuntimeError):
            self.trainer.promote_verified_knowledge(
                {"failed_cases": 0, "overall_score": 100.0, "results": []}
            )

    def test_tampered_report_fails_verification(self) -> None:
        summary = self.trainer.evaluate_curriculum()
        self.trainer.promote_verified_knowledge(summary)
        report = json.loads(self.trainer.report_path.read_text(encoding="utf-8"))
        report["results"][0]["score"] = 1.0
        self.trainer.report_path.write_text(json.dumps(report), encoding="utf-8")
        self.assertFalse(self.trainer.verify_knowledge_pack())

    def test_atomic_write_leaves_no_temp_files(self) -> None:
        summary = self.trainer.evaluate_curriculum()
        self.trainer.promote_verified_knowledge(summary)
        stray = list(self.trainer.training_dir.glob("*.tmp"))
        self.assertEqual(stray, [])

    def test_write_containment_rejects_outside_paths(self) -> None:
        with self.assertRaises(RuntimeError):
            self.trainer._assert_inside_training_dir(self.root / "evil.json")


class MemoryTests(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.trainer = vt.VentureXDomainTrainer(Path(self.tmp.name))

    def test_correction_capture_redacts_and_dedupes(self) -> None:
        secret = _synthetic_secret()
        first = self.trainer.capture_correction(
            case_id="TRADE-001",
            domain="quote_to_settlement",
            original_response=f"raw {secret}",
            corrected_response="landed_cost=11825 using CIF duty",
            reviewer="sme",
            reason="align landed cost",
        )
        self.assertEqual(first["status"], "captured")

        stored = self.trainer.list_corrections()
        self.assertEqual(len(stored), 1)
        self.assertNotIn(secret, json.dumps(stored))

        duplicate = self.trainer.capture_correction(
            case_id="TRADE-001",
            domain="quote_to_settlement",
            original_response=f"raw {secret}",
            corrected_response="landed_cost=11825 using CIF duty",
            reviewer="sme",
            reason="align landed cost",
        )
        self.assertEqual(duplicate["status"], "duplicate")
        self.assertEqual(len(self.trainer.list_corrections()), 1)

    def test_correction_validation(self) -> None:
        with self.assertRaises(ValueError):
            self.trainer.capture_correction(
                case_id=" ",
                domain="d",
                original_response="o",
                corrected_response="c",
            )
        with self.assertRaises(ValueError):
            self.trainer.capture_correction(
                case_id="C",
                domain="d",
                original_response="o",
                corrected_response="   ",
            )

    def test_clean_run_records_info_reflection(self) -> None:
        summary = self.trainer.evaluate_curriculum()
        reflections = self.trainer.record_reflection(summary)
        self.assertEqual(len(reflections), 1)
        self.assertEqual(reflections[0]["severity"], "info")
        self.assertEqual(len(self.trainer.list_reflections()), 1)

    def test_failed_run_records_high_severity_reflection(self) -> None:
        summary = self.trainer.evaluate_curriculum()
        summary["results"][0]["passed"] = False
        summary["results"][0]["missing_assertions"] = ["duty=825"]
        summary["failed_cases"] = 1
        reflections = self.trainer.record_reflection(summary)
        self.assertEqual(reflections[0]["severity"], "high")
        self.assertIn("duty=825", reflections[0]["insight"])

    def test_memory_cap_is_enforced(self) -> None:
        original = vt.MAX_MEMORY_RECORDS
        vt.MAX_MEMORY_RECORDS = 3
        try:
            for index in range(6):
                self.trainer.capture_correction(
                    case_id=f"C{index}",
                    domain="d",
                    original_response="o",
                    corrected_response=f"c{index}",
                )
        finally:
            vt.MAX_MEMORY_RECORDS = original
        stored = self.trainer.list_corrections()
        self.assertEqual(len(stored), 3)
        self.assertEqual([entry["case_id"] for entry in stored], ["C3", "C4", "C5"])


class VerifiedIncidentTests(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.trainer = vt.VentureXDomainTrainer(Path(self.tmp.name))

    def _capture(self, **overrides):
        args = {
            "incident_id": "INC-001",
            "category": "security",
            "severity": "high",
            "module": "error-report",
            "error_signature": "nested request secrets persisted",
            "root_cause": "only top-level keys were redacted",
            "verified_fix": "recursive sanitizeRequestData wrapper",
            "regression_test": "tests/Feature/ErrorReportSecurityTest.php",
            "approved_by": "owner",
        }
        args.update(overrides)
        return self.trainer.capture_incident(**args)

    def test_verified_incident_is_persisted_with_evidence(self) -> None:
        result = self._capture()
        self.assertEqual(result["status"], "captured")

        incidents = self.trainer.list_incidents()
        self.assertEqual(len(incidents), 1)
        entry = incidents[0]
        self.assertEqual(entry["incident_id"], "INC-001")
        self.assertEqual(entry["category"], "security")
        self.assertEqual(entry["severity"], "high")
        self.assertEqual(
            entry["regression_test"], "tests/Feature/ErrorReportSecurityTest.php"
        )
        self.assertEqual(entry["approved_by"], "owner")
        self.assertTrue(entry["fingerprint_sha256"])

    def test_verified_incident_redacts_secrets_and_dedupes(self) -> None:
        secret = _synthetic_secret()
        first = self._capture(
            error_signature=f"leaked {secret} in telemetry",
            verified_fix=f"redact {secret} before storage",
        )
        self.assertEqual(first["status"], "captured")

        stored = json.dumps(self.trainer.list_incidents())
        self.assertNotIn(secret, stored)
        self.assertIn(vt.REDACTED, stored)

        duplicate = self._capture(
            error_signature=f"leaked {secret} in telemetry",
            verified_fix=f"redact {secret} before storage",
        )
        self.assertEqual(duplicate["status"], "duplicate")
        self.assertEqual(len(self.trainer.list_incidents()), 1)

    def test_verified_incident_requires_proof_and_approval(self) -> None:
        for field in ("root_cause", "verified_fix", "regression_test", "approved_by"):
            with self.subTest(field=field):
                with self.assertRaises(ValueError):
                    self._capture(**{field: "   "})
        with self.assertRaises(ValueError):
            self._capture(category="unknown")
        with self.assertRaises(ValueError):
            self._capture(severity="urgent")

    def test_incident_memory_cap_is_enforced(self) -> None:
        original = vt.MAX_MEMORY_RECORDS
        vt.MAX_MEMORY_RECORDS = 3
        try:
            for index in range(6):
                self._capture(incident_id=f"INC-{index}", root_cause=f"cause {index}")
        finally:
            vt.MAX_MEMORY_RECORDS = original
        stored = self.trainer.list_incidents()
        self.assertEqual(len(stored), 3)
        self.assertEqual(
            [entry["incident_id"] for entry in stored],
            ["INC-3", "INC-4", "INC-5"],
        )


class SelfHealingTests(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.trainer = vt.VentureXDomainTrainer(Path(self.tmp.name))

    def test_self_heal_repairs_degraded_response(self) -> None:
        summary = self.trainer.self_heal_curriculum(
            {"TRADE-001": "cif=11000 only"}
        )
        self.assertEqual(summary["failed_cases"], 0)
        self.assertTrue(summary["self_heal"]["converged"])
        self.assertGreaterEqual(summary["self_heal"]["attempts"], 2)
        self.assertIn("TRADE-001", summary["self_heal"]["overrides"])

    def test_healed_response_keeps_original_text(self) -> None:
        healed = self.trainer._heal_response(
            "cif=11000 custom note", ["duty=825", "landed_cost=11825"]
        )
        self.assertIn("cif=11000 custom note", healed)
        self.assertIn("duty=825", healed)
        self.assertIn("landed_cost=11825", healed)

    def test_learned_responses_uses_corrections(self) -> None:
        self.trainer.capture_correction(
            case_id="TRADE-001",
            domain="quote_to_settlement",
            original_response="wrong",
            corrected_response="cif=11000 duty=825 landed_cost=11825 audit_trail",
        )
        learned = self.trainer.learned_responses()
        self.assertEqual(learned["TRADE-001"], (
            "cif=11000 duty=825 landed_cost=11825 audit_trail"
        ))

    def test_train_promotes_clean_cycles(self) -> None:
        summary = self.trainer.train(cycles=2)
        self.assertEqual(summary["training"]["cycles_completed"], 2)
        self.assertEqual(summary["failed_cases"], 0)
        self.assertTrue(self.trainer.memory_path.is_file())
        self.assertTrue(self.trainer.verify_knowledge_pack())
        self.assertEqual(len(self.trainer.list_reflections()), 2)

    def test_train_caps_requested_cycles(self) -> None:
        summary = self.trainer.train(cycles=99)
        self.assertEqual(
            summary["training"]["cycles_completed"], vt.MAX_TRAIN_CYCLES
        )

    def test_self_assess_is_bounded_and_persisted(self) -> None:
        self.trainer.train(cycles=1)
        model = self.trainer.self_assess()
        self.assertTrue(model["knowledge_verified"])
        self.assertEqual(
            model["curriculum_cases"], len(self.trainer.default_curriculum())
        )
        self.assertTrue(
            any("not conscious" in item for item in model["limitations"])
        )
        self.assertTrue(self.trainer.self_model_path.is_file())
        self.assertGreater(model["confidence"], 0)
        self.assertTrue(model["recommended_actions"])

    def test_explain_case_is_deterministic(self) -> None:
        trace = self.trainer.explain_case("TRADE-001")
        self.assertEqual(trace["verdict"], "pass")
        self.assertIn("matched all assertions", trace["reasoning"])
        with self.assertRaises(ValueError):
            self.trainer.explain_case("NOPE")


class CliTests(unittest.TestCase):
    def _run(self, *args: str) -> subprocess.CompletedProcess[str]:
        return subprocess.run(
            [sys.executable, str(TRAINER), *args],
            capture_output=True,
            text=True,
            check=False,
        )

    def test_self_test_exits_zero(self) -> None:
        result = self._run("--self-test")
        self.assertEqual(result.returncode, 0, result.stderr)
        payload = json.loads(result.stdout)
        self.assertEqual(payload["status"], "OK")
        self.assertEqual(payload["failed"], 0)
        self.assertTrue(payload["verified"])
        self.assertTrue(payload["redacted"])
        self.assertEqual(payload["corrections"], 1)

    def test_verify_only_requires_promoted_pack(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            missing = self._run("--base-dir", tmp, "--verify-only")
            self.assertEqual(missing.returncode, 1)

            promoted = self._run("--base-dir", tmp)
            self.assertEqual(promoted.returncode, 0, promoted.stderr)

            verified = self._run("--base-dir", tmp, "--verify-only")
            self.assertEqual(verified.returncode, 0, verified.stderr)
            self.assertTrue(json.loads(verified.stdout)["verified"])


if __name__ == "__main__":
    unittest.main(verbosity=2)
