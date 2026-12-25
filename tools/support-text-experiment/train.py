#!/usr/bin/env python3
"""F04 synthetic-only offline experiment. Standard library, fixed corpus, no DB/network."""
from __future__ import annotations

import argparse
import hashlib
import json
import math
import re
import time
from pathlib import Path

HERE = Path(__file__).resolve().parent
WIDTH = 128
MAX_BYTES = 2048
MAX_RECORDS = 256
MAX_TOKENS = 64
MAX_ARTIFACT = 256 * 1024
FIXTURE_SHA = "5e54945e41a1d3e03a2281afe10416351fa08a02fd7c9a30164c8b2ad28064d0"
PARTITIONS = ("train", "calibration", "validation", "holdout")
AXES = {
    "purpose": ("product", "order", "delivery", "return", "other"),
    "safety": ("ordinary", "spam", "flood", "suspected_fraud"),
}
SOURCES = ("guest", "buyer")
LOWER = str.maketrans("ABCDEFGHIJKLMNOPQRSTUVWXYZАБВГДЕЁЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯё",
                      "abcdefghijklmnopqrstuvwxyzабвгдеежзийклмнопрстуфхцчшщъыьэюяе")
CANDIDATES = ("nb_word", "pa_word", "pa_char", "logistic_word", "logistic_char")


def tokens(text: str) -> list[str]:
    if not isinstance(text, str) or len(text.encode("utf-8")) > MAX_BYTES:
        raise ValueError("Text exceeds the synthetic experiment boundary")
    clean = text.translate(LOWER)
    clean = re.sub(r"(?:https?://|www\.)[^ \t\r\n]+", " ", clean)
    clean = re.sub(r"[^ \t\r\n@]+@[^ \t\r\n@]+", " ", clean)
    # Only ASCII and Russian letters; digits, URLs and emails never become tokens.
    return [word for word in re.findall(r"[a-zа-я]+", clean) if 2 <= len(word) <= 24][:MAX_TOKENS]


def bucket(kind: str, feature: str) -> int:
    return int(hashlib.sha256((kind + ":" + feature).encode()).hexdigest()[:8], 16) % WIDTH


def counts(text: str, kind: str) -> dict[int, int]:
    result: dict[int, int] = {}
    for word in tokens(text):
        features = [word] if kind == "word" else ["^" + word + "$"]
        if kind == "char":
            padded = features[0]
            features = [padded[i:i+3] for i in range(len(padded)-2)]
        for feature in features:
            key = bucket(kind, feature)
            result[key] = result.get(key, 0) + 1
    return dict(sorted(result.items()))


def idf(documents: list[dict[int, int]]) -> list[float]:
    df = [0] * WIDTH
    for doc in documents:
        for index in doc:
            df[index] += 1
    return [round(math.log((len(documents)+1)/(n+1))+1, 10) for n in df]


def vector(doc: dict[int, int], weights: list[float] | None) -> dict[int, float]:
    if weights is None:
        return {key: 1.0 for key in doc}
    values = {key: (1 + math.log(count))*weights[key] for key, count in doc.items()}
    norm = math.sqrt(sum(x*x for x in values.values()))
    return {key: value/norm for key, value in values.items()} if norm else {}


def logits(model: dict, x: dict[int, float]) -> list[float]:
    return [b + sum(row[k]*v for k, v in x.items()) for row, b in zip(model["weights"], model["bias"])]


def softmax(values: list[float], t: float = 1.0) -> list[float]:
    peak = max(values)
    exp = [math.exp((value-peak)/t) for value in values]
    total = sum(exp)
    return [value/total for value in exp]


