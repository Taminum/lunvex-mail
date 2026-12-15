# syntax=docker/dockerfile:1.7

FROM composer:2.11.3@sha256:7300b1d7254fa3d1db0d6b30f006f7898fc768f28db6720607cb66e59566032f AS vendor
WORKDIR /build
COPY composer.json composer.lock ./
RUN composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist

FROM php:8.5-fpm-bookworm@sha256:b339335d5afbf13a15433bfb93fc3030942c7f922b512fe4dd2341854c825daa

ARG GIT_COMMIT=release
ENV DEBIAN_FRONTEND=noninteractive

RUN apt-get update && apt-get upgrade -y --no-install-recommends && apt-get install -y --no-install-recommends \
        ca-certificates \
        gosu \
        libicu-dev \
        libonig-dev \
        libxml2-dev \
        mariadb-client \
        rclone \
        tini \
        zlib1g-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql mbstring intl xml pcntl \
    && apt-get purge -y --auto-remove libicu-dev libonig-dev libxml2-dev zlib1g-dev \
    && rm -rf /var/lib/apt/lists/*

RUN groupadd -r -g 1001 lunvex \
    && useradd -r -u 1001 -g lunvex -d /var/lib/lunvex-mail -s /usr/sbin/nologin lunvex \
    && groupadd -r -g 1002 lunvex-backup \
    && useradd -r -u 1002 -g lunvex-backup -G lunvex -d /var/backups/lunvex-mail -s /usr/sbin/nologin lunvex-backup

WORKDIR /app

COPY --from=vendor /build/vendor /app/vendor
COPY composer.json composer.lock /app/
COPY bin /app/bin
COPY src /app/src
COPY migrations /app/migrations
COPY public /app/public
COPY deploy/mariadb /app/deploy/mariadb
COPY deploy/docker/app/php-cli.ini /usr/local/etc/php/conf.d/99-lunvex-cli.ini
COPY deploy/docker/app/zz-lunvex-fpm.conf /usr/local/etc/php-fpm.d/zz-lunvex-fpm.conf
COPY deploy/docker/app/entrypoint.sh /usr/local/bin/lunvex-app-entrypoint.sh

# Ensure public GHCR image never carries instance-specific prebuilt extension binaries or dev artifacts
RUN find /app/public/downloads/extensions -mindepth 1 ! -name '.gitkeep' -delete \
    && printf '%s\n' "${GIT_COMMIT}" > /app/RELEASE_COMMIT \
    && rm -f /usr/local/etc/php-fpm.d/www.conf.default \
    && mkdir -p /etc/lunvex-mail /etc/lunvex-mail/rclone /run/lunvex-mail /var/lib/lunvex-mail/storage /var/lib/lunvex-mail/sessions /var/log/lunvex-mail /var/backups/lunvex-mail/local /var/backups/lunvex-mail/staging \
    && chown -R root:lunvex /app \
    && chmod 0755 /app /app/public /usr/local/bin/lunvex-app-entrypoint.sh \
    && chmod -R a+rX /app/public \
    && chmod 0750 /app/bin /app/src /app/migrations /etc/lunvex-mail /var/lib/lunvex-mail \
    && chmod -R 0750 /var/lib/lunvex-mail/storage /var/log/lunvex-mail \
    && chown -R lunvex:lunvex /var/lib/lunvex-mail /var/log/lunvex-mail \
    && chown root:lunvex /run/lunvex-mail && chmod 0770 /run/lunvex-mail \
    && chown -R lunvex-backup:lunvex /var/backups/lunvex-mail && chmod 2750 /var/backups/lunvex-mail /var/backups/lunvex-mail/local \
    && chown -R lunvex-backup:lunvex-backup /var/backups/lunvex-mail/staging /etc/lunvex-mail/rclone \
    && chmod 0700 /var/lib/lunvex-mail/sessions /var/backups/lunvex-mail/staging /etc/lunvex-mail/rclone \
    && php /app/bin/preflight.php --help >/dev/null

EXPOSE 9000 2424

LABEL org.opencontainers.image.source="https://github.com/taminum/lunvex-mail" \
      org.opencontainers.image.licenses="MIT" \
      org.opencontainers.image.description="Lunvex Mail PHP-FPM application, scheduler, LMTP ingest, and backup worker image"

ENTRYPOINT ["/usr/bin/tini", "--", "/usr/local/bin/lunvex-app-entrypoint.sh"]
CMD ["php-fpm"]
