# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at https://mozilla.org/MPL/2.0/.

FROM composer@sha256:af98f42dfff7c68ba8d53c2164fd9fde1087b7d449514baa38c418b1f6bc4bac AS composer
FROM php@sha256:cc45fc347dcdef585e907fa7dab27087039f2adf7bd911c22b79a3d80cc98d08

RUN apt-get update && apt-get install -y --no-install-recommends \
    ca-certificates curl git iproute2 libicu-dev libpq-dev libzip-dev nginx openssl perl procps tini util-linux unzip \
    && docker-php-ext-install -j2 intl pdo_pgsql zip \
    && rm -rf /var/lib/apt/lists/* /etc/nginx/sites-enabled/default \
    && install -d -o www-data -g www-data /srv/stage /var/lib/nginx /home/stage \
    && printf '%s\n' '[www]' 'listen = /tmp/stage-fpm.sock' 'clear_env = yes' \
        'access.log = /proc/self/fd/2' \
        'access.format = "stage-fpm id=%{STAGE_REQUEST_ID}e status=%s duration_us=%{microseconds}d peak_bytes=%{bytes}M"' \
        > /usr/local/etc/php-fpm.d/zz-stage.conf \
    && printf '%s\n' 'upload_max_filesize=20M' 'post_max_size=24M' 'memory_limit=256M' > /usr/local/etc/php/conf.d/stage.ini
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY --chmod=0755 rehearsal/origin-init.sh /usr/local/bin/origin-init
COPY --chmod=0755 stage/*.sh /usr/local/bin/
COPY stage/nginx.conf /etc/nginx/nginx.conf
ENV HOME=/home/stage GIT_TERMINAL_PROMPT=0
WORKDIR /srv/stage
USER www-data
ENTRYPOINT ["/usr/bin/tini", "--", "/usr/local/bin/start.sh"]
