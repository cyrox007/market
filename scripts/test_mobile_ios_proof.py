"""Synthetic verifier fixtures, not a simulator or application build."""
import plistlib
import struct
import tempfile
import unittest
import zipfile
from pathlib import Path
from verify_mobile_ios_proof import (
    ARM64, HBC_MAGIC, HBC_VERSION, IDENTIFIER, IOS_SIMULATOR, MH_EXECUTE, MH_DYLIB,
    SCHEME, verify_app, verify_archive, verify_hbc, verify_macho, verify_pbx_setting,
)


def macho(cpu=ARM64, platform=IOS_SIMULATOR, kind=MH_EXECUTE, entry=True):
    size = 1024
    build = struct.pack("<IIIIII", 0x32, 24, platform, 0x100400, 0x1A0400, 0)
    segment = struct.pack("<II16sQQQQIIII", 0x19, 72, b"__TEXT", 0, size, 0, size, 5, 5, 0, 0)
    commands = build + segment + (struct.pack("<IIQQ", 0x80000028, 24, 256, 0) if entry else b"")
    header = struct.pack("<IiiIIIII", 0xFEEDFACF, cpu, 0, kind, 3 if entry else 2, len(commands), 0, 0)
    return (header + commands).ljust(size, b"\0")


class IosProofVerifierTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.root = Path(self.temp.name)
        self.app = self.root / "MarketPrototype.app"
        self.app.mkdir()
        self.exe = self.app / "MarketPrototype"
        self.exe.write_bytes(macho())
        self.framework = self.app / "Frameworks/hermesvm.framework/hermesvm"
        self.framework.parent.mkdir(parents=True)
        self.framework.write_bytes(macho(kind=MH_DYLIB, entry=False))
        self.hbc = self.app / "main.jsbundle"
        self.hbc.write_bytes(HBC_MAGIC + struct.pack("<I", HBC_VERSION) + bytes(20) + struct.pack("<I", 53) + b"synthetic fixture")
        (self.app / "Expo.plist").write_bytes(plistlib.dumps({"EXUpdatesEnabled": False}))
        self.info = {
            "CFBundleExecutable": "MarketPrototype", "CFBundleIdentifier": IDENTIFIER,
            "CFBundlePackageType": "APPL", "CFBundleURLTypes": [{"CFBundleURLSchemes": [SCHEME, IDENTIFIER]}],
            "DTPlatformName": "iphonesimulator", "MinimumOSVersion": "16.4",
            "NSAppTransportSecurity": {"NSAllowsArbitraryLoads": False},
        }
        self.write_info()
        self.pods = self.root / "Podfile.lock"
        self.pods.write_text("PODS:\n  - hermes-engine (260318099.0.5):\n")
        self.archive = self.root / "app.zip"

    def tearDown(self):
        self.temp.cleanup()

    def write_info(self):
        (self.app / "Info.plist").write_bytes(plistlib.dumps(self.info))

    def pack(self, corrupt=False):
        with zipfile.ZipFile(self.archive, "w") as archive:
            for file in self.app.rglob("*"):
                if not file.is_file():
                    continue
                if corrupt and file == self.hbc:
                    archive.writestr(self.app.name + "/" + str(file.relative_to(self.app)), b"incorrect")
                else:
                    archive.write(file, self.app.name + "/" + str(file.relative_to(self.app)))

    def test_openstep_quoted_and_unquoted_settings_are_exact(self):
        for value in [IDENTIFIER, '"' + IDENTIFIER + '"']:
            verify_pbx_setting(f"    PRODUCT_BUNDLE_IDENTIFIER = {value};\n", "PRODUCT_BUNDLE_IDENTIFIER", IDENTIFIER)
        for text in ["", "    PRODUCT_BUNDLE_IDENTIFIER = test.market.nativeprototype.other;",
                     '    PRODUCT_BUNDLE_IDENTIFIER = "test.market.nativeprototype;',
                     "    PRODUCT_BUNDLE_IDENTIFIER = test.market.nativeprototype;\n    PRODUCT_BUNDLE_IDENTIFIER = other;"]:
            with self.assertRaises(ValueError):
                verify_pbx_setting(text, "PRODUCT_BUNDLE_IDENTIFIER", IDENTIFIER)

    def test_missing_or_wrong_hermes_framework_not_accepted(self):
        self.framework.unlink()
        with self.assertRaises(ValueError):
            verify_app(self.app, self.pods)
        self.framework.write_bytes(macho(cpu=0x01000007, kind=MH_DYLIB, entry=False))
        with self.assertRaises(ValueError):
            verify_app(self.app, self.pods)

    def test_valid_synthetic_contract_and_archive(self):
        report = verify_app(self.app, self.pods)
        self.assertEqual(report["executable"]["platform"], "iOS Simulator")
        self.assertEqual(report["embedded_hermes"]["version"], 99)
        self.pack()
        self.assertGreater(verify_archive(self.archive, self.app, report)["bytes"], 0)

    def test_other_native_architecture_and_platform_not_accepted(self):
        for cpu, platform in [(0x01000007, IOS_SIMULATOR), (ARM64, 2), (ARM64, 1)]:
            with self.subTest(cpu=cpu, platform=platform):
                self.exe.write_bytes(macho(cpu=cpu, platform=platform))
                with self.assertRaises(ValueError):
                    verify_macho(self.exe)

    def test_missing_native_entrypoint_and_invalid_structure_not_accepted(self):
        for data in [macho(entry=False), macho()[:40], b"not a compiled binary"]:
            self.exe.write_bytes(data)
            with self.assertRaises(ValueError):
                verify_macho(self.exe)

    def test_embedded_javascript_source_or_wrong_hermes_version_not_accepted(self):
        for data in [b"console.log('not native')", HBC_MAGIC + struct.pack("<I", 98) + b"wrong"]:
            self.hbc.write_bytes(data)
            with self.assertRaises(ValueError):
                verify_hbc(self.hbc)

    def test_wrong_identity_and_push_background_mode_not_accepted(self):
        self.info["CFBundleIdentifier"] = "com.other.app"
        self.write_info()
        with self.assertRaises(ValueError):
            verify_app(self.app, self.pods)
        self.info["CFBundleIdentifier"] = IDENTIFIER
        self.info["UIBackgroundModes"] = ["remote-notification"]
        self.write_info()
        with self.assertRaises(ValueError):
            verify_app(self.app, self.pods)

    def test_distribution_signing_and_wrong_hermes_pod_not_accepted(self):
        provision = self.app / "embedded.mobileprovision"
        provision.touch()
        with self.assertRaises(ValueError):
            verify_app(self.app, self.pods)
        provision.unlink()
        self.pods.write_text("PODS:\n  - hermes-engine (0.0.0)\n")
        with self.assertRaises(ValueError):
            verify_app(self.app, self.pods)

    def test_archive_content_mismatch_not_accepted(self):
        report = verify_app(self.app, self.pods)
        self.pack(corrupt=True)
        with self.assertRaises(ValueError):
            verify_archive(self.archive, self.app, report)


if __name__ == "__main__":
    unittest.main()
