import io
import unittest
import warnings
import zipfile

from apk_resources import file_resource, network_ca_reference, reference, unique_member

# AAPT2 SDK format (Debug::PrintTable and FileReference::Print), with observed
# manifest resource ID and representative shortened paths. Not a real APK log.
TABLE = '''Binary APK
Package name=test.market.androidpilot id=7f
  type raw id=0f entryCount=1
    resource 0x7f0f0000 raw/market_pilot_ca
      () (file) res/7Z.pem
      Flag disabled values:
  type xml id=11 entryCount=2
    resource 0x7f110000 xml/another_resource
      () (file) res/a9.xml type=XML
    resource 0x7f110001 xml/market_pilot_network
      () (file) res/XY.xml type=XML
      Flag disabled values:
'''
MANIFEST = ' A: android:networkSecurityConfig(0x01010527)=@0x7f110001\n'
NETWORK = '''E: network-security-config (line=1)
  E: base-config (line=1)
    A: cleartextTrafficPermitted=(type 0x12)0x0
    E: trust-anchors (line=1)
      E: certificates (line=1)
        A: src=@0x7f0f0000
'''


class ApkResourceTests(unittest.TestCase):
    def test_exact_named_ids_to_optimized_members(self):
        self.assertEqual(file_resource(TABLE, reference(MANIFEST, 'android:networkSecurityConfig'),
                                       'xml/market_pilot_network', 'XML'), 'res/XY.xml')
        self.assertEqual(file_resource(TABLE, network_ca_reference(NETWORK),
                                       'raw/market_pilot_ca', None), 'res/7Z.pem')

    def test_reject_wrong_id_name_package_and_duplicate(self):
        variants = [TABLE.replace('0x7f110001', '0x7f110002'),
                    TABLE.replace('xml/market_pilot_network', 'xml/other'),
                    TABLE.replace('test.market.androidpilot', 'com.other.app'),
                    TABLE + '    resource 0x7f110001 xml/another\n      () (file) res/Z.xml type=XML\n']
        for variant in variants:
            with self.subTest(variant=variant), self.assertRaises(RuntimeError):
                file_resource(variant, '0x7f110001', 'xml/market_pilot_network', 'XML')

    def test_reject_alternate_missing_wrong_type_alias_and_path(self):
        variants = [TABLE.replace('res/XY.xml type=XML', 'res/XY.xml type=XML\n      (v36) (file) res/Z.xml type=XML'),
                    TABLE.replace('() (file) res/XY.xml type=XML', ''),
                    TABLE.replace('res/XY.xml type=XML', 'res/XY.png type=PNG'),
                    TABLE.replace('(file) res/XY.xml type=XML', '@0x7f110000'),
                    TABLE.replace('res/XY.xml', 'res/../XY.xml')]
        for variant in variants:
            with self.subTest(variant=variant), self.assertRaises(RuntimeError):
                file_resource(variant, '0x7f110001', 'xml/market_pilot_network', 'XML')

    def test_reject_unexpected_tls_trust_or_cleartext(self):
        variants = [NETWORK.replace('0x0\n', '0xffffffff\n'),
                    NETWORK.replace('@0x7f0f0000', '"system"'),
                    NETWORK + '      E: certificates (line=1)\n        A: src="user"\n',
                    NETWORK + '  E: debug-overrides (line=1)\n',
                    NETWORK.replace('      E: certificates', '  E: certificates'),
                    NETWORK.replace('A: src=', 'A: overridePins=(type 0x12)0xffffffff\n        A: src=')]
        for variant in variants:
            with self.subTest(variant=variant), self.assertRaises(RuntimeError):
                network_ca_reference(variant)
        with self.assertRaises(RuntimeError):
            reference(MANIFEST + MANIFEST, 'android:networkSecurityConfig')

    def test_reject_missing_duplicate_or_empty_zip_member(self):
        data = io.BytesIO()
        with zipfile.ZipFile(data, 'w') as archive:
            archive.writestr('res/XY.xml', b'compiled')
            archive.writestr('res/empty.xml', b'')
            with warnings.catch_warnings():
                warnings.simplefilter('ignore', UserWarning)
                archive.writestr('res/duplicate.xml', b'one')
                archive.writestr('res/duplicate.xml', b'two')
        with zipfile.ZipFile(data) as archive:
            unique_member(archive, 'res/XY.xml')
            for path in ('res/missing.xml', 'res/empty.xml', 'res/duplicate.xml'):
                with self.assertRaises(RuntimeError):
                    unique_member(archive, path)


if __name__ == '__main__':
    unittest.main()
