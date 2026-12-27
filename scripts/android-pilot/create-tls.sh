#!/usr/bin/env bash
set -euo pipefail
: "${MARKET_ANDROID_PILOT_FIXTURE_DIR:?dedicated fixture directory required}"
[[ "$(basename "$MARKET_ANDROID_PILOT_FIXTURE_DIR")" == market-android-pilot-* ]]
cd "$MARKET_ANDROID_PILOT_FIXTURE_DIR"
umask 077
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=Market Android isolated pilot CA' -addext 'basicConstraints=critical,CA:TRUE' -addext 'keyUsage=critical,keyCertSign,cRLSign' -keyout ca.key -out ca.pem >/dev/null 2>&1
openssl req -new -newkey rsa:2048 -nodes -subj '/CN=localhost' -keyout server.key -out server.csr >/dev/null 2>&1
printf 'subjectAltName=DNS:localhost\nbasicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\n' > server.ext
openssl x509 -req -in server.csr -CA ca.pem -CAkey ca.key -CAcreateserial -days 1 -extfile server.ext -out server.pem >/dev/null 2>&1
openssl verify -CAfile ca.pem -verify_hostname localhost server.pem
