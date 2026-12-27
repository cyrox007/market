#!/usr/bin/env python3
"""Verify CNG output and an actual non-store iOS simulator .app independently."""
import argparse
import hashlib
import json
import plistlib
import re
import struct
import subprocess
import zipfile
from pathlib import Path

IDENTIFIER = "test.market.nativeprototype"
SCHEME = "market-prototype"
HERMES_VERSION = "260318099.0.5"
HBC_VERSION = 99
HBC_MAGIC = bytes.fromhex("c61fbc03c103191f")
MIN_IOS = "16.4"
ARM64 = 0x0100000C
MH_EXECUTE = 2
MH_DYLIB = 6
LC_BUILD_VERSION = 0x32
LC_SEGMENT_64 = 0x19
LC_MAIN = 0x80000028
IOS_SIMULATOR = 7


def require(condition, label):
    if not condition:
        raise ValueError(label)


def plist(path):
    with path.open("rb") as value:
        return plistlib.load(value)


def digest(path):
    with path.open("rb") as value:
        return {"bytes": path.stat().st_size, "sha256": hashlib.file_digest(value, "sha256").hexdigest()}


def version_number(value):
    return tuple(int(part) for part in str(value).split("."))


def unpack_version(value):
    return f"{value >> 16}.{(value >> 8) & 255}.{value & 255}"


def verify_macho(path, expected_type=MH_EXECUTE):
    """Thin arm64 executable, or a single-arm64 FAT wrapper for the embedded dylib."""
    with path.open("rb") as value:
        file_size = path.stat().st_size
        require(file_size >= 32, "truncated Mach-O")
        start = value.read(8)
        fat_magic, arch_count = struct.unpack(">II", start)
        slice_offset, slice_size, subtype, container = 0, file_size, None, "thin"
        if fat_magic in (0xCAFEBABE, 0xCAFEBABF):
            # Apple cctools lipo -remove keeps a fat container even with one slice.
            # See include/mach-o/fat.h; FAT headers are big-endian.
            require(expected_type == MH_DYLIB and arch_count == 1, "unexpected or multi-slice fat binary")
            if fat_magic == 0xCAFEBABE:
                entry_size = 20
                entry = value.read(entry_size)
                require(len(entry) == entry_size, "truncated FAT arch record")
                cpu, subtype, slice_offset, slice_size, alignment = struct.unpack(">iiIII", entry)
                container = "fat32-single"
            else:
                entry_size = 32
                entry = value.read(entry_size)
                require(len(entry) == entry_size, "truncated FAT64 arch record")
                cpu, subtype, slice_offset, slice_size, alignment, reserved = struct.unpack(">iiQQII", entry)
                require(reserved == 0, "invalid FAT64 reserved field")
                container = "fat64-single"
            require(cpu == ARM64 and 0 <= alignment <= 63, "unexpected FAT architecture or alignment")
            require(slice_offset >= 8 + entry_size and slice_offset % (1 << alignment) == 0
                    and slice_size >= 32 and slice_offset + slice_size <= file_size, "invalid FAT slice bounds")
        value.seek(slice_offset)
        header = value.read(32)
        require(len(header) == 32, "truncated Mach-O header")
        magic, cpu, inner_subtype, kind, count, size, _, _ = struct.unpack("<IiiIIIII", header)
        require(magic == 0xFEEDFACF and cpu == ARM64 and kind == expected_type, "wrong native Mach-O architecture or type")
        require(subtype is None or subtype == inner_subtype, "FAT slice subtype mismatch")
        require(0 < count <= 4096 and 0 < size <= min(slice_size - 32, 4_000_000), "invalid load command region")
        commands = value.read(size)
        platforms = []
        text_segment = False
        entrypoint = None
        offset = 0
        for _ in range(count):
            require(offset + 8 <= len(commands), "truncated load command")
            command, length = struct.unpack_from("<II", commands, offset)
            require(length >= 8 and length % 4 == 0 and offset + length <= len(commands), "invalid load command length")
            if command == LC_BUILD_VERSION:
                require(length >= 24, "truncated LC_BUILD_VERSION")
                _, _, platform, minos, sdk, tools = struct.unpack_from("<IIIIII", commands, offset)
                require(length == 24 + tools * 8, "invalid build-version tool count")
                platforms.append((platform, minos, sdk))
            elif command == LC_SEGMENT_64:
                require(length >= 72, "truncated segment command")
                _, _, segment, _, _, fileoff, filesize, _, _, sections, _ = struct.unpack_from("<II16sQQQQIIII", commands, offset)
                require(length == 72 + sections * 80, "invalid segment section count")
                if segment.rstrip(b"\0") == b"__TEXT":
                    text_segment = 0 < filesize <= slice_size and fileoff + filesize <= slice_size
            elif command == LC_MAIN:
                require(length == 24 and entrypoint is None, "invalid native entrypoint")
                _, _, entrypoint, _ = struct.unpack_from("<IIQQ", commands, offset)
            offset += length
        require(offset == len(commands) and len(platforms) == 1, "missing or ambiguous build platform")
        require(text_segment, "missing native text segment")
        if expected_type == MH_EXECUTE:
            require(entrypoint is not None and 0 < entrypoint < slice_size, "missing native entrypoint")
        platform, minos, sdk = platforms[0]
        require(platform == IOS_SIMULATOR, "not an iOS Simulator binary")
        require(minos > 0 and sdk >= minos, "invalid native SDK or minimum OS")
        if expected_type == MH_EXECUTE:
            require(version_number(unpack_version(minos)) >= version_number(MIN_IOS), "unexpected minimum iOS")
        return {"arch": "arm64", "platform": "iOS Simulator", "minos": unpack_version(minos), "sdk": unpack_version(sdk),
                "container": container, "slice_offset": slice_offset, "slice_bytes": slice_size, **digest(path)}


