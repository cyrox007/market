#!/usr/bin/env python3
"""Verify a real x86_64 release-variant APK, then exercise only its synthetic UI."""
import argparse
import hashlib
import importlib.util
import json
from pathlib import Path
import re
import struct
import subprocess
import time
import xml.etree.ElementTree as ET
import zipfile

ROOT = Path(__file__).resolve().parents[1]
BASE = ROOT / 'prototypes/mobile-market/scripts/verify-android-proof.py'
spec = importlib.util.spec_from_file_location('android_proof', BASE)
base = importlib.util.module_from_spec(spec)
spec.loader.exec_module(base)
PACKAGE = base.PACKAGE
LIBS = tuple(f'lib/x86_64/{name}.so' for name in ('libhermesvm', 'libreactnative'))
SERIAL = 'emulator-5554'


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def native_bundle(archive):
    names = archive.namelist()
    native = [name for name in names if name.startswith('lib/') and name.endswith('.so')]
    require(native and all(name.startswith('lib/x86_64/') for name in native), 'APK includes wrong ABI')
    require(names.count('classes.dex') == 1 and archive.getinfo('classes.dex').file_size > 0, 'No DEX')
    for name in LIBS:
        require(names.count(name) == 1 and archive.getinfo(name).file_size > 64, f'Missing {name}')
        with archive.open(name) as stream:
            header = stream.read(64)
        require(header[:7] == b'\x7fELF\x02\x01\x01' and header[16:20] == b'\x03\x00\x3e\x00', f'Not x86_64 ELF: {name}')
    bundle = archive.read('assets/index.android.bundle')
    require(len(bundle) > 1024 and bundle.startswith(base.MAGIC) and int.from_bytes(bundle[8:12], 'little') == base.HBC_VERSION, 'Wrong embedded Hermes')
    return bundle


def verify(apk, sdk, out):
    base.verify_prebuild()
    apk = apk.resolve()
    tools = sdk / 'build-tools/37.0.0'
    command = base.command
    badging = command(str(tools/'aapt'), 'dump', 'badging', str(apk))
    require(re.search(r"^package: name='test\.market\.nativeprototype'", badging, re.M), 'Wrong package')
    require("sdkVersion:'24'" in badging and "targetSdkVersion:'36'" in badging and "native-code: 'x86_64'" in badging, 'Wrong SDK/ABI contract')
    permissions = command(str(tools/'aapt'), 'dump', 'permissions', str(apk))
    require(all(p not in permissions for p in base.FORBIDDEN), 'APK permits network or push')
    manifest = command(str(tools/'aapt'), 'dump', 'xmltree', str(apk), 'AndroidManifest.xml')
    require('market-prototype' in manifest, 'Missing test scheme')
    signer = command(str(tools/'apksigner'), 'verify', '--print-certs', str(apk))
    cert = subprocess.check_output(['keytool', '-exportcert', '-alias', 'androiddebugkey', '-keystore', str(base.ROOT/'android/app/debug.keystore'), '-storepass', 'android'])
    cert_sha = hashlib.sha256(cert).hexdigest()
    base.verify_debug_cert(signer, cert_sha)
    with zipfile.ZipFile(apk) as archive:
        bundle = native_bundle(archive)
    out.mkdir(parents=True, exist_ok=True)
    target = out / 'market-native-synthetic-x86_64.apk'
    target.write_bytes(apk.read_bytes())
    report = {'source_tree': command('git', 'rev-parse', 'HEAD^{tree}').strip(), 'source_commit': command('git','rev-parse','HEAD').strip(), 'apk_sha256': base.digest_file(target), 'apk_bytes': target.stat().st_size, 'abi':'x86_64', 'native_libraries':LIBS, 'hermes_coordinate':base.HERMES_COORDINATE, 'embedded_hermes_sha256':hashlib.sha256(bundle).hexdigest(), 'embedded_hermes_version':base.HBC_VERSION, 'debug_cert_sha256':cert_sha, 'blocked_permissions':base.FORBIDDEN}
    (out/'apk-proof.json').write_text(json.dumps(report,indent=2)+'\n')
    print('MARKET_ANDROID_X86_64_APK_PASS', report, flush=True)


def adb(*args, binary=False, timeout=30):
    result = subprocess.run(['adb','-s',SERIAL,*map(str,args)], capture_output=True, timeout=timeout)
    require(result.returncode == 0, f'ADB {args[:4]} exit {result.returncode}: {result.stdout[-1500:]!r} {result.stderr[-1500:]!r}')
    return result.stdout if binary else result.stdout.decode('utf-8',errors='replace')


def ui():
    adb('shell','uiautomator','dump','/sdcard/market-smoke.xml')
    return ET.fromstring(adb('shell','cat','/sdcard/market-smoke.xml'))


def text_nodes(tree):
    return {value for node in tree.iter('node') if node.get('package') == PACKAGE for value in (node.get('text',''), node.get('content-desc','')) if value}


def center(tree, label):
    nodes = [node for node in tree.iter('node') if node.get('package') == PACKAGE and node.get('enabled') == 'true' and node.get('clickable') == 'true' and label in (node.get('text'),node.get('content-desc'))]
    require(len(nodes) == 1, f'Expected unique clickable app element {label}')
    coords = re.fullmatch(r'\[(\d+),(\d+)\]\[(\d+),(\d+)\]',nodes[0].get('bounds',''))
    require(coords is not None, 'Invalid UI bounds')
    x,y,z,w = map(int,coords.groups())
    require(z>x and w>y,'Empty UI bounds')
    return (x+z)//2,(y+w)//2


