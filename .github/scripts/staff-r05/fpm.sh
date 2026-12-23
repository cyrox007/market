#!/usr/bin/env bash
set -euo pipefail
root=$(mktemp -d)
output=/tmp/staff-r05-fpm
mkdir -p "$output"
chmod 700 "$root"
inbox=app/Services/StaffNotifications/StaffNotificationInbox.php
order=app/Services/StaffNotifications/NewOrderEvent.php
fixture=tests/Manual/StaffNotificationInboxR05Fixture.php
cp "$inbox" "$root/inbox.php"
cp "$order" "$root/order.php"
profile_files=(app/Models/User.php app/Providers/AppServiceProvider.php vendor/spatie/laravel-permission/src/PermissionRegistrar.php vendor/spatie/laravel-permission/src/Traits/HasPermissions.php vendor/spatie/laravel-permission/src/Traits/HasRoles.php vendor/laravel/framework/src/Illuminate/Auth/Access/Gate.php)
for i in "${!profile_files[@]}"; do cp "${profile_files[$i]}" "$root/source-$i.php"; done
fpm_pid= nginx_pid= status_pid=
fpm_name=staff-r05-fpm-ci
nginx_name=staff-r05-nginx-ci
stop_server() {
  if [[ -n "$status_pid" ]]; then kill "$status_pid" 2>/dev/null || true; wait "$status_pid" 2>/dev/null || true; fi
  status_pid=
  docker rm -f "$nginx_name" "$fpm_name" >/dev/null 2>&1 || true
  for pid in "$nginx_pid" "$fpm_pid"; do
    if [[ -n "$pid" ]]; then kill -- "-$pid" 2>/dev/null || true; wait "$pid" 2>/dev/null || true; fi
  done
  fpm_pid= nginx_pid=
}
restore_sources() {
  cp "$root/inbox.php" "$inbox"
  cp "$root/order.php" "$order"
  for i in "${!profile_files[@]}"; do cp "$root/source-$i.php" "${profile_files[$i]}"; done
}
cleanup() {
  stop_server
  restore_sources
  rm -rf "$root"
  rm -f ../../.github/scripts/staff-r05/browser_fpm.generated.mjs ../../.github/scripts/staff-r05/http_profile_fpm.py
}
trap cleanup EXIT
python3 ../../.github/scripts/staff-r05/prepare_fpm.py
php -l "$fixture"
php -l "$inbox"
php -l "$order"
for file in "${profile_files[@]}"; do php -l "$file"; done
node --check ../../.github/scripts/staff-r05/browser_fpm.generated.mjs
(umask 077; php "$fixture" seed-r05 > "$root/fixture.json")
test -s "$root/fixture.json"
git rev-parse HEAD > "$output/current.sha"
{
  php -v
  docker run --rm --entrypoint php-fpm staff-r05-fpm:ci -v
  docker run --rm --entrypoint nginx nginx:stable -v 2>&1
  docker image inspect --format '{{.Id}}' staff-r05-fpm:ci nginx:stable
  python3 -c 'import json,sys; print("permission_definitions", json.load(open(sys.argv[1]))["permission_definitions"])' "$root/fixture.json"
  nproc
  free -m
  echo 'FPM static workers=12, nginx default FastCGI buffering/client abort; OPcache enabled'
} > "$output/environment.txt"
export PLAYWRIGHT_MODULE="$RUNNER_TEMP/staff-r05-browser/node_modules/playwright/index.mjs"
export CHROME_BIN="$(command -v google-chrome)"
# Wait for the actual started FPM handlers to finish before changing synthetic
# read states/roles; never regard an HTTP abort as completion on the server.
drain() {
  python3 - "$STAFF_R05_TRACE" <<'PY'
import json,sys,time
from pathlib import Path
path=Path(sys.argv[1])
deadline=time.monotonic()+90
while True:
    rows=[]
    for line in path.read_text().splitlines():
        try: rows.append(json.loads(line))
        except json.JSONDecodeError: pass
    started={r['tag'] for r in rows if r['phase']=='start'}
    ended={r['tag'] for r in rows if r['phase']=='shutdown'}
    if started <= ended: break
    if time.monotonic() >= deadline: raise RuntimeError('Started FPM handlers remain active; no fixture state changes permitted.')
    time.sleep(.25)
PY
}
failed=0
for variant in baseline candidate; do
  out="$output/$variant"
  mkdir -p "$out"
  restore_sources
  options=()
  if [[ "$variant" = baseline ]]; then options=(--baseline); fi
  python3 ../../.github/scripts/staff-r05/prepare_fpm.py "${options[@]}"
  php -l "$fixture"
  php -l "$inbox"
  php -l "$order"
  for file in "${profile_files[@]}"; do php -l "$file"; done
  node --check ../../.github/scripts/staff-r05/browser_fpm.generated.mjs
  php "$fixture" r05-heavy