def nb_fit(x: list[dict[int, float]], y: list[int], classes: int) -> tuple[list, list]:
    totals = [0] * classes
    df = [[0] * WIDTH for _ in range(classes)]
    for row, label in zip(x, y):
        totals[label] += 1
        for key in row:
            df[label][key] += 1
    weights, bias = [], []
    for label in range(classes):
        p = [(n+1)/(totals[label]+2) for n in df[label]]
        weights.append([math.log(v/(1-v)) for v in p])
        bias.append(math.log((totals[label]+1)/(len(y)+classes)) + sum(math.log(1-v) for v in p))
    return weights, bias


def pa_fit(x: list[dict[int, float]], y: list[int], classes: int) -> tuple[list, list]:
    weights = [[0.0]*WIDTH for _ in range(classes)]
    bias = [0.0]*classes
    # Fixed deterministic multiclass passive-aggressive training; no test-dependent hyperparameters.
    for _ in range(16):
        for row, label in zip(x, y):
            score = logits({"weights": weights, "bias": bias}, row)
            other = max((i for i in range(classes) if i != label), key=lambda i: score[i])
            loss = max(0.0, 1-score[label]+score[other])
            tau = min(0.5, loss/(2*(1+sum(v*v for v in row.values()))))
            for key, value in row.items():
                weights[label][key] += tau*value
                weights[other][key] -= tau*value
            bias[label] += tau
            bias[other] -= tau
    return weights, bias


def logistic_fit(x: list[dict[int, float]], y: list[int], classes: int) -> tuple[list, list]:
    weights = [[0.0]*WIDTH for _ in range(classes)]
    bias = [0.0]*classes
    for _ in range(100):
        grad = [[0.0]*WIDTH for _ in range(classes)]
        gb = [0.0]*classes
        for row, label in zip(x, y):
            probabilities = softmax(logits({"weights": weights, "bias": bias}, row))
            for i, p in enumerate(probabilities):
                error = p - (i == label)
                gb[i] += error
                for key, value in row.items():
                    grad[i][key] += error*value
        for i in range(classes):
            bias[i] -= 0.3*gb[i]/len(y)
            for k in range(WIDTH):
                weights[i][k] -= 0.3*(grad[i][k]/len(y) + 0.01*weights[i][k])
    return weights, bias


def loss(probabilities: list[list[float]], labels: list[int]) -> float:
    return -sum(math.log(max(p[y], 1e-15)) for p, y in zip(probabilities, labels))/len(labels)


def calibration(scores: list[list[float]], labels: list[int]) -> float:
    # Fit temperature only on the disjoint calibration partition.
    grid = (0.5, 0.75, 1.0, 1.25, 1.5, 2.0, 3.0, 4.0, 6.0, 8.0)
    return min(grid, key=lambda t: loss([softmax(row, t) for row in scores], labels))


def metrics(probabilities: list[list[float]], y: list[int], labels: tuple[str, ...], safety: bool) -> dict:
    conf = [[0]*len(labels) for _ in labels]
    for p, actual in zip(probabilities, y):
        pred = max(range(len(labels)), key=lambda n: p[n])
        conf[actual][pred] += 1
    classes = {}
    for i, name in enumerate(labels):
        true = conf[i][i]
        support = sum(conf[i])
        predicted = sum(row[i] for row in conf)
        precision = true/predicted if predicted else 0
        recall = true/support if support else 0
        f1 = 2*precision*recall/(precision+recall) if precision+recall else 0
        classes[name] = {"support": support, "precision": round(precision, 6), "recall": round(recall, 6), "f1": round(f1, 6)}
    result = {
        "n": len(y), "accuracy": round(sum(conf[i][i] for i in range(len(labels)))/len(y), 6),
        "macro_precision": round(sum(x["precision"] for x in classes.values())/len(labels), 6),
        "macro_recall": round(sum(x["recall"] for x in classes.values())/len(labels), 6),
        "macro_f1": round(sum(x["f1"] for x in classes.values())/len(labels), 6),
        "log_loss": round(loss(probabilities, y), 6),
        "brier": round(sum(sum((p[i]-(i==actual))**2 for i in range(len(labels))) for p, actual in zip(probabilities, y))/len(y), 6),
        "classes": classes, "confusion": conf,
    }
    if safety:
        # A hypothetical wrong predicted category, NOT isolation or production decision.
        result["ordinary_predicted_risk"] = sum(conf[0][1:])
    return result


