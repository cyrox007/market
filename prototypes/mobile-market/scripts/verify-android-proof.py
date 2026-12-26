#!/usr/bin/env python3
"""Fail-closed CNG/APK evidence. Native compilation is deliberately not simulated."""
import argparse
import hashlib
import json
from pathlib import Path
import re
import subprocess
import xml.etree.ElementTree as ET
import zipfile

ROOT = Path(__file__).resolve().parents[1]
ANDROID = '{http://schemas.android.com/apk/res/android}'
TOOLS = '{http://schemas.android.com/tools}'
PACKAGE = 'test.market.nativeprototype'
FORBIDDEN = ('android.permission.INTERNET', 'android.permission.POST_NOTIFICATIONS')
MAGIC = bytes.fromhex('c61fbc03c103191f')
HBC_VERSION = 99
HERMES_COORDINATE = 'com.facebook.hermes:hermes-android:260318099.0.5'
NATIVE_LIBS = ('lib/arm64-v8a/libhermesvm.so', 'lib/arm64-v8a/libreactnative.so')


def require(condition, description):
    if not condition:
        raise SystemExit(description)


def verify_prebuild():
    manifest = ET.parse(ROOT / 'android/app/src/main/AndroidManifest.xml').getroot()
    for permission in FORBIDDEN:
        require(any(node.get(ANDROID+'name') == permission and node.get(TOOLS+'node') == 'remove'
                    for node in manifest.findall('uses-permission')), f'Missing removal of {permission}')
    application = manifest.find('application')
    require(application is not None and application.get(ANDROID+'allowBackup') == 'false', 'CNG must disable backup')
    require(any(node.get(ANDROID+'name') == 'expo.modules.updates.ENABLED' and node.get(ANDROID+'value') == 'false'
                for node in application.findall('meta-data')), 'CNG must disable updates')
    require(any(node.get(ANDROID+'scheme') == 'market-prototype' for node in application.iter('data')), 'Missing synthetic deep-link scheme')
    gradle = (ROOT / 'android/app/build.gradle').read_text()
    require(re.search(r"applicationId\s+['\"]test\.market\.nativeprototype['\"]", gradle), 'Wrong CNG application ID')
    require(re.search(r'release\s*\{[^}]*signingConfig\s+signingConfigs\.debug', gradle), 'Release variant must use stock debug signature')
    wrapper = (ROOT / 'android/gradle/wrapper/gradle-wrapper.properties').read_text()
    require('gradle-9.4.1-bin.zip' in wrapper, 'Unexpected locked Expo Gradle wrapper')
    print('MARKET_NATIVE_ANDROID_CNG_PASS (not an APK)')


def command(*args):
    return subprocess.check_output(args, cwd=ROOT, text=True, stderr=subprocess.STDOUT)


