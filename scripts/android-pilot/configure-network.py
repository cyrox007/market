#!/usr/bin/env python3
"""Configure only generated Android pilot manifest with an app-private, disposable test CA."""
import argparse
import pathlib
import shutil
import xml.etree.ElementTree as ET
p=argparse.ArgumentParser();p.add_argument('--android',type=pathlib.Path,required=True);p.add_argument('--certificate',type=pathlib.Path,required=True);a=p.parse_args()
root=a.android.resolve();assert root.name=='android' and "applicationId 'test.market.androidpilot'" in (root/'app/build.gradle').read_text()
cert=a.certificate.resolve();assert cert.name=='ca.pem' and cert.parent.name.startswith('market-android-pilot-') and cert.is_file()
base=root/'app/src/main';manifest=base/'AndroidManifest.xml';ANDROID='{http://schemas.android.com/apk/res/android}';TOOLS='{http://schemas.android.com/tools}'
ET.register_namespace('android',ANDROID[1:-1]);ET.register_namespace('tools',TOOLS[1:-1]);tree=ET.parse(manifest);app=tree.getroot().find('application');assert app is not None and app.get(ANDROID+'allowBackup')=='false';assert app.get(ANDROID+'networkSecurityConfig') is None
app.set(ANDROID+'networkSecurityConfig','@xml/market_pilot_network');app.set(ANDROID+'usesCleartextTraffic','false');tree.write(manifest,encoding='unicode')
(base/'res/xml').mkdir(parents=True,exist_ok=True);(base/'res/raw').mkdir(parents=True,exist_ok=True)
(base/'res/xml/market_pilot_network.xml').write_text('<network-security-config><base-config cleartextTrafficPermitted="false"><trust-anchors><certificates src="@raw/market_pilot_ca" /></trust-anchors></base-config></network-security-config>\n');shutil.copyfile(cert,base/'res/raw/market_pilot_ca.pem')
print('ANDROID_PILOT_APP_PRIVATE_CA_CONFIGURED')
