"""Bounded real public HTTP send while only the synthetic optional MySQL ingress row is locked."""
import concurrent.futures
import contextlib
import http.cookiejar
import json
import os
import re
import select
import subprocess
import sys
import tempfile
import threading
import time
import urllib.request
import uuid

assert os.environ.get('APP_ENV') == 'testing'
assert os.environ.get('DB_HOST') == '127.0.0.1' and os.environ.get('DB_DATABASE') == 'activity_audit_ci'
fpm = '--fpm' in sys.argv
helper = 'tests/Manual/CustomerSupportIngressLock.php'


def probe(ids=()):
    return json.loads(subprocess.run(['php', helper, 'probe', *map(str, ids)], capture_output=True, check=True, timeout=4).stdout)


def send(client, root, path, data, csrf=None, worker=None):
    headers = {'Accept': 'application/json', 'Content-Type': 'application/json'}
    if csrf:
        headers['X-Support-CSRF'] = csrf
    request = urllib.request.Request(root + '/api/v1/support' + path, data=json.dumps(data).encode(), headers=headers)
    with client.open(request, timeout=4) as result:
        if worker is not None:
            assert result.headers.get('X-Support-Fixture-Worker') == str(worker), 'wrong isolated CLI worker'
        return json.load(result)


def session(root, worker=None):
    client = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    info = send(client, root, '/session', {}, worker=worker)
    a, b = map(int, re.findall(r'\d+', info['challenge']['question']))
    params = {'body': 'Synthetic optional ingress lock fixture', 'nonce': str(uuid.uuid4()),
              'challenge_id': info['challenge']['id'], 'answer': a+b,
              'guest_contact': {'first_name':'Synthetic', 'email': 'support-ingress-' + uuid.uuid4().hex + '@example.test'}}
    return client, root, info['csrf'], params, worker


def start(s, barrier=None):
    if barrier is not None:
        barrier.wait(timeout=4)
    begin = time.monotonic()
    r = send(s[0], s[1], '/conversations', s[3], s[2], s[4]); elapsed = time.monotonic()-begin
    assert r['conversation']['id']
    return r['conversation']['id'], elapsed


@contextlib.contextmanager
def cli_worker(port):
    # The built-in PHP worker pool can assign two accepted sockets to one PID.
    # Isolate the two CLI requests in separate processes while keeping the same database/cache.
    root = f'http://127.0.0.1:{port}'
    env = dict(os.environ, APP_URL=root, SUPPORT_INGRESS_CLI_FIXTURE='true')
    env.pop('PHP_CLI_SERVER_WORKERS', None)
    with tempfile.TemporaryFile(mode='w+b') as log:
        process = subprocess.Popen(['php', '-d', 'variables_order=GPCS', '-S', f'127.0.0.1:{port}',
                                    '-t', 'public', 'tests/Manual/CustomerSupportHttpRouter.php'],
                                   env=env, stdout=log, stderr=log)
        try:
            deadline = time.monotonic()+5
            while True:
                assert process.poll() is None, 'isolated CLI worker exited before ready'
                try:
                    with urllib.request.urlopen(root+'/up', timeout=0.5) as response:
                        assert response.status == 200 and response.headers.get('X-Support-Fixture-Worker') == str(process.pid)
                        break
                except OSError:
                    assert time.monotonic() < deadline, 'isolated CLI worker not ready'
                    time.sleep(0.05)
            yield root, process.pid
        finally:
            # Stop only the exact child process that this fixture started.
            if process.poll() is None:
                process.terminate()
                try:
                    process.wait(timeout=3)
                except subprocess.TimeoutExpired:
                    process.kill(); process.wait(timeout=3)
                    raise AssertionError('isolated CLI worker failed to stop')
            log.seek(0)
            for line in log.read().decode(errors='replace').splitlines():
                if 'SUPPORT_INGRESS_FIXTURE result=' in line:
                    print(line.split('SUPPORT_INGRESS_FIXTURE result=',1)[1])


def run(targets):
    # Prepare challenges before holding the unrelated optional admission row.
    sessions = [session(*target) for target in targets]
    before = probe()['optional_jobs']
    locker = subprocess.Popen(['php', helper, 'hold'], stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, text=True)
    try:
        assert select.select([locker.stdout], [], [], 5)[0] and locker.stdout.readline().strip() == 'READY', 'synthetic lock not acquired'
        barrier = threading.Barrier(2)
        with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
            futures = [pool.submit(start, s, barrier) for s in sessions]
            results = [f.result(timeout=4) for f in futures]
        ids = [r[0] for r in results]
        latencies = [r[1] for r in results]
        # FPM flushes before the child hits its 2s limit; CLI-server has no FPM flush.
        assert all(t < (1.9 if fpm else 3.8) for t in latencies), ('HTTP blocked on optional ingress', latencies)
        assert locker.poll() is None, 'fixture lock released early'
        if fpm:
            t = time.monotonic()
            with urllib.request.urlopen(targets[0][0]+'/up', timeout=4) as r:
                assert r.status == 200
            assert time.monotonic()-t < 3.8
        time.sleep(2.5)  # Hold through the hard deadline; a delayed enqueue after return is also forbidden.
        after = probe(ids)
        assert after == {'optional_jobs': before, 'observations': 0, 'messages': 2}, after
        print('PASS locked optional ingress; two messages committed, no extra job/observation; HTTP seconds', [round(t,3) for t in latencies])
    finally:
        if locker.stdin:
            locker.stdin.close()
        try:
            assert locker.wait(timeout=5) == 0, 'synthetic lock cleanup failed'
        except subprocess.TimeoutExpired:
            locker.kill(); locker.wait(timeout=3)
            raise AssertionError('synthetic lock holder failed to exit')
    if fpm:
        # Prove FPM ingress is genuinely enabled: after releasing the same lock a new message
        # must enter the existing queue, not merely return quickly with the feature disabled.
        healthy_id, healthy_latency = start(session(*targets[0]))
        assert healthy_latency < 1.9, ('healthy FPM response latency', healthy_latency)
        deadline = time.monotonic()+2.5
        while True:
            remaining = max(0.05, deadline-time.monotonic())
            state = json.loads(subprocess.run(['php', helper, 'probe', str(healthy_id)], capture_output=True,
                                             check=True, timeout=remaining).stdout)
            assert state['observations'] == 0 and state['messages'] == 1 and before <= state['optional_jobs'] <= before+1, state
            if state['optional_jobs'] == before+1 or time.monotonic() >= deadline:
                break
            time.sleep(0.05)
        assert state == {'optional_jobs': before+1, 'observations': 0, 'messages': 1}, state
        print('PASS FPM healthy after release; exactly one pending job; HTTP seconds', round(healthy_latency,3))
    print('CUSTOMER_SUPPORT_INGRESS_FPM_PASS' if fpm else 'CUSTOMER_SUPPORT_INGRESS_HTTP_PASS')


if __name__ == '__main__':
    if fpm:
        run([('http://127.0.0.1:8002', None)]*2)
    else:
        with cli_worker(18767) as left, cli_worker(18768) as right:
            assert left[1] != right[1], 'CLI worker PIDs not independent'
            print('PASS isolated CLI workers', left[1], right[1])
            run([left, right])
