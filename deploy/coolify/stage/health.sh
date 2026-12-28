#!/usr/bin/env bash
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at https://mozilla.org/MPL/2.0/.
set -eu
cd /srv/stage/current
test "$(git rev-parse HEAD)" = "$DEPLOY_SHA"
php -r '$db = new PDO("pgsql:host=database;dbname=stage", "stage", trim(file_get_contents("/login/password"))); $db->query("SELECT 1 FROM migrations LIMIT 1");'
export CURL_CA_BUNDLE=/trust/ca.crt
exec bash deploy/post-activation-smoke.sh https://stage.kitsunecms.org
