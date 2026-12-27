#!/usr/bin/env python3
"""Fail-closed proof of dedicated x86_64 pilot APK, pinned Hermes and app-local TLS CA."""
import argparse,hashlib,json,pathlib,re,shutil,subprocess,zipfile
from apk_resources import file_resource,reference,network_ca_reference,unique_member
p=argparse.ArgumentParser();p.add_argument('--apk',type=pathlib.Path,required=True);p.add_argument('--sdk',type=pathlib.Path,required=True);p.add_argument('--key',type=pathlib.Path,required=True);p.add_argument('--certificate',type=pathlib.Path,required=True);p.add_argument('--output',type=pathlib.Path,required=True);args=p.parse_args()
commands=args.sdk/'build-tools/37.0.0';APK=args.apk.resolve()
def run(*args):return subprocess.check_output([str(x) for x in args],text=True,stderr=subprocess.STDOUT)
def require(ok,message):
    if not ok: raise RuntimeError(message)
badging=run(commands/'aapt','dump','badging',APK)
require(re.search(r"^package: name='test\.market\.androidpilot'",badging,re.M) and "sdkVersion:'24'" in badging and "targetSdkVersion:'36'" in badging and "native-code: 'x86_64'" in badging,'Wrong native app identity/SDK/ABI')
perm=run(commands/'aapt','dump','permissions',APK)
blocked=('POST_NOTIFICATIONS','SYSTEM_ALERT_WINDOW','READ_EXTERNAL_STORAGE','WRITE_EXTERNAL_STORAGE','VIBRATE')
require('android.permission.INTERNET' in perm and all('android.permission.'+name not in perm for name in blocked),'Unexpected pilot permissions')
manifest=run(commands/'aapt','dump','xmltree',APK,'AndroidManifest.xml')
print('APK manifest pilot security:', [line.strip() for line in manifest.splitlines() if 'market-pilot' in line or 'networkSecurityConfig' in line or 'usesCleartextTraffic' in line],flush=True)
require('market-pilot' in manifest and 'networkSecurityConfig' in manifest and re.search(r'usesCleartextTraffic.*0x0\s*$',manifest,re.M),'TLS network config missing')
# AGP can shorten ZIP resource paths; resolve actual compiled references with aapt2.
resource_table=run(commands/'aapt2','dump','resources',APK)
print('APK pilot named resources:',[line.strip() for line in resource_table.splitlines() if 'resource ' in line and ('xml/market_pilot_network' in line or 'raw/market_pilot_ca' in line)],flush=True)
xml_id=reference(manifest,'android:networkSecurityConfig')
xml_path=file_resource(resource_table,xml_id,'xml/market_pilot_network','XML')
with zipfile.ZipFile(APK) as archive: unique_member(archive,xml_path)
print('APK pilot network resource:',xml_id,xml_path,flush=True)
xml=run(commands/'aapt','dump','xmltree',APK,xml_path)
ca_id=network_ca_reference(xml)
ca_path=file_resource(resource_table,ca_id,'raw/market_pilot_ca',None)
print('APK pilot CA resource:',ca_id,ca_path,flush=True)
signer=run(commands/'apksigner','verify','--print-certs',APK)
expected=hashlib.sha256(subprocess.check_output(['keytool','-exportcert','-alias','androiddebugkey','-keystore',str(args.key.resolve()),'-storepass','android'])).hexdigest()
certs=[line for line in signer.splitlines() if 'Signer' in line and 'certificate SHA-256 digest:' in line and not line.startswith('Source Stamp Signer ')]
require(len(certs)==1 and re.search(r'certificate SHA-256 digest:\s*'+expected+r'$',certs[0]),'Unexpected APK signing cert')
with zipfile.ZipFile(APK) as archive:
    names=archive.namelist();require('classes.dex' in names and archive.getinfo('classes.dex').file_size>0,'Missing DEX')
    unique_member(archive,ca_path)
    require(archive.read(ca_path)==args.certificate.read_bytes(),'Wrong embedded test CA')
    for lib in ('libhermesvm.so','libreactnative.so'):
        name='lib/x86_64/'+lib;require(names.count(name)==1,'Missing '+lib)
        with archive.open(name) as f:header=f.read(64)
        require(header[:7]==b'\x7fELF\x02\x01\x01' and header[16:20]==b'\x03\x00\x3e\x00','Wrong native library ABI')
    hbc=archive.read('assets/index.android.bundle');require(len(hbc)>1024 and hbc[:8]==bytes.fromhex('c61fbc03c103191f') and int.from_bytes(hbc[8:12],'little')==99,'Missing pinned Hermes')
args.output.mkdir(parents=True,exist_ok=True);target=args.output/'market-android-pilot-x86_64.apk';shutil.copyfile(APK,target)
report={'git_commit':run('git','rev-parse','HEAD').strip(),'git_tree':run('git','rev-parse','HEAD^{tree}').strip(),'package':'test.market.androidpilot','abi':'x86_64','apk_bytes':target.stat().st_size,'apk_sha256':hashlib.sha256(target.read_bytes()).hexdigest(),'hermes_sha256':hashlib.sha256(hbc).hexdigest(),'hermes_version':99,'debug_certificate_sha256':expected,'private_fixture_ca_sha256':hashlib.sha256(args.certificate.read_bytes()).hexdigest(),'blocked_permissions':blocked,'cleartext':False}
(args.output/'apk-proof.json').write_text(json.dumps(report,indent=2)+'\n');print('ANDROID_PILOT_NATIVE_APK_PASS',json.dumps(report),flush=True)