export STAFF_R05_TRACE="$out/server.jsonl"
cat > "$root/fpm.conf" <<EOF
[global]
pid = $root/fpm.pid
error_log = $root/fpm.log
daemonize = no
[www]
listen = 127.0.0.1:19848
pm = static
pm.max_children = 12
pm.status_path = /fpm-status
pm.status_listen = 127.0.0.1:19849
clear_env = no
catch_workers_output = yes
php_admin_value[memory_limit] = 1024M
php_admin_value[opcache.enable] = 1
EOF
cat > "$root/nginx.conf" <<EOF
worker_processes 1;
pid $root/nginx.pid;
error_log $root/nginx.log;
events { worker_connections 1024; }
http {
  include /etc/nginx/mime.types;
  client_body_temp_path $root/body;
  proxy_temp_path $root/proxy;
  fastcgi_temp_path $root/fastcgi;
  uwsgi_temp_path $root/uwsgi;
  scgi_temp_path $root/scgi;
  log_format profile '\$http_x_staff_r05_request \$status \$request_time \$upstream_response_time \$upstream_status';
  access_log $out/nginx-access.log profile;
  server {
    listen 127.0.0.1:19847;
    server_name localhost;
    root $(pwd)/public;
    location = /fpm-status {
      include /etc/nginx/fastcgi_params;
      fastcgi_param SCRIPT_FILENAME /fpm-status;
      fastcgi_pass 127.0.0.1:19849;
    }
    location ~ \\.php$ { return 404; }
    location / { try_files \$uri @laravel; }
    location @laravel {
      include /etc/nginx/fastcgi_params;
      fastcgi_param SCRIPT_FILENAME $(pwd)/$fixture;
      fastcgi_pass 127.0.0.1:19848;
    }
  }
}
EOF
# Use the repository's existing PHP 8.4 FPM image (apt runner has no php8.4-fpm).
mounts=(-v "$PWD:$PWD" -v "$root:$root" -v "$output:$output")
env_args=(-e APP_ENV=local)
for key in APP_LOCALE APP_URL APP_DEBUG DB_CONNECTION DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD CACHE_STORE CACHE_PREFIX SESSION_DRIVER SESSION_BLOCK_STORE SESSION_SECURE_COOKIE QUEUE_CONNECTION MAIL_MAILER STAFF_NOTIFICATIONS_MAILER STAFF_INBOX_HTTP_PROFILE STAFF_R05_TRACE; do
  env_args+=(-e "$key")
done
setsid docker run --rm --name "$fpm_name" --network host --user "$(id -u):$(id -g)" "${mounts[@]}" "${env_args[@]}" --workdir "$PWD" --entrypoint php-fpm staff-r05-fpm:ci -F -y "$root/fpm.conf" > "$root/fpm-stdout.log" 2>&1 &
fpm_pid=$!
setsid docker run --rm --name "$nginx_name" --network host --user "$(id -u):$(id -g)" "${mounts[@]}" --entrypoint nginx nginx:stable -c "$root/nginx.conf" -p "$root" -g 'daemon off;' > "$root/nginx-stdout.log" 2>&1 &
nginx_pid=$!
if ! curl --fail --silent --show-error --retry 20 --retry-connrefused --retry-delay 1 --max-time 5 http://127.0.0.1:19847/up >/dev/null; then
  # Only configuration startup errors, avoid logging requests, sessions or SQL.
  head -c 2000 "$root/fpm-stdout.log"
  head -c 2000 "$root/nginx-stdout.log"
  exit 1
fi

# The status listener has its own FPM process, so saturation in the application
# pool remains observable without occupying one of the 12 application workers.
python3 - "$out/fpm-status.jsonl" <<'PY' &
import json,sys,time,urllib.request
from pathlib import Path
fields=('listen queue','max listen queue','idle processes','active processes',
        'total processes','max active processes','max children reached','slow requests')
with Path(sys.argv[1]).open('w') as out:
    while True:
        try:
            with urllib.request.urlopen('http://127.0.0.1:19847/fpm-status?json',timeout=2) as response:
                status=json.load(response)
            out.write(json.dumps({'ns':time.monotonic_ns(), **{key:status[key] for key in fields}})+'\n')
        except (OSError, ValueError, KeyError):
            out.write(json.dumps({'ns':time.monotonic_ns(),'unavailable':True})+'\n')
        out.flush()
        time.sleep(.5)
PY
status_pid=$!

python3 ../../.github/scripts/staff-r05/http_profile_fpm.py "$root/fixture.json" "$out/http.json"
drain
# Heavy initial Filament route, four independent sessions, capture safe exception/fatal metadata.
PYTHONPATH=../../.github/scripts/staff-r05 python3 - "$root/fixture.json" "$out/heavy-nav.json" <<'PY'
import json,sys,os
from pathlib import Path
from http_profile_fpm import request,wave
data=json.loads(Path(sys.argv[1]).read_text())
route='/office/products/'+str(data['product'])+'/edit'
rows=wave([lambda a=a,i=i:request(a,'GET',route,'heavy-nav-'+str(i)) for i,a in enumerate(data['actors'][:4])])
records=[json.loads(line) for line in Path(os.environ['STAFF_R05_TRACE']).read_text().splitlines()]
for row in rows:
    row['server']=[entry for entry in records if entry['tag']==row['tag']]
