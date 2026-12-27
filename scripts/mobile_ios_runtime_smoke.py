#!/usr/bin/env python3
"""Boot a dedicated iOS Simulator and run the exact previously built synthetic artifact."""
import argparse
import json
import platform
import shutil
import re
import stat
import struct
import subprocess
import tempfile
import time
import uuid
import zipfile
from pathlib import Path, PurePosixPath

from verify_mobile_ios_proof import IDENTIFIER, digest, require, verify_app, verify_archive

RUNTIME_ID = "com.apple.CoreSimulator.SimRuntime.iOS-26-4"
DEVICE_TYPE = "com.apple.CoreSimulator.SimDeviceType.iPhone-17"
ARCHIVE = "market-native-synthetic-ios-simulator-arm64.zip"
INITIAL = ("светофор мебели", "мобильный прототип", "тестовый вход")
PENDING = INITIAL + ("после тестового входа", "проверим право на экран")
INVALID = INITIAL + ("ссылка не относится", "разрешенным тестовым экранам")


def run(args, timeout=30, check=True):
    result = subprocess.run([str(x) for x in args], text=True, capture_output=True, timeout=timeout)
    if check and result.returncode:
        raise RuntimeError(f"{args[0]} {args[1]} exited {result.returncode}: {(result.stdout + result.stderr)[-1800:]}")
    return result


def sim(*args, **kwargs):
    return run(["xcrun", "simctl", *args], **kwargs)


def normalized(text):
    return "".join(char for char in text.casefold().replace("ё", "е") if char.isalnum())


def matches(text, expected):
    value = normalized(" ".join(text))
    return all(normalized(phrase) in value for phrase in expected)


def validate_members(archive):
    with zipfile.ZipFile(archive) as value:
        for member in value.infolist():
            path = PurePosixPath(member.filename)
            require(path.parts and not path.is_absolute() and ".." not in path.parts, "unsafe archive pathname")
            require(path.parts[0] == "MarketPrototype.app" or
                    (len(path.parts) >= 2 and path.parts[:2] == ("__MACOSX", "MarketPrototype.app")),
                    "unexpected archive root")
            require(not stat.S_ISLNK(member.external_attr >> 16), "unexpected archive symlink")


def verify_artifact(artifact_dir, extracted, expected_tree, expected_commit, expected_native_sha, *, verify_only):
    proof = json.loads((artifact_dir / "proof.json").read_text())
    archive = artifact_dir / ARCHIVE
    require(proof["git_tree"] == expected_tree and proof["git_commit"] == expected_commit,
            "source Git proof mismatch")
    require(proof["archive"]["sha256"] == expected_native_sha and digest(archive) == proof["archive"],
            "artifact digest mismatch")
    validate_members(archive)
    if verify_only:
        # Linux inspection only. Do not rely on Python extraction for executable mode bits.
        with zipfile.ZipFile(archive) as value:
            value.extractall(extracted)
    else:
        run(["ditto", "-x", "-k", archive, extracted], timeout=60)
    app = extracted / "MarketPrototype.app"
    actual = verify_app(app, artifact_dir / "Podfile.lock")
    for field, value in actual.items():
        require(proof.get(field) == value, f"compiled artifact proof mismatch: {field}")
    require(verify_archive(archive, app, actual) == proof["archive"], "compiled archive contents mismatch")
    print("MARKET_NATIVE_IOS_EXACT_ARTIFACT_PASS", proof["git_tree"], proof["archive"]["sha256"], flush=True)
    return app, proof


def foreground_pid(device, expected=None):
    output = sim("spawn", device, "launchctl", "list").stdout
    # launchctl's actual running application label includes the synthetic bundle ID.
    rows = [line.split(maxsplit=2) for line in output.splitlines() if IDENTIFIER in line]
    pids = [int(row[0]) for row in rows if len(row) == 3 and row[0].isdigit() and int(row[0]) > 0]
    if len(set(pids)) != 1 or (expected is not None and pids[0] != expected):
        # Only the dedicated test app's launchctl rows are diagnostic output.
        print("MARKET_SIMULATOR_PID_PENDING", json.dumps({"expected": expected, "rows": rows}), flush=True)
        return None
    return pids[0]