def verify_hbc(path):
    with path.open("rb") as value:
        head = value.read(36)
    require(path.stat().st_size > 36 and len(head) == 36 and head[:8] == HBC_MAGIC, "missing embedded Hermes bytecode")
    require(struct.unpack_from("<I", head, 8)[0] == HBC_VERSION, "unexpected Hermes bytecode version")
    require(struct.unpack_from("<I", head, 32)[0] == path.stat().st_size, "Hermes header length does not match the file")
    return {"version": HBC_VERSION, **digest(path)}


def verify_plist(info, *, built):
    schemes = {scheme for item in info.get("CFBundleURLTypes", []) for scheme in item.get("CFBundleURLSchemes", [])}
    require(schemes == {SCHEME, IDENTIFIER}, "unexpected custom URL schemes")
    require("remote-notification" not in info.get("UIBackgroundModes", []), "remote notifications background mode present")
    require(not info.get("NSAppTransportSecurity", {}).get("NSAllowsArbitraryLoads", False), "unrestricted transport security")
    if built:
        require(info.get("CFBundleIdentifier") == IDENTIFIER and info.get("CFBundlePackageType") == "APPL", "wrong application identifier or package type")
        require(info.get("DTPlatformName") == "iphonesimulator", "wrong application metadata platform")
        require(version_number(info.get("MinimumOSVersion", "0")) >= version_number(MIN_IOS), "unsupported minimum OS")


def verify_pbx_setting(pbx, key, expected):
    # CocoaPods' Xcodeproj/Nanaimo rewrites OpenStep strings and may remove
    # unnecessary quotes (dots are valid in an unquoted string).
    values = re.findall(r"^[ \t]*" + re.escape(key) + r"[ \t]*=[ \t]*([^;\r\n]+);[ \t]*$", pbx, re.M)
    valid = {expected, '"' + expected + '"'}
    require(bool(values) and all(value.strip() in valid for value in values),
            f"missing or incorrect {key} in native project")


def verify_prebuild(prototype):
    ios = prototype / "ios"
    app = ios / "MarketPrototype"
    pbx = (ios / "MarketPrototype.xcodeproj/project.pbxproj").read_text()
    verify_pbx_setting(pbx, 'PRODUCT_BUNDLE_IDENTIFIER', IDENTIFIER)
    verify_pbx_setting(pbx, 'IPHONEOS_DEPLOYMENT_TARGET', MIN_IOS)
    require((ios / "MarketPrototype.xcodeproj/xcshareddata/xcschemes/MarketPrototype.xcscheme").is_file(), "missing generated scheme")
    require(json.loads((ios / "Podfile.properties.json").read_text()).get("expo.jsEngine") == "hermes", "Hermes disabled in generated project")
    require(plist(app / "MarketPrototype.entitlements") == {}, "synthetic app declares entitlements")
    require(plist(app / "Supporting/Expo.plist").get("EXUpdatesEnabled") is False, "Expo updates enabled")
    verify_plist(plist(app / "Info.plist"), built=False)
    require("BUNDLE_COMMAND" in pbx and "export:embed" in pbx, "generated native bundle build phase missing")
    print("MARKET_NATIVE_IOS_CNG_PASS")


