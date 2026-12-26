"""Bounded real public HTTP send while only the synthetic optional MySQL ingress row is locked."""
import concurrent.futures
import http.cookiejar
import json
import os
import re
import select
import subprocess
import sys
import time
import urllib.request
import uuid

assert os.environ.get('APP_ENV') == 'testing'
assert os.environ.get('DB_HOST') == '127.0.0.1' and os.environ.get('DB_DATABASE') == 'activity_audit_ci'
fpm = '--fpm' in sys.argv
root = 'http://127.0.0.1:8002' if fpm else 'http://127.0.0.1:18766'
helper = 'tests/Manual/CustomerSupportIngressLock.php'


def probe(ids=()):
    return json.loads(subprocess.run(['php', helper, 'probe', *map(str, ids)], capture_output=True, check=True, timeout=4).stdout)


def send(client, path, data, csrf=None):
    headers = {'Accept': 'application/json', 'Content-Type': 'application/json'}
    if csrf:
        headers['X-Support-CSRF'] = csrf
    request = urllib.request.Request(root + '/api/v1/support' + path, data=json.dumps(data).encode(), headers=headers)
    with client.open(request, timeout=4) as result:
        return json.load(result)


def session():
    client = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    info = send(client, '/session', {})
    a, b = map(int, re.findall(r'\d+', info['challenge']['question']))
    params = {'body': 'Synthetic optional ingress lock fixture', 'nonce': str(uuid.uuid4()),
              'challenge_id': info['challenge']['id'], 'answer': a+b,
              'guest_contact': {'first_name':'Synthetic', 'email': 'support-ingress-' + uuid.uuid4().hex + '@example.test'}}
    return client, info['csrf'], params


def start(s):
    begin = time.monotonic()
    r = send(s[0], '/conversations', s[2], s[1]); elapsed = time.monotonic()-begin
    assert r['conversation']['id']
    return r['conversation']['id'], elapsed


# Prepare challenges before holding the unrelated optional admission row.
sessions = [session(), session()]
before = probe()['optional_jobs']
locker = subprocess.Popen(['php', helper, 'hold'], stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, text=True)
try:
    assert select.select([locker.stdout], [], [], 5)[0] and locker.stdout.readline().strip() == 'READY', 'synthetic lock not acquired'
    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
        futures = [pool.submit(start, s) for s in sessions]
        results = [f.result(timeout=4) for f in futures]
    ids = [r[0] for r in results]
    latencies = [r[1] for r in results]
    # The FPM response must arrive before the child can hit its 2s limit; CLI-server has no FPM flush.
    assert all(t < (1.9 if fpm else 3.8) for t in latencies), ('HTTP blocked on optional ingress', latencies)
    assert locker.poll() is None, 'fixture lock released early'
    if fpm:
        # Both FPM workers may briefly be finishing the child. They must become available while lock is still held.
        t = time.monotonic()
        with urllib.request.urlopen(root+'/up', timeout=4) as r:
            assert r.status == 200
        assert time.monotonic()-t < 3.8
    time.sleep(2.5)  # Hold through the hard deadline; a delayed enqueue after return is also forbidden.
    after = probe(ids)
    assert after == {'optional_jobs': before, 'observations': 0, 'messages': 2}, after
    print('PASS locked optional ingress; two messages committed, no extra job/observation; HTTP seconds', [round(t,3) for t in latencies])
    print('CUSTOMER_SUPPORT_INGRESS_FPM_PASS' if fpm else 'CUSTOMER_SUPPORT_INGRESS_HTTP_PASS')
finally:
    if locker.stdin:
        locker.stdin.close()
    try:
        assert locker.wait(timeout=5) == 0, 'synthetic lock cleanup failed'
    except subprocess.TimeoutExpired:
        locker.kill(); locker.wait(timeout=3)
        raise AssertionError('synthetic lock holder failed to exit')
