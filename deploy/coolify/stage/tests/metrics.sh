#!/usr/bin/env bash
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at https://mozilla.org/MPL/2.0/.
set -euo pipefail

# No deployment, credentials, shared volumes, host port or external network.
docker run --rm -i --pull never --network none --cpus 1 --memory 1g \
    --tmpfs /origin/current:uid=33,gid=33,mode=0700 --entrypoint bash \
    "${1:?Pass the locally built Stage image}" -s <<'PROBE'
set -euo pipefail
umask 077
host=stage.kitsunecms.org
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj "/CN=$host" \
    -addext "subjectAltName=DNS:$host" -keyout /origin/current/server.key \
    -out /origin/current/server.crt 2>/dev/null
mkdir -p current/skeleton/public
cat >current/skeleton/public/index.php <<'PHP'
<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

header('X-Kitsune-Stage-Request: application-marker');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = str_repeat('x', 8 * 1024 * 1024);
    http_response_code(422);
}
echo memory_get_peak_usage(true);
PHP
php-fpm -F 2>/tmp/worker.log &
fpm=$!
nginx -e stderr -g 'daemon off;' &
web=$!
trap 'kill -QUIT "$web" "$fpm" 2>/dev/null || true' EXIT
for attempt in {1..100}; do
    kill -0 "$web" "$fpm"
    if [[ -S /tmp/stage-fpm.sock ]] && php -r 'exit(@stream_socket_client("tcp://127.0.0.1:443") ? 0 : 1);'; then break; fi
    sleep 0.1
done
[[ -S /tmp/stage-fpm.sock ]]
for status in 200 422; do
    options=()
    if [[ $status == 422 ]]; then options=(--data body-marker); fi
    actual=$(curl --silent --show-error --max-time 10 \
        --resolve "$host:443:127.0.0.1" --cacert /origin/current/server.crt \
        --header 'X-Kitsune-Stage-Request: client-marker' --cookie 'test=cookie-marker' \
        "${options[@]}" -D /tmp/headers -o /tmp/peak -w '%{http_code}' \
        "https://$host/path-marker?value=query-marker")
    [[ $actual == "$status" ]]
    id=$(awk 'tolower($1) == "x-kitsune-stage-request:" {print $2}' /tmp/headers | tr -d '\r')
    [[ $id =~ ^[0-9a-f]{32}$ && $id != "${previous:-}" ]]
    previous=$id
    peak=$(cat /tmp/peak)
    [[ $peak =~ ^[1-9][0-9]*$ ]]
    if [[ $status == 200 ]]; then baseline=$peak; else (( peak >= baseline + 8388608 )); fi
    for attempt in {1..100}; do
        grep -q "stage-fpm id=$id " /tmp/worker.log && break
        sleep 0.02
    done
    grep -Ex "stage-fpm id=$id status=$status duration_us=[1-9][0-9]* peak_bytes=$peak" /tmp/worker.log
done
[[ $(grep -c 'stage-fpm ' /tmp/worker.log) == 2 ]]
if grep -q -- '-marker' /tmp/worker.log; then exit 1; fi
PROBE
