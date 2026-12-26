"""Only a loopback MySQL CI fixture; no real messages, accounts or network targets."""
import concurrent.futures
import http.client
import http.cookiejar
import json
import os
import re
import subprocess
import sys
import time
import urllib.request
import urllib.error
import uuid

assert os.environ.get('APP_ENV') == 'testing'
assert os.environ.get('DB_HOST') == '127.0.0.1' and os.environ.get('DB_DATABASE') == 'activity_audit_ci'
ROOT = 'http://127.0.0.1:18766'
BASE = ROOT + '/api/v1/support'
f02_only = '--f02-only' in sys.argv
if not f02_only:
    with open(os.environ['SUPPORT_CHAT_HTTP_FIXTURE']) as fixture_file:
        fixture = json.load(fixture_file)
jar = http.cookiejar.CookieJar()
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))

def req(path, data=None, csrf=None, client=None):
    headers = {'Accept': 'application/json'}
    if csrf: headers['X-Support-CSRF'] = csrf
    body = None if data is None else json.dumps(data).encode()
    if body is not None: headers['Content-Type'] = 'application/json'
    with (client or opener).open(urllib.request.Request(BASE + path, data=body, headers=headers), timeout=18) as result:
        return json.load(result)

session = req('/session', {})
a,b = map(int,re.findall(r'\d+',session['challenge']['question']))
csrf=session['csrf']
conversation = req('/conversations', {'body':'Синтетическое обращение','nonce':str(uuid.uuid4()),'challenge_id':session['challenge']['id'],'answer':a+b,'guest_contact':{'first_name':'Тестовый гость','email':'support-http-first@example.test'}}, csrf)['conversation']
id_=conversation['id']; endpoint=f'/conversations/{id_}/messages'
initial=req(endpoint)['data']; after=initial[-1]['id']
# Отдельная сессия для нормальной конкуренции, не генератор нагрузки.
other_opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
other_session = req('/session', {}, client=other_opener)
x,y = map(int,re.findall(r'\d+',other_session['challenge']['question']))
other_conversation = req('/conversations', {'body':'Второе синтетическое обращение','nonce':str(uuid.uuid4()),'challenge_id':other_session['challenge']['id'],'answer':x+y,'guest_contact':{'first_name':'Второй гость','email':'support-http-second@example.test'}}, other_session['csrf'], other_opener)['conversation']
other_endpoint = f"/conversations/{other_conversation['id']}/messages"
other_after = req(other_endpoint, client=other_opener)['data'][-1]['id']
def check_shadow_http():
    # Два обычных HTTP сообщения независимых синтетических сессий; worker не запущен.
    # Наблюдение не может выполняться внутри HTTP, а повторное задание коалесцируется.
    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
        begin=time.monotonic()
        left=pool.submit(req, endpoint, {'body':'Уточнение доставки','nonce':str(uuid.uuid4())}, csrf)
        right=pool.submit(req, other_endpoint, {'body':'Уточнение заказа','nonce':str(uuid.uuid4())}, other_session['csrf'], other_opener)
        assert left.result(timeout=4)['message']['id'] and right.result(timeout=4)['message']['id']
        assert time.monotonic()-begin<4
    # Ingress now runs after response; allow only its bounded 2s process plus 0.5s polling margin.
    deadline=time.monotonic()+2.5
    while True:
        probe=subprocess.run(['php','-r', r"""$pdo=new PDO('mysql:host=127.0.0.1;dbname=activity_audit_ci',getenv('DB_USERNAME'),getenv('DB_PASSWORD'));$q=$pdo->prepare('SELECT COUNT(*) FROM support_behavior_observations WHERE conversation_id IN (?,?)');$q->execute([$argv[1],$argv[2]]);$snapshots=(int)$q->fetchColumn();$q=$pdo->prepare("SELECT COUNT(*) FROM jobs WHERE JSON_UNQUOTE(JSON_EXTRACT(payload,'$.displayName')) = ?");$q->execute([App\Jobs\ObserveSupportBehavior::class]);echo $snapshots.':'.$q->fetchColumn();""", id_, other_conversation['id']], capture_output=True,text=True,timeout=max(0.05,deadline-time.monotonic()),check=True)
        snapshots,jobs=map(int,probe.stdout.split(':'))
        assert snapshots==0 and jobs<=2, ('Unexpected optional observation/duplicate queue',probe.stdout)
        if probe.stdout=='0:2' or time.monotonic()>=deadline: break
        time.sleep(0.05)
    assert probe.stdout == '0:2', ('Only two optional pending observations, no HTTP observation',probe.stdout)
    print('PASS two independent HTTP sends; optional observation deferred/coalesced')

if f02_only:
    check_shadow_http()
    print('CUSTOMER_SUPPORT_F02_HTTP_PASS')
    sys.exit(0)

