#!/usr/bin/env python3
"""Exercise the actual Android app against the sealed HTTPS Laravel fixture."""
import hashlib,json,os,pathlib,re,struct,subprocess,time,xml.etree.ElementTree as ET
from navigation_geometry import check_navigation_geometry
PACKAGE='test.market.androidpilot'; SERIAL='emulator-5554'
ROOT=pathlib.Path(__file__).resolve().parents[2]
DIR=pathlib.Path(os.environ['MARKET_ANDROID_PILOT_FIXTURE_DIR']); OUT=pathlib.Path(os.environ['RUNNER_TEMP'])/'market-android-pilot-proof'
FIXTURE=json.loads((DIR/'fixture.json').read_text()); PASSWORD=os.environ['MARKET_ANDROID_PILOT_FIXTURE_PASSWORD']
assert DIR.name.startswith('market-android-pilot-') and re.fullmatch('[a-zA-Z0-9]{16,64}',PASSWORD) and os.environ['APP_ENV']=='testing'
OUT.mkdir(exist_ok=True)

def check(ok,msg):
    if not ok: raise RuntimeError(msg)

def adb(*args,binary=False,timeout=30):
    result=subprocess.run(['adb','-s',SERIAL,*map(str,args)],capture_output=True,timeout=timeout)
    # Never include input values, credential text, or response bodies in diagnostics.
    check(result.returncode==0,'ADB failed: '+str(args[:2])+' exit '+str(result.returncode))
    return result.stdout if binary else result.stdout.decode('utf-8',errors='replace')

def ui():
    adb('shell','uiautomator','dump','/sdcard/market-pilot-ui.xml')
    return ET.fromstring(adb('shell','cat','/sdcard/market-pilot-ui.xml'))

def nodes(tree): return [n for n in tree.iter('node') if n.get('package')==PACKAGE]
def texts(tree): return {value for n in nodes(tree) for value in (n.get('text',''),n.get('content-desc','')) if value}
def contains(values,label): return any(label==value or label in value for value in values)
def wait(required,forbidden=(),scroll=False):
    deadline=time.monotonic()+80; observed=set(); attempts=0
    while time.monotonic()<deadline:
        tree=ui();observed=texts(tree);attempts+=1
        if all(contains(observed,x) for x in required) and not any(contains(observed,x) for x in forbidden):return tree
        if scroll and attempts%3==0:adb('shell','input','swipe','520','1450','520','650','400')
        time.sleep(1)
    # Only names of expected checkpoints, never current text entered in login fields.
    raise RuntimeError('UI checkpoint unmet: '+str(required)+' expected_present='+str([contains(observed,x) for x in required])+' forbidden_present='+str([contains(observed,x) for x in forbidden]))

def select(tree,label,cls=None,prefix=False):
    def match(n):
        vals=(n.get('text',''),n.get('content-desc',''));return any(v.startswith(label) if prefix else v==label for v in vals)
    hits=[n for n in nodes(tree) if n.get('clickable')=='true' and n.get('enabled')=='true' and match(n) and (cls is None or n.get('class')==cls)]
    check(len(hits)==1,'Expected a unique active control '+label)
    m=re.fullmatch(r'\[(\d+),(\d+)\]\[(\d+),(\d+)\]',hits[0].get('bounds',''));check(m,'Invalid control bounds');x,y,z,w=map(int,m.groups());check(z>x and w>y,'Empty control');return (x+z)//2,(y+w)//2

def tap(label,cls=None,prefix=False):
    tree=wait([label]);x,y=select(tree,label,cls,prefix);adb('shell','input','tap',x,y)

def login(label):
    tap('Электронная почта','android.widget.EditText');adb('shell','input','text',f'android-pilot-{label.lower()}@example.test');tap('Пароль','android.widget.EditText');adb('shell','input','text',PASSWORD);ime=adb('shell','dumpsys','input_method');
    if 'mInputShown=true' in ime or 'mShowRequested=true' in ime: adb('shell','input','keyevent','4')
    tap('Войти')

def link(target):
    result=adb('shell','am','start','-W','-a','android.intent.action.VIEW','-d','market-pilot://'+target,'-p',PACKAGE)
    check('Status: ok' in result and PACKAGE in result,'Deep link did not resolve')