def screenshot(device, output, ocr, expected, pid=None):
    # A slow standard runner produced a valid PNG before simctl exceeded 10s.
    # Preserve it for diagnostics, but only a successful fresh capture can PASS.
    deadline = time.monotonic() + 120
    last_text = []
    last_pid = None
    attempts_dir = output.parent / "attempts"
    attempts_dir.mkdir(exist_ok=True)
    attempt = 0

    def remaining():
        return min(30, max(1, int(deadline - time.monotonic())))

    while time.monotonic() < deadline:
        attempt += 1
        candidate = attempts_dir / f"{output.stem}-{attempt:02d}.png"
        try:
            sim("io", device, "screenshot", candidate, timeout=remaining())
        except subprocess.TimeoutExpired:
            print("MARKET_SIMULATOR_CAPTURE_TIMEOUT", candidate.name,
                  "bytes", candidate.stat().st_size if candidate.exists() else 0, flush=True)
            time.sleep(2)
            continue
        data = candidate.read_bytes()[:24]
        require(data[:8] == b"\x89PNG\r\n\x1a\n" and data[12:16] == b"IHDR", "not a simulator PNG")
        width, height = struct.unpack(">II", data[16:24])
        require(width >= 600 and height >= 1000 and height > width, "unexpected simulator screenshot geometry")
        try:
            last_text = json.loads(run([ocr, candidate], timeout=remaining()).stdout)
            last_pid = foreground_pid(device, pid)
        except subprocess.TimeoutExpired:
            print("MARKET_SIMULATOR_EVIDENCE_TIMEOUT", candidate.name, flush=True)
            time.sleep(2)
            continue
        print("MARKET_SIMULATOR_SCREEN_ATTEMPT", candidate.name,
              json.dumps({"pid": last_pid, "expected_pid": pid, "ocr": last_text}, ensure_ascii=False), flush=True)
        if last_pid is not None and matches(last_text, expected):
            shutil.copyfile(candidate, output)
            report = {"pid": last_pid, "width": width, "height": height, "ocr": last_text, **digest(output)}
            print("MARKET_SIMULATOR_SCREEN_PASS", output.name, json.dumps(report, ensure_ascii=False), flush=True)
            return report
        time.sleep(2)
    raise RuntimeError(f"Native foreground text not confirmed for {output.name}; pid={last_pid}; text={last_text}")