admin_opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
with admin_opener.open(urllib.request.Request(ROOT+'/api/v1/auth/login', data=json.dumps({'email':fixture['admin_email'],'password':fixture['admin_password']}).encode(), headers={'Content-Type':'application/json','Accept':'application/json'}), timeout=5) as response:
    assert response.status == 200 and json.load(response)['user']['email'] == fixture['admin_email']

with concurrent.futures.ThreadPoolExecutor(max_workers=1) as pool:
    pending=pool.submit(req, endpoint+f'?after={after}&state=new&wait=15')
    time.sleep(0.7)
    assert not pending.done(), 'Long Poll не ожидал новых сообщений'
    start=time.monotonic()
    same=req(endpoint+f'?after={after}&state=new&wait=15')
    distinct=req(other_endpoint+f'?after={other_after}&state=new&wait=15', client=other_opener)
    assert same['poll_after_ms'] == distinct['poll_after_ms'] == 5000
    assert time.monotonic()-start < 3 and not pending.done(), 'Короткий опрос не должен занимать второй wait slot'
    # Контроль обычных входов витрины/оформления и админки во время единственного ожидающего worker.
    for path in ['/api/v1/products?limit=1','/api/v1/cart','/api/v1/payment-methods','/office/login']:
        start=time.monotonic()
        try:
            with opener.open(ROOT+path, timeout=4) as response:
                assert response.status == 200 and time.monotonic()-start < 4, path
                print('PASS ordinary GET',path,'status',response.status,flush=True)
        except urllib.error.HTTPError as error:
            print('FAIL ordinary GET',path,'status',error.code,flush=True)
            raise
    print('PASS bounded admission and ordinary catalog/cart/payment/admin reads')
    checkout_start=time.monotonic()
    checkout_request=urllib.request.Request(ROOT+'/api/v1/orders', data=json.dumps(fixture['checkout']).encode(),headers={'Content-Type':'application/json','Accept':'application/json','Idempotency-Key':'support-http-'+str(uuid.uuid4())})
    with other_opener.open(checkout_request, timeout=5) as reply:
        assert reply.status == 201
        order=json.load(reply)['order']
        assert order['id'] and order['number']
    checkout_seconds=time.monotonic()-checkout_start
    admin_start=time.monotonic()
    with admin_opener.open(ROOT+'/office/orders/'+str(order['id'])+'/edit',timeout=5) as response:
        assert response.status == 200 and '/office/orders/' in response.url and str(order['number']) in response.read().decode('utf-8','replace')
    assert not pending.done(), 'Контрольные операции должны выполняться во время ожидания'
    print('PASS synthetic checkout write and authorized order read during wait',round(checkout_seconds,3),round(time.monotonic()-admin_start,3))
    # Независимое соединение должно сразу захватить ту же строку, пока HTTP ждёт.
    lock=subprocess.run(['php','-r', '''$pdo=new PDO("mysql:host=127.0.0.1;dbname=activity_audit_ci",getenv("DB_USERNAME"),getenv("DB_PASSWORD"));$pdo->beginTransaction();$q=$pdo->prepare("SELECT id FROM support_conversations WHERE id=? FOR UPDATE");$q->execute([$argv[1]]);$q->fetch();$pdo->commit();echo "ok";''', id_], capture_output=True,text=True,timeout=3,check=True)
    assert lock.stdout == 'ok'
    started=time.monotonic()
    second=req(endpoint,{'body':'Сообщение во время ожидания','nonce':str(uuid.uuid4())},csrf)['message']
    duration=time.monotonic()-started
    assert duration<4, f'Изменяющий запрос заблокирован Long Poll: {duration}'
    result=pending.result(timeout=18)
    assert [row['id'] for row in result['data']] == [second['id']]
    print('PASS Long Poll concurrent write, lock probe and exact cursor', round(duration,3))

# У клиента оборвалось ожидание. Новый HTTP с тем же cursor получает только новое сообщение.
conn=http.client.HTTPConnection('127.0.0.1',18766,timeout=4)
cookies='; '.join(f'{cookie.name}={cookie.value}' for cookie in jar)
conn.request('GET', f'/api/v1/support{endpoint}?after={second["id"]}&state=new&wait=3',headers={'Cookie':cookies,'Accept':'application/json'})
time.sleep(.3); conn.close()
third=req(endpoint,{'body':'Сообщение после обрыва','nonce':str(uuid.uuid4())},csrf)['message']
result=req(endpoint+f'?after={second["id"]}&state=new&wait=0')
assert [row['id'] for row in result['data']] == [third['id']]
assert req(endpoint+f'?after={third["id"]}&state=new&wait=0')['data'] == []
# После завершения/обрыва первого ожидания место вновь доступно другой сессии.
time.sleep(1)
start=time.monotonic()
released=req(other_endpoint+f'?after={other_after}&state=new&wait=1', client=other_opener)
assert 'poll_after_ms' not in released and time.monotonic()-start >= 0.8
print('PASS wait admission released')
check_shadow_http()
print('CUSTOMER_SUPPORT_LONG_POLL_PASS')