def read_bounded(path: Path) -> bytes:
    if path.is_symlink() or not path.is_file() or path.stat().st_size > MAX_ARTIFACT:
        raise ValueError("Synthetic file outside artifact boundary")
    with path.open("rb") as source:
        raw = source.read(MAX_ARTIFACT+1)
    if len(raw)>MAX_ARTIFACT:
        raise ValueError("Synthetic file exceeds artifact boundary")
    return raw


def read_fixture() -> list[dict]:
    raw = read_bounded(HERE / "fixture-v1.json")
    if hashlib.sha256(raw).hexdigest() != FIXTURE_SHA:
        raise ValueError("Synthetic fixture identity differs")
    fixture = json.loads(raw)
    records = fixture["records"]
    if fixture.get("synthetic") is not True or fixture.get("version") != 1 or not 1 <= len(records) <= MAX_RECORDS:
        raise ValueError("Fixture schema differs")
    groups, seen = set(), set()
    for row in records:
        if set(row) != {"group","partition","date","source","purpose","safety","text"} or row["partition"] not in PARTITIONS or row["source"] not in SOURCES:
            raise ValueError("Unknown synthetic row")
        index = PARTITIONS.index(row["partition"])
        if row["date"] != f"2026-01-{index+1:02d}" or not row["group"].startswith("synthetic-text-v1-") or row["group"] in groups:
            raise ValueError("Group/time split is invalid")
        groups.add(row["group"])
        for axis, labels in AXES.items():
            if row[axis] not in labels:
                raise ValueError("Unknown taxonomy")
        normalized = " ".join(tokens(row["text"]))
        if not normalized or normalized in seen:
            raise ValueError("Duplicate normalized text")
        seen.add(normalized)
    for split in PARTITIONS:
        for source in SOURCES:
            subset = [r for r in records if r["partition"] == split and r["source"] == source]
            for axis, labels in AXES.items():
                if set(r[axis] for r in subset) != set(labels):
                    raise ValueError("Synthetic class coverage missing")
    return records