def digest_file(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def verify_debug_cert(signer_output, expected):
    # apksigner can label a verified v3/v3.1 signer by its SDK interval instead
    # of numbering it. Require one actual signer, never a Source Stamp or key digest.
    candidates = [line for line in signer_output.splitlines()
                  if 'Signer' in line and 'certificate SHA-256 digest:' in line
                  and not line.startswith('Source Stamp Signer ')]
    require(len(candidates) == 1, 'Expected exactly one APK signing certificate fingerprint')
    match = re.fullmatch(
        r'(?:V2 Signer:|Signer (?:#1|\(minSdkVersion=\d+(?: \(dev release=true\))?, maxSdkVersion=\d+\)))'
        r' certificate SHA-256 digest:\s*([0-9a-fA-F]{64})', candidates[0])
    require(match, 'Unrecognized APK signing certificate fingerprint format')
    require(match.group(1).lower() == expected, 'APK not signed with generated synthetic debug key')


def verify_native_payload(archive):
    entries = archive.namelist()
    native_inventory = sorted(name for name in entries if name.startswith('lib/') and name.endswith('.so'))
    print('APK native library inventory: ' + json.dumps(native_inventory))
    require('classes.dex' in entries and archive.getinfo('classes.dex').file_size > 0, 'No native Android dex')
    for lib in NATIVE_LIBS:
        require(entries.count(lib) == 1 and archive.getinfo(lib).file_size > 64, f'Missing real native library {lib}')
        with archive.open(lib) as stream:
            header = stream.read(64)
        # ELF64, little-endian, current ELF version, shared object, EM_AARCH64 (183).
        require(header[:7] == b'\x7fELF\x02\x01\x01' and header[16:20] == b'\x03\x00\xb7\x00',
                f'Not an arm64 ELF shared library: {lib}')
    bundle = archive.read('assets/index.android.bundle')
    require(len(bundle) > 1024 and bundle.startswith(MAGIC)
            and int.from_bytes(bundle[8:12], 'little') == HBC_VERSION, 'No embedded Hermes bytecode v99 bundle')
    return bundle


def verify_apk(apk, sdk, report):
    apk = (ROOT / apk).resolve()
    tools = Path(sdk) / 'build-tools/37.0.0'
    require(apk.is_file() and apk.stat().st_size > 0, 'APK missing/empty')
    badging = command(str(tools/'aapt'), 'dump', 'badging', str(apk))
    require(re.search(r"^package: name='test\.market\.nativeprototype'", badging, re.M), 'Wrong APK package')
    require("sdkVersion:'24'" in badging and "targetSdkVersion:'36'" in badging, 'Unexpected APK SDK contract')
    require("native-code: 'arm64-v8a'" in badging, 'Expected arm64 APK')
    permissions = command(str(tools/'aapt'), 'dump', 'permissions', str(apk))
    require(all(permission not in permissions for permission in FORBIDDEN), 'APK permits network or push')
    manifest = command(str(tools/'aapt'), 'dump', 'xmltree', str(apk), 'AndroidManifest.xml')
    require('market-prototype' in manifest, 'APK lost synthetic deep-link scheme')
    signer = command(str(tools/'apksigner'), 'verify', '--print-certs', str(apk))
    print(signer)  # public certificate metadata from the synthetic debug-signed APK
    stock_debug_cert = subprocess.check_output(['keytool', '-exportcert', '-alias', 'androiddebugkey', '-keystore',
        str(ROOT/'android/app/debug.keystore'), '-storepass', 'android'], cwd=ROOT)
    cert_sha = hashlib.sha256(stock_debug_cert).hexdigest()
    verify_debug_cert(signer, cert_sha)
    with zipfile.ZipFile(apk) as archive:
        bundle = verify_native_payload(archive)
    proof = {
        'kind': 'synthetic Android APK (release variant; debug signed; not a store release)',
        'source_commit': command('git', 'rev-parse', 'HEAD').strip(),
        'source_tree': command('git', 'rev-parse', 'HEAD^{tree}').strip(),
        'application_id': PACKAGE, 'abi': 'arm64-v8a', 'min_sdk': 24, 'target_sdk': 36,
        'apk_sha256': digest_file(apk), 'apk_bytes': apk.stat().st_size,
        'embedded_hermes_sha256': hashlib.sha256(bundle).hexdigest(), 'embedded_hermes_bytes': len(bundle),
        'hermes_coordinate': HERMES_COORDINATE, 'embedded_hermes_version': HBC_VERSION, 'native_arm64_libraries': list(NATIVE_LIBS),
        'debug_cert_sha256': cert_sha, 'blocked_permissions': list(FORBIDDEN),
        'native_compile': True, 'installed_on_device': False, 'real_push': False, 'ios_native_compile': False,
    }
    Path(report).write_text(json.dumps(proof, indent=2)+'\n')
    print(json.dumps(proof, indent=2))
    print('MARKET_NATIVE_ANDROID_APK_PASS')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--prebuild-only', action='store_true')
    parser.add_argument('--apk')
    parser.add_argument('--sdk')
    parser.add_argument('--report')
    args = parser.parse_args()
    verify_prebuild()
    if not args.prebuild_only:
        require(args.apk and args.sdk and args.report, 'Specify real APK, SDK and report path')
        verify_apk(args.apk, args.sdk, args.report)


if __name__ == '__main__':
    main()
