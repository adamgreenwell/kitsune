#!/usr/bin/env bash
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at https://mozilla.org/MPL/2.0/.
set -euo pipefail
umask 077
export SITE_ROOT=/srv/stage PHP_BIN=php COMPOSER_BIN=/usr/local/bin/composer
cd "$SITE_ROOT"
mountpoint -q "$SITE_ROOT"
[[ "$DEPLOY_SHA" =~ ^[0-9a-f]{40}$ ]]
exec 9>.stage-lock
flock -n 9
host=stage.kitsunecms.org
openssl verify -CAfile /trust/ca.crt -verify_hostname "$host" /origin/current/server.crt
password=$(cat /login/password)
[[ "$password" =~ ^[a-f0-9]{64}$ ]]
if [[ ! -e .env ]]; then
    [[ ! -e releases && ! -e storage && ! -L .env ]]
    # Never regenerate a lost encryption key over an existing database.
    php -r '
        $db = new PDO("pgsql:host=database;dbname=stage", "stage", trim(file_get_contents("/login/password")));
        exit($db->query("SELECT count(*) FROM pg_tables WHERE schemaname = current_schema()")->fetchColumn() == 0 ? 0 : 1);
    '
    key=$(openssl rand -base64 32)
    scratch=$(mktemp .env.XXXXXXXX)
    {
        echo 'APP_ENV=production'
        echo 'APP_DEBUG=false'
        echo "APP_URL=https://$host"
        echo "APP_KEY=base64:$key"
        echo 'DB_CONNECTION=pgsql'
        echo 'DB_HOST=database'
        echo 'DB_DATABASE=stage'
        echo 'DB_USERNAME=stage'
        echo "DB_PASSWORD=$password"
        echo 'SESSION_DRIVER=file'
        echo 'SESSION_SECURE_COOKIE=true'
        echo 'CACHE_STORE=file'
        echo 'QUEUE_CONNECTION=sync'
        echo 'MAIL_MAILER=log'
        echo 'LOG_CHANNEL=stderr'
    } > "$scratch"
    mv "$scratch" .env
fi
[[ -f .env && ! -L .env ]]
grep -Fxq "DB_PASSWORD=$password" .env
unset password key

php-fpm -F &
fpm=$!
nginx -e stderr -g 'daemon off;' &
web=$!
trap 'kill -QUIT "$fpm" "$web" 2>/dev/null || true; wait "$fpm" "$web" || true' EXIT
trap 'exit 0' INT TERM
# A restart reuses the active release. Wait for both listeners before
# asking the real smoke test to judge either application route.
ready=false
for attempt in {1..100}; do
    kill -0 "$fpm" "$web"
    if php -r 'exit(@stream_socket_client("unix:///tmp/stage-fpm.sock") && @stream_socket_client("tcp://127.0.0.1:443") ? 0 : 1);'; then
        ready=true
        break
    fi
    sleep 0.1
done
[[ "$ready" == true ]] || { echo "Stage listeners did not start." >&2; exit 1; }
if [[ ! -L current || "$(git -C current rev-parse HEAD)" != "$DEPLOY_SHA" ]]; then
    export REPO_URL=/tmp/stage-source
    git init --quiet "$REPO_URL"
    git -C "$REPO_URL" fetch --depth=1 https://github.com/adamgreenwell/kitsune.git "$DEPLOY_SHA"
    git -C "$REPO_URL" checkout --quiet -B stage FETCH_HEAD
    [[ "$(git -C "$REPO_URL" rev-parse HEAD)" = "$DEPLOY_SHA" ]]
    export CURL_CA_BUNDLE=/trust/ca.crt POST_ACTIVATION_SMOKE_ORIGIN="https://$host"
    bash "$REPO_URL/deploy/stage-deploy.sh"
fi
/usr/local/bin/health.sh
wait -n "$web" "$fpm"
exit 1