def train_records(records: list[dict]) -> tuple[dict, dict, dict]:
    # Only the checked-in fixed fixture is supplied by the CLI. This helper
    # permits synthetic perturbation tests to demonstrate non-leakage.
    split = {name: [r for r in records if r["partition"] == name] for name in PARTITIONS}
    train_docs = {kind: [counts(r["text"], kind) for r in split["train"]] for kind in ("word", "char")}
    idfs = {kind: idf(docs) for kind, docs in train_docs.items()}
    artifact = {"version":1,"origin":"synthetic-only","fixture_sha256":FIXTURE_SHA,"normalization":"ru-text-v1","width":WIDTH,"idf":idfs,"models":{}}
    report = {"version":1, "origin":"synthetic-only", "quality_real_world":"not_evaluated", "fixture_sha256":FIXTURE_SHA,
              "counts":{key:len(rows) for key,rows in split.items()}, "models":{}}
    for axis, labels in AXES.items():
        artifact["models"][axis] = {}
        report["models"][axis] = {}
        for candidate in CANDIDATES:
            method, kind = candidate.split("_")
            feature_weights = None if method == "nb" else idfs[kind]
            x = [vector(row,feature_weights) for row in train_docs[kind]]
            y = [labels.index(row[axis]) for row in split["train"]]
            weights, bias = {"nb":nb_fit,"pa":pa_fit,"logistic":logistic_fit}[method](x,y,len(labels))
            # Export only bounded numeric parameters; never a text vocabulary.
            model = {"feature":kind+"_binary" if method=="nb" else kind+"_tfidf","labels":list(labels),
                     "weights":[[round(v,10) for v in row] for row in weights],"bias":[round(v,10) for v in bias]}
            cal = split["calibration"]
            cal_scores = [logits(model, vector(counts(r["text"],kind),feature_weights)) for r in cal]
            cal_labels = [labels.index(r[axis]) for r in cal]
            model["temperature"] = calibration(cal_scores,cal_labels)
            artifact["models"][axis][candidate] = model
            summary = {"temperature":model["temperature"], "calibration_loss_before":round(loss([softmax(s) for s in cal_scores],cal_labels),6),
                       "calibration_loss_after":round(loss([softmax(s,model["temperature"]) for s in cal_scores],cal_labels),6)}
            for part in ("validation","holdout"):
                summary[part] = {}
                for source in ("all",*SOURCES):
                    rows = [r for r in split[part] if source=="all" or r["source"]==source]
                    probs = [softmax(logits(model,vector(counts(r["text"],kind),feature_weights)),model["temperature"]) for r in rows]
                    summary[part][source] = metrics(probs,[labels.index(r[axis]) for r in rows],labels,axis=="safety")
            report["models"][axis][candidate] = summary
    # Check every held-out group by ID, never write its text into the artifact.
    parity = {"version":1,"origin":"synthetic-only","rows":[]}
    for row in split["holdout"]:
        parity["rows"].append({"group":row["group"],"probabilities":predict(artifact,row["text"])})
    # Explicit normalization/limit parity on a fabricated non-customer input, not a training example.
    sample = "ЁЛКА, СТОЛ +7 (000) 000-00-00 fixture@example.test https://example.test/secret www.example.test"
    assert tokens(sample) == ["елка","стол"]
    parity["normalization_tokens"] = tokens(sample)
    return artifact, report, parity


def predict(artifact: dict, text: str) -> dict:
    result = {}
    for axis, models in artifact["models"].items():
        result[axis] = {}
        for name, model in models.items():
            kind, mode = model["feature"].split("_")
            weights = artifact["idf"][kind] if mode=="tfidf" else None
            probabilities = softmax(logits(model,vector(counts(text,kind),weights)),model["temperature"])
            result[axis][name] = [round(v,10) for v in probabilities]
    return result


def canonical(obj: dict) -> bytes:
    return (json.dumps(obj,ensure_ascii=False,sort_keys=True,separators=(",",":"),allow_nan=False)+"\n").encode()


def main() -> None:
    parser = argparse.ArgumentParser(description="Synthetic-only F04 reproducibility; no input paths or live data")
    parser.add_argument("--write", action="store_true", help="Explicitly regenerate the fixed v1 artifacts locally")
    parser.add_argument("--check", action="store_true", help="Check existing v1 artifacts; default")
    args = parser.parse_args()
    if args.write and args.check:
        parser.error("Choose one mode")
    start = time.monotonic()
    artifact, report, parity = train_records(read_fixture())
    for name,obj in (("model-v1.json",artifact),("report-v1.json",report),("parity-v1.json",parity)):
        encoded = canonical(obj)
        if len(encoded)>MAX_ARTIFACT:
            raise ValueError("Artifact exceeds bound")
        path = HERE/name
        if args.write:
            if path.exists() or path.is_symlink():
                if read_bounded(path)!=encoded:
                    raise SystemExit(f"Refusing to overwrite immutable v1: {name}")
            else:
                with path.open("xb") as target:
                    target.write(encoded)
        elif read_bounded(path)!=encoded:
            raise SystemExit(f"Reproducibility failed: {name}")
        print(f"{name}: {len(encoded)} bytes sha256={hashlib.sha256(encoded).hexdigest()}")
    print(f"F04_SYNTHETIC_TRAIN_PASS records={sum(report['counts'].values())} candidate_models=10 elapsed={time.monotonic()-start:.3f}s")


if __name__=="__main__":
    main()