screens={}
def shot(name,*required,forbidden=(),scroll=False):
    tree=wait(required,forbidden,scroll);pid=adb('shell','pidof',PACKAGE).strip()
    focus=adb('shell','dumpsys','activity','activities');check(pid.isdigit() and any(PACKAGE+'/' in line for line in focus.splitlines() if 'topResumedActivity' in line or 'mResumedActivity' in line),'App not foreground')
    png=adb('exec-out','screencap','-p',binary=True);check(png.startswith(b'\x89PNG\r\n\x1a\n') and png[12:16]==b'IHDR','Invalid screenshot');width,height=struct.unpack('>II',png[16:24]);check(width>=600 and height>width,'Unexpected screen geometry')
    # On this Android emulator the transparent system navigation bar previously
    # covered the actual app tab targets. On every authenticated screen require
    # all three tabs above the bottom 16dp safety margin AND exercise them by tap.
    density=int(re.findall(r'(?:Override|Physical) density: (\d+)',adb('shell','wm','density'))[-1])
    check_navigation_geometry(nodes(tree),width,height,density)
    # Only capture after validated UI states, never while password is entered.
    (OUT/(name+'.png')).write_bytes(png);(OUT/(name+'.xml')).write_text(ET.tostring(tree,encoding='unicode'));screens[name]={'pid':int(pid),'sha256':hashlib.sha256(png).hexdigest(),'width':width,'height':height}
    print('ANDROID_PILOT_NATIVE_SCREEN_PASS',name,'pid='+pid,flush=True)

def fixture(mode):
    subprocess.run(['php','tests/Manual/AndroidPilotFixture.php',mode],cwd=ROOT/'services/backend',check=True,timeout=30)

check(adb('shell','getprop','ro.kernel.qemu').strip()=='1' and adb('shell','getprop','ro.product.cpu.abi').strip()=='x86_64' and adb('shell','getprop','ro.build.version.sdk').strip()=='36','Expected dedicated Android API36 emulator')
apk=OUT/'market-android-pilot-x86_64.apk';proof=json.loads((OUT/'apk-proof.json').read_text());check(hashlib.sha256(apk.read_bytes()).hexdigest()==proof['apk_sha256'] and apk.stat().st_size==proof['apk_bytes'],'APK proof identity mismatch')
check('Success' in adb('install',str(apk),timeout=120),'APK install failed')
adb('reverse','tcp:8765','tcp:8765');adb('shell','wm','size','1080x2340');adb('shell','wm','density','360');adb('shell','input','keyevent','82')
resolved=adb('shell','cmd','package','resolve-activity','--brief','--query-flags','0','-a','android.intent.action.MAIN','-c','android.intent.category.LAUNCHER','-p',PACKAGE)
components=[line.strip() for line in resolved.splitlines() if re.fullmatch(re.escape(PACKAGE)+r'/[A-Za-z0-9_.$]+',line.strip())];check(len(components)==1,'No synthetic launcher')
result=adb('shell','am','start','-W','-a','android.intent.action.MAIN','-c','android.intent.category.LAUNCHER','-n',components[0]);check('Status: ok' in result and PACKAGE in result,'Native launcher failed')
def background():
    pid=adb('shell','pidof',PACKAGE).strip();check(pid.isdigit(),'Expected active pilot process')
    adb('shell','input','keyevent','3')
    end=time.monotonic()+15
    while time.monotonic()<end:
        focus=adb('shell','dumpsys','activity','activities')
        if not any(PACKAGE+'/' in line for line in focus.splitlines() if 'topResumedActivity' in line or 'mResumedActivity' in line):
            time.sleep(1);return pid
        time.sleep(0.5)
    raise RuntimeError('Pilot did not enter background')

def foreground(pid):
    result=adb('shell','am','start','-W','-a','android.intent.action.MAIN','-c','android.intent.category.LAUNCHER','-n',components[0])
    check('Status: ok' in result and PACKAGE in result,'Pilot resume failed')
    check(adb('shell','pidof',PACKAGE).strip()==pid,'Pilot process replaced instead of resuming')

