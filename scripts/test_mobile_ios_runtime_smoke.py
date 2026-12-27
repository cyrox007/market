import stat
import tempfile
import unittest
import zipfile
from pathlib import Path
from unittest.mock import patch
from types import SimpleNamespace
from mobile_ios_runtime_smoke import foreground_pid, matches, validate_members


class RuntimeSmokeEvidenceTest(unittest.TestCase):
    def test_native_ocr_matching_is_not_satisfied_by_generic_screen(self):
        self.assertTrue(matches(["Мобильный прототип", "Разрешённым тестовым", "экранам"],
                                ("мобильный прототип", "разрешенным тестовым экранам")))
        self.assertFalse(matches(["Мобильный прототип"], ("тестовый вход",)))
        self.assertFalse(matches(["Тестовый вход", "Metro Error"], ("после тестового входа",)))

    def test_pid_must_be_the_running_synthetic_bundle(self):
        text = "PID\tStatus\tLabel\n-\t0\tUIKitApplication:test.market.nativeprototype\n42\t0\tcom.apple.other\n"
        with patch("mobile_ios_runtime_smoke.sim", return_value=SimpleNamespace(stdout=text)):
            self.assertIsNone(foreground_pid("fixture"))
        with patch("mobile_ios_runtime_smoke.sim",
                   return_value=SimpleNamespace(stdout=text.replace("-\t0\tUIKit", "51\t0\tUIKit"))):
            self.assertEqual(foreground_pid("fixture", 51), 51)
            self.assertIsNone(foreground_pid("fixture", 52))

    def test_archive_root_symlinks_and_traversal_rejected(self):
        with tempfile.TemporaryDirectory() as directory:
            archive = Path(directory) / "fixture.zip"
            for name in ("MarketPrototype.app/../other", "/absolute", "Other.app/file"):
                with zipfile.ZipFile(archive, "w") as value:
                    value.writestr(name, "fixture")
                with self.assertRaises(ValueError):
                    validate_members(archive)
            info = zipfile.ZipInfo("MarketPrototype.app/unsafe")
            info.create_system = 3
            info.external_attr = (stat.S_IFLNK | 0o777) << 16
            with zipfile.ZipFile(archive, "w") as value:
                value.writestr(info, "../../other")
            with self.assertRaises(ValueError):
                validate_members(archive)


if __name__ == "__main__":
    unittest.main()
