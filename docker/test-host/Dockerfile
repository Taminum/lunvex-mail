FROM ubuntu:24.04

ENV DEBIAN_FRONTEND=noninteractive

RUN apt-get update && apt-get install -y --no-install-recommends \
    ca-certificates \
    curl \
    mariadb-client \
    nginx \
    php8.3-cli \
    php8.3-fpm \
    php8.3-intl \
    php8.3-mbstring \
    php8.3-mysql \
    php8.3-xml \
    postfix \
    postfix-mysql \
    supervisor \
    && rm -rf /var/lib/apt/lists/*

RUN useradd --system --home-dir /var/lib/lunvex-mail --shell /usr/sbin/nologin lunvex || true \
    && mkdir -p /var/lib/lunvex-mail/storage /var/lib/lunvex-mail/sessions /var/log/lunvex-mail /var/backups/lunvex-mail /etc/lunvex-mail /run/php \
    && chown -R lunvex:lunvex /var/lib/lunvex-mail /var/log/lunvex-mail /var/backups/lunvex-mail \
    && chmod 0750 /var/lib/lunvex-mail /var/lib/lunvex-mail/storage \
    && chmod 0700 /var/lib/lunvex-mail/sessions

COPY docker/test-host/entrypoint.sh /usr/local/bin/lunvex-test-entrypoint.sh
RUN chmod +x /usr/local/bin/lunvex-test-entrypoint.sh

EXPOSE 80 25

ENTRYPOINT ["/usr/local/bin/lunvex-test-entrypoint.sh"]