def wait_ui(required, forbidden=(), timeout=70):
    deadline = time.monotonic()+timeout
    observed = set()
    while time.monotonic()<deadline:
        tree = ui()
        observed = text_nodes(tree)
        if set(required)<=observed and not set(forbidden)&observed:
            return tree
        time.sleep(2)
    raise RuntimeError(f'Native UI state missing; expected {required}; observed {sorted(observed)}')


def checkpoint(out,name,required,forbidden=()):
    tree = wait_ui(required, forbidden)
    pid=adb('shell','pidof',PACKAGE).strip()
    focus=adb('shell','dumpsys','activity','activities')
    require(pid.isdigit() and any(PACKAGE+'/' in line for line in focus.splitlines() if 'topResumedActivity' in line or 'mResumedActivity' in line), 'App not foreground')
    data=adb('exec-out','screencap','-p',binary=True)
    require(data.startswith(b'\x89PNG\r\n\x1a\n') and data[12:16]==b'IHDR','Invalid screenshot')
    width,height=struct.unpack('>II',data[16:24])
    require(width>=600 and height>width,'Unexpected display geometry')
    (out/f'{name}.png').write_bytes(data)
    (out/f'{name}.xml').write_text(ET.tostring(tree,encoding='unicode'))
    result={'pid':int(pid),'width':width,'height':height,'sha256':hashlib.sha256(data).hexdigest(),'ui':sorted(text_nodes(tree))}
    print('MARKET_ANDROID_SCREEN_PASS',name,result,flush=True)
    return result


def tap(label):
    tree=wait_ui([label]); x,y=center(tree,label)
    adb('shell','input','tap',x,y)


def link(path):
    result=adb('shell','am','start','-W','-a','android.intent.action.VIEW','-d','market-prototype://'+path,'-p',PACKAGE)
    require('Status: ok' in result and PACKAGE in result,'Test-only deep link did not resolve')


def launcher_component(output):
    # Launcher filters need not declare DEFAULT; query installed PackageManager
    # for the actual launcher entry before sending its explicit MAIN intent.
    components = [line.strip() for line in output.splitlines() if re.fullmatch(re.escape(PACKAGE) + r'/[A-Za-z0-9_.$]+', line.strip())]
    require(len(components) == 1, 'Expected exactly one installed synthetic launcher component')
    return components[0]


def smoke(out):
    apk=out/'market-native-synthetic-x86_64.apk'
    proof=json.loads((out/'apk-proof.json').read_text())
    require(base.digest_file(apk)==proof['apk_sha256'],'APK digest changed')
    require(adb('shell','getprop','ro.kernel.qemu').strip()=='1' and adb('shell','getprop','ro.product.cpu.abi').strip()=='x86_64' and adb('shell','getprop','ro.build.version.sdk').strip()=='36','Not the requested API36 x86 emulator')
    require('Success' in adb('install',str(apk),timeout=120),'APK install failed')
    installed=adb('shell','pm','path',PACKAGE)
    require(installed.startswith('package:'),'APK not installed')
    adb('shell','wm','size','1080x2340'); adb('shell','wm','density','360')
    adb('shell','input','keyevent','82')
    print('MARKET_ANDROID_INSTALL_PASS', installed.strip(), flush=True)
    component=launcher_component(adb('shell','cmd','package','resolve-activity','--brief','--query-flags','0','-a','android.intent.action.MAIN','-c','android.intent.category.LAUNCHER','-p',PACKAGE))
    print('MARKET_ANDROID_LAUNCHER_COMPONENT', component, flush=True)
    result=adb('shell','am','start','-W','-a','android.intent.action.MAIN','-c','android.intent.category.LAUNCHER','-n',component)
    require('Status: ok' in result and PACKAGE in result,'Launcher did not resolve')
    screens={}
    def shot(name,*required,forbidden=()):
        screens[name]=checkpoint(out,name,required,forbidden)
    shot('01-initial','Тестовый вход','Войти как покупатель A','Войти как покупатель B')
    link('orders/101'); shot('02-warm-link','После тестового входа проверим право на экран.')
    tap('Войти как покупатель A'); shot('03-own-order','DEMO-101','Тестовый покупатель A')
    tap('Проверить недоступный заказ'); shot('04-denied','Экран недоступен для текущего тестового аккаунта.',forbidden=('DEMO-101','DEMO-202'))
    tap('Выйти'); shot('05-logout','Тестовый вход','Локальный сеанс и данные очищены.',forbidden=('DEMO-101',))
    tap('Войти как покупатель B'); shot('06-switch','Тестовый покупатель B',forbidden=('DEMO-101',))
    link('orders/202'); shot('07-own-order-B','DEMO-202',forbidden=('DEMO-101',))
    tap('Выйти'); shot('08-logout-B','Тестовый вход',forbidden=('DEMO-202',))
    link('unsupported'); shot('09-invalid','Ссылка не относится к разрешённым тестовым экранам.')
    adb('shell','am','force-stop',PACKAGE); link('orders/101'); shot('10-cold-link','После тестового входа проверим право на экран.')
    (out/'runtime-proof.json').write_text(json.dumps({'apk':proof,'emulator_api':36,'screens':screens,'scope':'synthetic Android emulator only; no physical device, real network, auth or push'},ensure_ascii=False,indent=2)+'\n')
    print('MARKET_ANDROID_EMULATOR_RUNTIME_PASS',flush=True)


def main():
    parser=argparse.ArgumentParser(); parser.add_argument('mode',choices=['verify','smoke']); parser.add_argument('--apk',type=Path); parser.add_argument('--sdk',type=Path); parser.add_argument('--output',type=Path,required=True)
    args=parser.parse_args()
    if args.mode=='verify': verify(args.apk,args.sdk,args.output)
    else: smoke(args.output)

if __name__=='__main__': main()
