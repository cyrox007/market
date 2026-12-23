"""R05 exact live HTTP probe on the existing isolated authenticated MySQL fixture."""
import json
import os
import statistics
import subprocess
import sys
import time
import urllib.error
import urllib.request
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
import threading
import socket

ORIGIN = "http://127.0.0.1:19847"
FIXTURE = ["php", "tests/Manual/StaffNotificationInboxR05Fixture.php"]

def require(condition, reason):
    if not condition:
        raise RuntimeError(reason)

def db_status():
    return json.loads(subprocess.check_output([*FIXTURE, "r05-db-status"], text=True))

def request(actor, method, path, tag, body=None, timeout=90):
    headers = {"Accept":"application/json","Cookie":actor["cookie"],"X-Staff-R05-Request":tag}
    data = None
    if body is not None:
        data = json.dumps(body).encode()
        headers.update({"Content-Type":"application/json","X-CSRF-TOKEN":actor["csrf"]})
    if path.endswith("/edit"):
        headers["Accept"] = "text/html"
    started = time.monotonic_ns()
    try:
        try:
            response = urllib.request.urlopen(urllib.request.Request(ORIGIN+path,data=data,headers=headers,method=method),timeout=timeout)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            raw = response.read()
            value = None
            if path.endswith("/unread") and response.status == 200:
                payload = json.loads(raw)
                require(set(payload)=={"count"}, "Unexpected polling API shape.")
                value = payload["count"]
            elif path.endswith("/edit"):
                value = b"data-testid=\"staff-notifications-trigger\"" in raw or b"staff-notifications-trigger" in raw
            return {"tag":tag,"start_ns":started,"finish_ns":time.monotonic_ns(),"ms":(time.monotonic_ns()-started)/1e6,
                "status":response.status,"count_or_dom":value,
                "sql":int(response.headers.get("X-Staff-Profile-Queries","-1")),
                "lock_sql":int(response.headers.get("X-Staff-Profile-Lock-Queries","-1")),
                "pid":int(response.headers.get("X-Staff-Profile-Worker","-1")),
                "no_store":"no-store" in response.headers.get("Cache-Control","")}
    except (TimeoutError, socket.timeout, urllib.error.URLError, ConnectionError) as failure:
        return {"tag":tag,"start_ns":started,"finish_ns":time.monotonic_ns(),"ms":(time.monotonic_ns()-started)/1e6,
            "status":"client_error","error":type(failure).__name__}

def wave(tasks):
    guard = threading.Barrier(len(tasks))
    def run(task):
        guard.wait(timeout=10)
        return task()
    with ThreadPoolExecutor(max_workers=len(tasks)) as pool:
        return list(pool.map(run,tasks))

def validate_poll(sample, count):
    if sample["status"] == 200:
        require(sample["count_or_dom"] == count, "Exact current ACL count changed.")
        require(sample["no_store"] and sample["lock_sql"] == 0, "Polling must stay read-only and no-store.")
    elif sample["status"] not in ("client_error", 503, 429):
        raise RuntimeError(f"Unexpected poll status: {sample['status']}")

def main():
    require(os.environ.get("STAFF_INBOX_HTTP_PROFILE")=="1","Expected isolated fixture")
    data=json.loads(Path(sys.argv[1]).read_text())
    output=Path(sys.argv[2])
    actors=data["actors"]
    ordinary=data["ordinary"]
    expected=data["expected"]
    product=data["product"]
    before=db_status()
    def poll(actor,tag,count=expected):
        sample=request(actor,"GET","/office/staff-notifications/unread",tag)
        validate_poll(sample,count)
        return sample
    def write(actor,tag):
        import uuid
        window=str(uuid.uuid4())
        answer=request(actor,"POST","/office/editing-presence",tag,{
            "actor_id":str(actor["actor"]),"window_id":window,"targets":[],"page":{"kind":"dashboard"}})
        if answer["status"]==200:
            persisted=int(subprocess.check_output([*FIXTURE,"verify-write"],input=window+"\n",text=True))
            require(persisted==1,"Actual admin mutation was not persisted.")
            require(answer["lock_sql"]>0,"Expected real session mutex for admin POST.")
        elif answer["status"] in (401,403,419,429,503):
            persisted=int(subprocess.check_output([*FIXTURE,"verify-write"],input=window+"\n",text=True))
            require(persisted==0,"Rejected control write wrote data.")
        else:
            persisted=None  # client timeout is not proof of rollback
        return answer|{"persisted":persisted}
    def admin_page(tag):
        result=request(ordinary,"GET",f"/office/products/{product}/edit",tag)
        if result["status"]==200:
            require(result["count_or_dom"] is True,"Expected actual Filament product page.")
        return result
    samples={"ordinary_idle":[poll(ordinary,"http-idle-poll",100),write(ordinary,"http-idle-write"),admin_page("http-idle-admin")],
        "single":[poll(actors[0],"http-single-"+str(i)) for i in range(3)],"concurrent":[]}
    for repeat in range(2):
        tasks=[lambda a=a,i=i:poll(a,f"http-four-{repeat}-{i}") for i,a in enumerate(actors)]
        tasks += [lambda:write(actors[0],f"http-four-{repeat}-samewrite"),
                  lambda:write(ordinary,f"http-four-{repeat}-otherwrite"),
                  lambda:admin_page(f"http-four-{repeat}-admin")]
        samples["concurrent"].append(wave(tasks))
    after=db_status()
    trace_path=Path(os.environ["STAFF_R05_TRACE"])
    trace=[]
    for line in trace_path.read_text().splitlines():
        try:
            trace.append(json.loads(line))
        except json.JSONDecodeError:
            pass  # raw trace remains an artifact; a timed-out request may still append

    flat=samples["ordinary_idle"]+samples["single"]+[row for group in samples["concurrent"] for row in group]
    for row in flat:
        relevant=[event for event in trace if event["tag"]==row["tag"]]
        handled=next((event for event in relevant if event["phase"]=="handled"),None)
        row["server"]=relevant
        row["handler_after_client_finish_ms"]=max(0,(handled["handle_finish_ns"]-row["finish_ns"])/1e6) if handled else None
    report={"scope":"actual authenticated loopback Laravel HTTP on disposable MySQL 8.4 with 4 independent staff, 100000 notifications each, 75% denied, 20% read; no browser deadline applies to these measurement clients","expected_unread":expected,
       "samples":samples,"global_status_delta":{k:int(after[k])-int(v) for k,v in before.items() if k in after and k!="Threads_running"}}
    output.write_text(json.dumps(report,indent=2)+"\n")
    print(json.dumps(report,separators=(",",":")))

if __name__=="__main__":
    main()
