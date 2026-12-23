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
fpm_pid= nginx_pid=
fpm_name=staff-r05-fpm-ci
nginx_name=staff-r05-nginx-ci
cleanup() {
  docker rm -f "$nginx_name" "$fpm_name" >/dev/null 2>&1 || true
  for pid in "$nginx_pid" "$fpm_pid"; do
    if [[ -n "$pid" ]]; then kill -- "-$pid" 2>/dev/null || true; wait "$pid" 2>/dev/null || true; fi
  done
  cp "$root/inbox.php" "$inbox"
  cp "$root/order.php" "$order"
  rm -rf "$root"
}
trap cleanup EXIT
python3 ../../.github/scripts/staff-r05/prepare_fpm.py
php -l "$fixture"
php -l "$inbox"
php -l "$order"
node --check ../../.github/scripts/staff-r05/browser.mjs
(umask 077; php "$fixture" seed-r05 > "$root/fixture.json")
test -s "$root/fixture.json"
git rev-parse HEAD > "$output/current.sha"
{
  php -v
  docker run --rm --entrypoint php-fpm staff-r05-fpm:ci -v
  docker run --rm --entrypoint nginx nginx:stable -v 2>&1
  docker image inspect --format '{{.Id}}' staff-r05-fpm:ci nginx:stable
  nproc
  free -m
  echo 'FPM static workers=12, nginx default FastCGI buffering/client abort; OPcache enabled'
} > "$output/environment.txt"
export PLAYWRIGHT_MODULE="$RUNNER_TEMP/staff-r05-browser/node_modules/playwright/index.mjs"
export CHROME_BIN="$(command -v google-chrome)"
export STAFF_R05_TRACE="$output/server.jsonl"
cat > "$root/fpm.conf" <<EOF
[global]
pid = $root/fpm.pid
error_log = $root/fpm.log
daemonize = no
[www]
listen = 127.0.0.1:19848
pm = static
pm.max_children = 12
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
  access_log $output/nginx-access.log profile;
  server {
    listen 127.0.0.1:19847;
    server_name localhost;
    root $(pwd)/public;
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
python3 ../../.github/scripts/staff-r05/http_profile.py "$root/fixture.json" "$output/http.json"
node ../../.github/scripts/staff-r05/browser.mjs "$root/fixture.json" "$output/browser.json"
# Real authorization loss and restoration, not a bypass of the actual OrderPolicy.
PYTHONPATH=../../.github/scripts/staff-r05 python3 - "$root/fixture.json" "$output/revocation.json" <<'PY'
import json,subprocess,sys
from pathlib import Path
from http_profile import request, validate_poll, FIXTURE
data=json.loads(Path(sys.argv[1]).read_text())
rows=[]
try:
    for label, expected in [('r05-revoke',0),('r05-restore',20000)]:
        subprocess.run([*FIXTURE,label],check=True)
        row=request(data['actors'][0],'GET','/office/staff-notifications/unread',label)
        validate_poll(row,expected)
        assert row['status']==200, label
        rows.append(row)
finally:
    subprocess.run([*FIXTURE,'r05-restore'],check=True)
Path(sys.argv[2]).write_text(json.dumps(rows,indent=2)+'\n')
print(json.dumps(rows))
PY
echo R05_FPM_REAL_ORDER_ACL_PROFILE_PASS