def verify_app(app, podlock):
    require(app.is_dir() and app.name == "MarketPrototype.app", "actual compiled app directory missing")
    info = plist(app / "Info.plist")
    verify_plist(info, built=True)
    name = info.get("CFBundleExecutable")
    require(name == "MarketPrototype", "unexpected executable")
    require(not (app / "embedded.mobileprovision").exists() and not (app / "_CodeSignature/CodeResources").exists(), "unexpected distribution signing material")
    require(re.search(r"^  - hermes-engine \(" + re.escape(HERMES_VERSION) + r"\)", podlock.read_text(), re.M), "resolved Hermes pod mismatch")
    executable = verify_macho(app / name)
    bundle = verify_hbc(app / "main.jsbundle")
    updates = app / "Expo.plist"
    require(updates.is_file() and plist(updates).get("EXUpdatesEnabled") is False, "built Expo updates enabled or configuration missing")
    # Original Xcode 26.4.1 output links and embeds this exact Hermes framework.
    framework = app / "Frameworks/hermesvm.framework/hermesvm"
    require(framework.is_file(), "embedded Hermes VM absent")
    frameworks = {str(framework.relative_to(app)): verify_macho(framework, MH_DYLIB)}
    return {"bundle_identifier": IDENTIFIER, "scheme": SCHEME, "executable": executable,
            "embedded_hermes": bundle, "resolved_hermes_pod": HERMES_VERSION, "podfile_lock": digest(podlock),
            "embedded_hermes_frameworks": frameworks, "info_plist": digest(app / "Info.plist"),
            "expo_plist": digest(updates), "code_signing": "not distribution-signed"}


def verify_archive(archive, app, app_report):
    root = app.name + "/"
    with zipfile.ZipFile(archive) as value:
        files = value.namelist()
        verified_files = {"MarketPrototype": app_report["executable"], "main.jsbundle": app_report["embedded_hermes"],
                          "Info.plist": app_report["info_plist"], "Expo.plist": app_report["expo_plist"],
                          **app_report["embedded_hermes_frameworks"]}
        for relative, expected in verified_files.items():
            name = root + relative
            require(files.count(name) == 1, "compiled executable or HBC absent/ambiguous in archive")
            require(value.getinfo(name).file_size == expected["bytes"], "archived size mismatch")
            with value.open(name) as stream:
                require(hashlib.file_digest(stream, "sha256").hexdigest() == expected["sha256"], "archived content mismatch")
        require(not any(name.endswith("/embedded.mobileprovision") for name in files), "unexpected provisioning profile in archive")
        require(value.testzip() is None, "corrupt application archive")
    return digest(archive)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--prototype", type=Path, required=True)
    parser.add_argument("--app", type=Path)
    parser.add_argument("--archive", type=Path)
    parser.add_argument("--report", type=Path)
    args = parser.parse_args()
    verify_prebuild(args.prototype)
    if args.app is None:
        require(args.archive is None and args.report is None, "compile proof arguments missing")
        return
    require(args.archive is not None and args.report is not None, "archive and report required")
    result = verify_app(args.app, args.prototype / "ios/Podfile.lock")
    result["archive"] = verify_archive(args.archive, args.app, result)
    result["git_commit"] = subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=args.prototype, text=True).strip()
    result["git_tree"] = subprocess.check_output(["git", "rev-parse", "HEAD^{tree}"], cwd=args.prototype, text=True).strip()
    result["xcode"] = subprocess.check_output(["xcodebuild", "-version"], text=True).strip()
    result["cocoapods"] = subprocess.check_output(["pod", "--version"], text=True).strip()
    result["scope"] = "compile-only synthetic simulator app; no device installation, launch, signing identity, store or real push"
    args.report.write_text(json.dumps(result, indent=2, ensure_ascii=False) + "\n")
    print(json.dumps(result, indent=2))
    print("MARKET_NATIVE_IOS_SIMULATOR_APP_PASS")


if __name__ == "__main__":
    main()
