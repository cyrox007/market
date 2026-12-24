"""Only a loopback MySQL CI fixture; no real messages, accounts or network targets."""
import concurrent.futures
import http.client
import http.cookiejar
import json
import os
import re
import subprocess
import time
import urllib.request
import uuid

assert os.environ.get('APP_ENV') == 'testing'
assert os.environ.get('DB_HOST') == '127.0.0.1' and os.environ.get('DB_DATABASE') == 'activity_audit_ci'
BASE = 'http://127.0.0.1:18766/api/v1/support'
jar = http.cookiejar.CookieJar()
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))

def req(path, data=None, csrf=None):
    headers = {'Accept': 'application/json'}
    if csrf: headers['X-Support-CSRF'] = csrf
    body = None if data is None else json.dumps(data).encode()
    if body is not None: headers['Content-Type'] = 'application/json'
    with opener.open(urllib.request.Request(BASE + path, data=body, headers=headers), timeout=12) as result:
        return json.load(result)

session = req('/session', {})
a,b = map(int,re.findall(r'\d+',session['challenge']['question']))
csrf=session['csrf']
conversation = req('/conversations', {'body':'Синтетическое обращение','nonce':str(uuid.uuid4()),'challenge_id':session['challenge']['id'],'answer':a+b}, csrf)['conversation']
id_=conversation['id']; endpoint=f'/conversations/{id_}/messages'
initial=req(endpoint)['data']; after=initial[-1]['id']

with concurrent.futures.ThreadPoolExecutor(max_workers=1) as pool:
    pending=pool.submit(req, endpoint+f'?after={after}&state=new&wait=5')
    time.sleep(0.7)
    assert not pending.done(), 'Long Poll не ожидал новых сообщений'
    # Независимое соединение должно сразу захватить ту же строку, пока HTTP ждёт.
    lock=subprocess.run(['php','-r', '''$pdo=new PDO("mysql:host=127.0.0.1;dbname=activity_audit_ci",getenv("DB_USERNAME"),getenv("DB_PASSWORD"));$pdo->beginTransaction();$q=$pdo->prepare("SELECT id FROM support_conversations WHERE id=? FOR UPDATE");$q->execute([$argv[1]]);$q->fetch();$pdo->commit();echo "ok";''', id_], capture_output=True,text=True,timeout=3,check=True)
    assert lock.stdout == 'ok'
    started=time.monotonic()
    second=req(endpoint,{'body':'Сообщение во время ожидания','nonce':str(uuid.uuid4())},csrf)['message']
    duration=time.monotonic()-started
    assert duration<4, f'Изменяющий запрос заблокирован Long Poll: {duration}'
    result=pending.result(timeout=7)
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
print('CUSTOMER_SUPPORT_LONG_POLL_PASS')