def smoke(app, proof, output_dir):
    require(platform.system() == "Darwin" and platform.machine() == "arm64", "standard macOS arm64 required")
    require(run(["xcodebuild", "-version"]).stdout.splitlines()[0] == "Xcode 26.4.1", "expected Xcode26.4.1")
    runtimes = json.loads(sim("list", "runtimes", "-j").stdout)["runtimes"]
    runtime = next((item for item in runtimes if item["identifier"] == RUNTIME_ID and item.get("isAvailable")), None)
    require(runtime is not None and runtime.get("version") in {"26.4", "26.4.1"}, "expected installed iOS26.4 simulator runtime unavailable")
    devices = json.loads(sim("list", "devicetypes", "-j").stdout)["devicetypes"]
    require(any(item["identifier"] == DEVICE_TYPE for item in devices), "expected iPhone17 simulator type missing")
    print("MARKET_SIMULATOR_RUNTIME", runtime["identifier"], runtime["version"], DEVICE_TYPE, flush=True)
    ocr = output_dir.parent / f"market-ios-smoke-ocr-{uuid.uuid4()}"
    source = Path(__file__).with_name("mobile-ios-smoke-ocr.swift")
    run(["xcrun", "swiftc", source, "-o", ocr], timeout=90)
    device = None
    try:
        # A brand-new dedicated simulator; never use 'booted' or delete other devices.
        device = sim("create", "Market283-" + str(uuid.uuid4()), DEVICE_TYPE, RUNTIME_ID, timeout=60).stdout.strip()
        require(bool(re.fullmatch(r"[0-9A-Fa-f-]{36}", device)), "unexpected new simulator identifier")
        sim("boot", device, timeout=60)
        print(sim("bootstatus", device, "-b", timeout=300).stdout[-1000:], flush=True)
        sim("install", device, app, timeout=90)
        print("MARKET_SIMULATOR_INSTALL_PASS", IDENTIFIER, flush=True)
        launched = sim("launch", device, IDENTIFIER, timeout=60).stdout.strip()
        match = re.fullmatch(re.escape(IDENTIFIER) + r":\s*(\d+)", launched)
        require(match is not None, "simctl did not return the application PID")
        pid = int(match.group(1))
        require(pid > 0, "invalid simulator application PID")
        print("MARKET_SIMULATOR_LAUNCH_PID", pid, flush=True)
        screens = {}
        screens["initial"] = screenshot(device, output_dir / "01-initial.png", ocr, INITIAL, pid)
        sim("openurl", device, "market-prototype://orders/101")
        screens["warm_link"] = screenshot(device, output_dir / "02-warm-link.png", ocr, PENDING, pid)
        sim("openurl", device, "market-prototype://unsupported")
        screens["invalid_link"] = screenshot(device, output_dir / "03-invalid-link.png", ocr, INVALID, pid)
        sim("terminate", device, IDENTIFIER)
        sim("openurl", device, "market-prototype://orders/101")
        screens["cold_link"] = screenshot(device, output_dir / "04-cold-link.png", ocr, PENDING)
        report = {"artifact": proof["archive"], "artifact_git_tree": proof["git_tree"],
                  "artifact_git_commit": proof["git_commit"], "runtime": runtime["version"],
                  "device_type": DEVICE_TYPE, "screens": screens,
                  "scope": "actual iOS Simulator install, launch, foreground UI and synthetic warm/cold/invalid deep links; no account interaction, logout, device signing, production, store or real push"}
        (output_dir / "runtime-proof.json").write_text(json.dumps(report, ensure_ascii=False, indent=2) + "\n")
        print("MARKET_NATIVE_IOS_SIMULATOR_RUNTIME_PASS", flush=True)
    finally:
        try:
            if device and re.fullmatch(r"[0-9A-Fa-f-]{36}", device):
                try:
                    sim("shutdown", device, timeout=60, check=False)
                finally:
                    deleted = sim("delete", device, timeout=60, check=False)
                    require(deleted.returncode == 0, "could not delete the dedicated synthetic simulator")
        finally:
            ocr.unlink(missing_ok=True)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--artifact-dir", type=Path, required=True)
    parser.add_argument("--output-dir", type=Path)
    parser.add_argument("--expected-tree", required=True)
    parser.add_argument("--expected-commit", required=True)
    parser.add_argument("--expected-native-sha", required=True)
    parser.add_argument("--verify-only", action="store_true")
    args = parser.parse_args()
    require(bool(re.fullmatch(r"[0-9a-f]{40}", args.expected_tree)) and
            bool(re.fullmatch(r"[0-9a-f]{40}", args.expected_commit)) and
            bool(re.fullmatch(r"[0-9a-f]{64}", args.expected_native_sha)), "invalid pinned artifact identity")
    with tempfile.TemporaryDirectory(prefix="market-native-ios-smoke-") as directory:
        app, proof = verify_artifact(args.artifact_dir.resolve(), Path(directory),
                                     args.expected_tree, args.expected_commit, args.expected_native_sha,
                                     verify_only=args.verify_only)
        if not args.verify_only:
            require(args.output_dir is not None and not args.output_dir.exists(), "new output directory required")
            args.output_dir.mkdir(parents=True)
            smoke(app, proof, args.output_dir.resolve())


if __name__ == "__main__":
    main()
