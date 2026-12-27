import io
import unittest
import zipfile
import xml.etree.ElementTree as ET
from mobile_android_runtime import native_bundle, center, text_nodes, launcher_component, LIBS, PACKAGE, base

class ProofTests(unittest.TestCase):
    def test_native_payload(self):
        for variant in ('valid','arm','missing'):
            stream=io.BytesIO()
            with zipfile.ZipFile(stream,'w') as archive:
                archive.writestr('classes.dex',b'dex')
                archive.writestr('assets/index.android.bundle',base.MAGIC+base.HBC_VERSION.to_bytes(4,'little')+b'x'*1100)
                for name in LIBS[:1] if variant=='missing' else LIBS:
                    header=bytearray(80); header[:7]=b'\x7fELF\x02\x01\x01'; header[16:20]=b'\x03\x00\x3e\x00' if variant!='arm' else b'\x03\x00\xb7\x00'; archive.writestr(name,bytes(header))
            with zipfile.ZipFile(stream) as archive:
                if variant=='valid': self.assertTrue(native_bundle(archive).startswith(base.MAGIC))
                else:
                    with self.assertRaises(RuntimeError): native_bundle(archive)
    def test_ui_only_unique_clickable_app(self):
        tree=ET.fromstring(f'<hierarchy><node package="{PACKAGE}" text="" content-desc="Выйти" clickable="true" enabled="true" bounds="[10,20][30,40]"/><node package="other" text="Войти" clickable="true" enabled="true" bounds="[0,0][80,90]"/></hierarchy>')
        self.assertEqual(center(tree,'Выйти'),(20,30)); self.assertEqual(text_nodes(tree),{'Выйти'})
        with self.assertRaises(RuntimeError): center(tree,'Войти')

    def test_launcher_resolution(self):
        component=PACKAGE+'/.MainActivity'
        self.assertEqual(launcher_component('priority=0 preferredOrder=0 isDefault=false\n'+component+'\n'),component)
        for wrong in ('No activity found', 'other/.MainActivity', component+'\n'+component):
            with self.assertRaises(RuntimeError): launcher_component(wrong)
