"""Concurrent loopback profile of the production HTTP routes on a disposable MySQL CI database."""

import json
import math
import os
import select
import statistics
import subprocess
import sys
import threading
import time
import urllib.error
import urllib.request
import uuid
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

FIXTURE = ["php", "tests/Manual/StaffNotificationInboxHttpFixture.php"]
ORIGIN = "http://127.0.0.1:19847"
ROUNDS = 3


def require(condition, reason):
    if not condition:
        raise RuntimeError(reason)


def summary(samples):
    ordered = sorted(samples)
    return {
        "n": len(ordered),
        "p50": round(statistics.median(ordered), 3),
        "p95": round(ordered[math.ceil(0.95 * len(ordered)) - 1], 3),
    }


def request(actor, method, path, payload=None):
    headers = {"Accept": "application/json", "Cookie": actor["cookie"]}
    data = None
    if payload is not None:
        headers.update({"Content-Type": "application/json", "X-CSRF-TOKEN": actor["csrf"]})
        data = json.dumps(payload).encode()
    started = time.monotonic_ns()
    try:
        response = urllib.request.urlopen(
            urllib.request.Request(ORIGIN + path, data=data, headers=headers, method=method),
            timeout=30,
        )
    except urllib.error.HTTPError as error:
        response = error
    with response:
        body = response.read()
        return {
            "status": response.status,
            "body": json.loads(body),
            "ms": (time.monotonic_ns() - started) / 1e6,
            "sql": int(response.headers["X-Staff-Profile-Queries"]),
            "lock_sql": int(response.headers["X-Staff-Profile-Lock-Queries"]),
            "pid": int(response.headers["X-Staff-Profile-Worker"]),
            "start": int(response.headers["X-Staff-Profile-Start"]),
            "finish": int(response.headers["X-Staff-Profile-Finish"]),
            "cache_control": response.headers.get("Cache-Control", ""),
            "retry_after": response.headers.get("Retry-After"),
        }


def poll(actor, expected):
    sample = request(actor, "GET", "/office/staff-notifications/unread")
    require(sample["status"] == 200 and sample["body"] == {"count": expected}, "Нет точного показания счётчика для текущих прав.")
    require("no-store" in sample["cache_control"] and sample["lock_sql"] == 0, "GET не должен брать мьютекс записи сессии.")
    return sample


def write(actor, window, expected=200):
    sample = request(actor, "POST", "/office/editing-presence", {
        "actor_id": str(actor["actor"]), "window_id": window, "targets": [],
        "page": {"kind": "dashboard"},
    })
    require(sample["status"] == expected and sample["lock_sql"] > 0, "Неожиданный результат штатного POST.")
    if expected == 503:
        require(sample["retry_after"] == "1", "Отсутствует указание на ручной повтор для занятой сессии.")
    return sample


def persisted(window):
    return int(subprocess.check_output([*FIXTURE, "verify-write"], input=window + "\n", text=True))


def wave(tasks):
    barrier = threading.Barrier(len(tasks))

    def run(task):
        barrier.wait(timeout=10)
        return task()

    with ThreadPoolExecutor(max_workers=len(tasks)) as pool:
        return list(pool.map(run, tasks))


def counters(samples):
    return {
        "http_requests": len(samples),
        "http_ms": summary([sample["ms"] for sample in samples]),
        "total_sql": sum(sample["sql"] for sample in samples),
        "sql_per_request": summary([sample["sql"] for sample in samples]),
        "lock_sql": sum(sample["lock_sql"] for sample in samples),
        "workers": len({sample["pid"] for sample in samples}),
    }


def held_session(actor, expected):
    window = str(uuid.uuid4())
    with subprocess.Popen([*FIXTURE, "hold"], text=True, stdin=subprocess.PIPE, stdout=subprocess.PIPE) as lock:
        try:
            lock.stdin.write(actor["session"] + "\n")
            lock.stdin.flush()
            require(bool(select.select([lock.stdout], [], [], 5)[0]), "Timed out waiting for fixture lock")
            require(lock.stdout.readline().strip() == "READY", "Fixture lock was not held")
            get, post = wave([lambda: poll(actor, expected), lambda: write(actor, window, 503)])
            require(persisted(window) == 0, "Отклонённый POST не должен менять данные.")
        finally:
            lock.stdin.close()
            lock.wait(timeout=6)
    repeated = write(actor, window)
    require(persisted(window) == 1, "Явный повтор после освобождения блокировки должен сохранить данные.")
    return {"get": counters([get]), "post_locked": counters([post]), "post_explicit_retry": counters([repeated]),
            "statuses": [get["status"], post["status"], repeated["status"]], "persisted_after_retry": True}


def main():
    require(os.environ.get("STAFF_INBOX_HTTP_PROFILE") == "1", "Expected isolated profile")
    fixture = json.loads(Path(sys.argv[1]).read_text())
    output = Path(sys.argv[2])
    report = {
        "scope": "synthetic isolated CI, loopback HTTP; queued starts across 12 Linux PHP CLI workers, not browser tabs or production",
        "mysql": fixture["mysql"],
        "rounds": ROUNDS,
        "workloads": {},
    }
    for kind, expected in (("ordinary", 100), ("sparse", 20), ("heavy", 10000), ("revoked", 2500)):
        if kind != "ordinary":
            subprocess.run([*FIXTURE, kind], check=True)
        actors = fixture["ordinary" if kind == "ordinary" else "large"]
        # Same warm-up for both A/B phases, excluded from sample totals.
        poll(actors[0], expected)
        cases = {}
        for active in (1, 4, 10):
            samples = [sample for _ in range(ROUNDS)
                       for sample in wave([lambda a=actor: poll(a, expected) for actor in actors[:active]])]
            cases[str(active)] = counters(samples)
            if active > 1:
                require(cases[str(active)]["workers"] > 1, "Счётчики не были обслужены пулом воркеров.")
        report["workloads"][kind] = {"expected_count": expected, "staff": cases}

    actor = fixture["large"][0]
    samples = [sample for _ in range(ROUNDS) for sample in wave([lambda: poll(actor, 2500)] * 4)]
    report["one_staff_four_tabs_same_cookie"] = counters(samples)
    require(report["one_staff_four_tabs_same_cookie"]["workers"] > 1, "Общая сессия не проверена несколькими воркерами.")
    pairs = []
    overlap = 0
    for _ in range(ROUNDS):
        window = str(uuid.uuid4())
        pair = wave([lambda: poll(actor, 2500), lambda: write(actor, window)])
        get, post = pair
        overlap += int(
            get["pid"] != post["pid"] and max(get["start"], post["start"]) < min(get["finish"], post["finish"])
        )
        require(persisted(window) == 1, "Штатная запись админки после GET не сохранилась.")
        pairs.append(pair)
    require(overlap > 0, "Работа счётчика и штатного POST не пересеклась на разных воркерах.")
    report["parallel_presence_write"] = {
        "reads": counters([pair[0] for pair in pairs]),
        "writes": counters([pair[1] for pair in pairs]),
        "persisted": len(pairs),
        "server_overlaps": overlap,
    }
    report["externally_held_session_lock"] = held_session(actor, 2500)
    output.write_text(json.dumps(report, ensure_ascii=False, indent=2) + "\n")


if __name__ == "__main__":
    main()
