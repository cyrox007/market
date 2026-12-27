"""Mechanism tests only; deliberately no real corpus or model-quality assertion."""
import copy
import math
import tempfile
import unittest
from pathlib import Path

import train


class ExperimentTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.rows = train.read_fixture()
        cls.artifact, cls.report, cls.parity = train.train_records(cls.rows)

    def test_partition_class_coverage_and_no_normalized_duplicates(self):
        self.assertEqual(self.report["counts"], dict.fromkeys(train.PARTITIONS,40))
        groups = [r["group"] for r in self.rows]
        texts = [" ".join(train.tokens(r["text"])) for r in self.rows]
        self.assertEqual(len(set(groups)),160)
        self.assertEqual(len(set(texts)),160)
        self.assertEqual(len(self.parity["rows"]),40)
        self.assertTrue(all(r["group"].startswith("synthetic-text-v1-holdout-") for r in self.parity["rows"]))

    def test_evaluation_text_and_labels_cannot_change_training_or_calibration(self):
        changed=copy.deepcopy(self.rows)
        for row in changed:
            if row["partition"] in ("validation","holdout"):
                row["text"]="Синтетическое контрольное изменение"
                row["purpose"]="other"
                row["safety"]="ordinary"
        artifact,report,_=train.train_records(changed)
        self.assertEqual(train.canonical(artifact),train.canonical(self.artifact))
        self.assertNotEqual(report["models"],self.report["models"])

    def test_calibration_partition_never_changes_weights_or_idf(self):
        changed=copy.deepcopy(self.rows)
        for row in changed:
            if row["partition"]=="calibration":
                row["text"]="Синтетическая калибровка"
                row["purpose"]="other"
                row["safety"]="ordinary"
        artifact,_,_=train.train_records(changed)
        self.assertEqual(artifact["idf"],self.artifact["idf"])
        for axis,models in artifact["models"].items():
            for candidate,model in models.items():
                current=self.artifact["models"][axis][candidate]
                self.assertEqual(model["weights"],current["weights"])
                self.assertEqual(model["bias"],current["bias"])

    def test_redaction_bounds_and_no_vocabulary(self):
        self.assertEqual(train.tokens("ЁЛКА, СТОЛ +7 (000) 000-00-00 fixture@example.test https://example.test/a"),["елка","стол"])
        self.assertEqual(len(train.tokens("стол "*100)),64)
        self.assertEqual(train.tokens("а"*25),[])
        with self.assertRaises(ValueError):
            train.tokens("а"*1025)
        for kind in ("word","char"):
            counts=train.counts("стол "*100,kind)
            self.assertLessEqual(len(counts),train.WIDTH)
        raw=train.canonical(self.artifact)
        self.assertLessEqual(len(raw),train.MAX_ARTIFACT)
        for forbidden in ("fixture@example.test","https://example.test","словарь","Синтетическое контрольное изменение"):
            self.assertNotIn(forbidden.encode(),raw)
        self.assertNotIn(b'"text":',raw)
        self.assertNotIn(b'"vocabulary":',raw)

    def test_artifact_file_bounds(self):
        with tempfile.TemporaryDirectory() as folder:
            path=Path(folder)/"large.json"
            with path.open("wb") as file:
                file.truncate(train.MAX_ARTIFACT+1)
            with self.assertRaises(ValueError):
                train.read_bounded(path)
            small=Path(folder)/"small.json"
            small.write_text("{}")
            link=Path(folder)/"link.json"
            link.symlink_to(small)
            with self.assertRaises(ValueError):
                train.read_bounded(link)

    def test_finite_aggregate_metrics_separate_sources_and_no_quality_claim(self):
        self.assertEqual(self.report["quality_real_world"],"not_evaluated")
        self.assertEqual(sum(len(x) for x in self.report["models"].values()),10)
        for axis,models in self.report["models"].items():
            for model in models.values():
                self.assertLessEqual(model["calibration_loss_after"],model["calibration_loss_before"])
                for partition in ("validation","holdout"):
                    for source,n in (("all",40),("guest",20),("buyer",20)):
                        metrics=model[partition][source]
                        self.assertEqual(metrics["n"],n)
                        self.assertEqual(sum(sum(row) for row in metrics["confusion"]),n)
                        self.assertEqual(set(metrics["classes"]),set(train.AXES[axis]))
                        self.assertTrue(all(math.isfinite(metrics[k]) for k in ("accuracy","macro_precision","macro_recall","macro_f1","log_loss","brier")))

    def test_no_production_call_site(self):
        backend=Path(__file__).resolve().parents[2]/"services/backend/app"
        occurrences=[p for p in backend.rglob("*.php") if "ExperimentalTextClassifier" in p.read_text(errors="replace")]
        self.assertEqual([p.name for p in occurrences],["ExperimentalTextClassifier.php"])


if __name__=="__main__":
    unittest.main()
