# syntax=docker/dockerfile:1.7

FROM debian:bookworm-slim@sha256:e67eeead736ff7bbe258ef088bff683635c561b1fcfefad0806c1df4ab49ce0e

ARG GIT_COMMIT=release
ENV DEBIAN_FRONTEND=noninteractive

RUN apt-get update && apt-get upgrade -y --no-install-recommends && apt-get install -y --no-install-recommends \
        ca-certificates \
        gosu \
        openssl \
        php-cli \
        postfix \
        postfix-mysql \
        tini \
    && rm -rf /var/lib/apt/lists/*

RUN groupadd -r -g 1001 lunvex \
    && usermod -aG lunvex postfix \
    && mkdir -p /opt/lunvex-mail/bin /run/lunvex-mail /etc/postfix/tls /etc/letsencrypt \
    && chown root:lunvex /run/lunvex-mail && chmod 0770 /run/lunvex-mail

COPY bin/queue-probe.php /opt/lunvex-mail/bin/queue-probe.php
COPY deploy/docker/postfix/entrypoint.sh /usr/local/bin/lunvex-postfix-entrypoint.sh

RUN chmod 0755 /opt/lunvex-mail/bin/queue-probe.php /usr/local/bin/lunvex-postfix-entrypoint.sh \
    && php -l /opt/lunvex-mail/bin/queue-probe.php >/dev/null

EXPOSE 25

LABEL org.opencontainers.image.source="https://github.com/taminum/lunvex-mail" \
      org.opencontainers.image.licenses="MIT" \
      org.opencontainers.image.description="Lunvex Mail receive-only Postfix MX relay and queue-probe image"

ENTRYPOINT ["/usr/bin/tini", "--", "/usr/local/bin/lunvex-postfix-entrypoint.sh"]