Path(sys.argv[2]).write_text(json.dumps(rows,indent=2)+'\n')
print(json.dumps(rows))
PY
drain
if ! node ../../.github/scripts/staff-r05/browser_fpm.generated.mjs "$root/fixture.json" "$out/browser.json"; then failed=1; fi
drain
php "$fixture" r05-heavy
PYTHONPATH=../../.github/scripts/staff-r05 python3 - "$root/fixture.json" "$out/revocation.json" <<'PY'
import json,subprocess,sys,os,time
from pathlib import Path
from http_profile_fpm import request, validate_poll, FIXTURE
data=json.loads(Path(sys.argv[1]).read_text())
rows=[]
try:
    for label, expected in [('r05-revoke',0),('r05-restore',20000)]:
        subprocess.run([*FIXTURE,label],check=True)
        row=request(data['actors'][0],'GET','/office/staff-notifications/unread',label)
        validate_poll(row,expected)
        rows.append(row)
        until=time.monotonic()+90
        while time.monotonic()<until:
            trace=[json.loads(line) for line in Path(os.environ['STAFF_R05_TRACE']).read_text().splitlines()]
            if any(r['tag']==label and r['phase']=='shutdown' for r in trace): break
            time.sleep(.25)
        else: raise RuntimeError('Revocation handler did not finish; cannot test next rights state.')
finally:
    subprocess.run([*FIXTURE,'r05-restore'],check=True)
Path(sys.argv[2]).write_text(json.dumps(rows,indent=2)+'\n')
print(json.dumps(rows))
PY

drain
stop_server
echo "R05_FPM_VARIANT_COMPLETE $variant"
done
restore_sources
git diff --exit-code -- "$inbox" "$order" app/Models/User.php app/Providers/AppServiceProvider.php
python3 - "$output" <<'PY'
import json,sys
from pathlib import Path
out=Path(sys.argv[1])
bad=[]
lookup_counts={}
grant_counts={}
for phase in ('baseline','candidate'):
    status=[json.loads(line) for line in (out/phase/'fpm-status.jsonl').read_text().splitlines()]
    assert any('active processes' in row for row in status), 'FPM status listener returned no metrics'
    http=json.loads((out/phase/'http.json').read_text())['samples']
    rows=http['ordinary_idle']+http['single']+[r for wave in http['concurrent'] for r in wave]
    rows+=json.loads((out/phase/'heavy-nav.json').read_text())
    rows+=json.loads((out/phase/'revocation.json').read_text())
    bad.extend([{'phase':phase,'tag':r['tag'],'status':r['status']} for r in rows if r['status']!=200])
    profile=json.loads((out/phase/'http.json').read_text())
    matrix=profile['matrix']
    bad.extend([{'phase':phase,'tag':r['tag'],'status':r['status']} for r in profile['admin_controls'] if r['status']!=(201 if 'checkout' in r['tag'] else 200)])
    lookup_counts[phase]=[]
    grant_counts[phase]=[]
    for group in matrix:
        for row in group['samples']:
            if row['status'] != 200 or (phase=='candidate' and (group['history']<100000 or group['workers']<10) and row['ms']>=8000):
                bad.append({'phase':phase,'tag':row['tag'],'status':row['status'],'ms':row['ms']})
            if group['history']==100000 and group['workers']==1:
                handled=next((event for event in row['server'] if event['phase']=='handled'), {})
                lookup_counts[phase].append(handled.get('stages', {}).get('permission_lookup', {}).get('calls', 0))
                grant_counts[phase].append(handled.get('stages', {}).get('check_permission', {}).get('calls', 0))
    if phase=='candidate':
        browser=json.loads((out/phase/'browser.json').read_text())
        for tab in browser['results']:
            if tab.get('purpose')!='concurrent-poll': continue
            controlled=[r for r in tab['polls'] if r['controlled']]
            if not controlled or any(r.get('status')!=200 or r.get('count')!=browser['expected'] or r.get('failure') for r in controlled):
                bad.append({'phase':phase,'tag':'browser-'+str(tab['index']),'reason':'controlled polling failed'})
print(json.dumps({'acceptance_failures':bad,'100k_single_metadata_lookup_calls':lookup_counts,'100k_single_native_grant_calls':grant_counts}))
# Do not hide FPM errors as a passing verification.
assert not bad
assert len(lookup_counts['baseline'])==len(lookup_counts['candidate'])==3
assert 0 < sum(lookup_counts['candidate']) < sum(lookup_counts['baseline']) / 2
assert len(grant_counts['baseline'])==len(grant_counts['candidate'])==3
assert 0 < sum(grant_counts['candidate']) < sum(grant_counts['baseline']) / 2
PY
test "$failed" -eq 0
echo R05_FPM_ACL_AB_COMPLETE
