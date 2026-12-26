"""Parser fixtures only; real signature verification remains mandatory in the APK job."""
import importlib.util
from pathlib import Path
import unittest

spec = importlib.util.spec_from_file_location('verify_android_proof', Path(__file__).with_name('verify-android-proof.py'))
proof = importlib.util.module_from_spec(spec)
spec.loader.exec_module(proof)


class DebugCertFingerprintTest(unittest.TestCase):
    expected = 'ab' * 32
    wrong = 'cd' * 32
    range_signer = 'Signer (minSdkVersion=28, maxSdkVersion=2147483647) certificate SHA-256 digest: '
    numbered_signer = 'Signer #1 certificate SHA-256 digest: '

    def test_numbered_and_current_sdk_range_labels(self):
        for label in (self.numbered_signer, self.range_signer):
            with self.subTest(label=label):
                proof.verify_debug_cert(label + self.expected.upper() + '\n', self.expected)

    def test_actual_build_tools_37_v2_output(self):
        # Captured CI run 52002580303 job 160786338354, actual synthetic public certificate.
        expected = 'fac61745dc0903786fb9ede62a962b399f7348f0bb6f899b8332667591033b9c'
        actual = ('V2 Signer: certificate DN: CN=Android Debug, OU=Android, O=Unknown, L=Unknown, ST=Unknown, C=US\n'
                  'V2 Signer: certificate SHA-256 digest: ' + expected + '\n'
                  'V2 Signer: certificate SHA-1 digest: 5e8f16062ea3cd2c4a0d547876baa6f38cabf625\n'
                  'V2 Signer: certificate MD5 digest: 20f46148b72d8e5e5ca23d37a4f41490\n')
        proof.verify_debug_cert(actual, expected)
        with self.assertRaises(SystemExit):
            proof.verify_debug_cert(actual, self.wrong)
        with self.assertRaises(SystemExit):
            proof.verify_debug_cert(actual + self.numbered_signer + expected, expected)
        with self.assertRaises(SystemExit):
            proof.verify_debug_cert(actual + 'V3 Signer: certificate SHA-256 digest: ' + expected, expected)

    def test_wrong_digest(self):
        with self.assertRaises(SystemExit):
            proof.verify_debug_cert(self.range_signer + self.wrong, self.expected)

    def test_missing_and_malformed_digest(self):
        for output in ('', self.range_signer + 'ab', 'Source Stamp Signer certificate SHA-256 digest: ' + self.expected,
                       'Signer #1 public key SHA-256 digest: ' + self.expected):
            with self.subTest(output=output), self.assertRaises(SystemExit):
                proof.verify_debug_cert(output, self.expected)

    def test_multiple_signers_rejected(self):
        for second in (self.expected, self.wrong):
            with self.subTest(second=second), self.assertRaises(SystemExit):
                proof.verify_debug_cert(self.numbered_signer + self.expected + '\nSigner #2 certificate SHA-256 digest: ' + second, self.expected)


if __name__ == '__main__':
    unittest.main()