def me_probes(kind):
    marker=DIR/'resume-me-probes.log'
    return marker.read_text().splitlines().count(kind) if marker.exists() else 0

a,b=FIXTURE['A'],FIXTURE['B']
shot('01-login','Вход в личный кабинет','Электронная почта','Пароль')
link('orders/'+str(a['order_id']));shot('02-pending','После входа откроется запрошенный экран.')
login('A');shot('03-order-A',a['number'],'Ход заказа',forbidden=(b['number'],));shot('04-items-A',a['item_name'],scroll=True)
adb('shell','input','swipe','520','650','520','1600','450');adb('shell','input','swipe','520','650','520','1600','450')
# Resume the same actual process. The sealed fixture deliberately closes the
# /me TLS socket on every attempt, including a reused Android connection.
before=me_probes('attempt');pid=background();foreground(pid)
shot('04a-resume-A',a['number'],'Ход заказа',forbidden=(b['number'],))
check(me_probes('attempt')>before,'Foreground did not perform authenticated /me')
pid=background();fault=DIR/'resume-me-offline';offline_before=me_probes('offline');fault.write_text('1')
try:
    foreground(pid);shot('04b-resume-offline','Проверка сессии','Не удалось проверить соединение и сессию.',forbidden=(a['number'],a['item_name'],b['number'],'Покупатель A','Мои заказы'))
    check(me_probes('offline')>offline_before,'No actual authenticated /me transport failure')
finally:
    fault.unlink(missing_ok=True)
before=me_probes('attempt');tap('Повторить');shot('04c-resume-retry',a['number'],'Ход заказа',forbidden=(b['number'],))
check(me_probes('attempt')>before,'Retry did not revalidate /me')
print('ANDROID_PILOT_RESUME_OFFLINE_RECOVERY_PASS',flush=True)
adb('shell','input','swipe','520','650','520','1600','450');adb('shell','input','swipe','520','650','520','1600','450');tap('К списку заказов');shot('05-list-A','Мои заказы',a['number'],forbidden=(b['number'],))
link('orders/'+str(b['order_id']));shot('06-denied','Заказ недоступен.',forbidden=(b['number'],))
tap('Уведомления',prefix=True);shot('07-notifications',a['title'],'Отметить прочитанным');tap('Отметить прочитанным');shot('08-read','Отметить непрочитанным')
tap('Настройки');shot('09-settings','Письма о заказах','Выйти');tap('Письма о заказах','android.widget.Switch');tree=wait(['Письма о заказах']);switch=[n for n in nodes(tree) if n.get('class')=='android.widget.Switch' and n.get('content-desc')=='Письма о заказах'];check(len(switch)==1 and switch[0].get('checked')=='false','Preference switch did not change')
shot('10-preference-off','Письма о заказах');tap('Выйти');shot('11-logout','Вход в личный кабинет',forbidden=(a['number'],b['number']))
login('B');shot('12-list-B','Мои заказы',b['number'],forbidden=(a['number'],));tap('Заказ '+b['number']);shot('13-order-B',b['number'],forbidden=(a['number'],));pid=background();fixture('expire-b');before=me_probes('attempt');foreground(pid);shot('14-expired','Вход в личный кабинет','Сессия завершена. Войдите снова.',forbidden=(a['number'],b['number']))
check(me_probes('attempt')>before,'Remote revoke was not checked via /me after resume')
print('ANDROID_PILOT_RESUME_REMOTE_REVOCATION_PASS',flush=True)
link('unsupported');shot('15-invalid','Ссылка не относится к доступным экранам.');adb('shell','am','force-stop',PACKAGE);link('orders/'+str(a['order_id']));shot('16-cold','Вход в личный кабинет','После входа откроется запрошенный экран.',forbidden=(a['number'],b['number']))
check(screens['16-cold']['pid']!=screens['13-order-B']['pid'],'Cold app process was not replaced');fixture('verify');(OUT/'runtime-proof.json').write_text(json.dumps({'apk':proof,'screens':screens,'fixture':'actual isolated Laravel SQLite via app-private localhost TLS','scope':'no physical device, real user, checkout, push or production'},indent=2)+'\n');print('ANDROID_PILOT_NATIVE_END_TO_END_PASS',flush=True)
