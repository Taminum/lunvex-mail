# syntax=docker/dockerfile:1.7

FROM nginx:1.27-alpine3.21@sha256:65645c7bb6a0661892a8b03b89d0743208a18dd2f3f17a54ef4b76fb8e2f2a10

ARG GIT_COMMIT=release

RUN apk upgrade --no-cache && apk add --no-cache bash openssl \
    && rm -f /etc/nginx/conf.d/default.conf

COPY public /app/public
COPY deploy/docker/web/templates /etc/nginx/lunvex-templates
COPY deploy/docker/web/entrypoint.sh /usr/local/bin/lunvex-web-entrypoint.sh

RUN find /app/public/downloads/extensions -mindepth 1 ! -name '.gitkeep' -delete \
    && find /app/public -name '*.php' -delete \
    && mkdir -p /var/www/acme/.well-known/acme-challenge /etc/letsencrypt \
    && chmod 0755 /app /app/public /usr/local/bin/lunvex-web-entrypoint.sh \
    && chmod -R a+rX /app/public /var/www/acme

EXPOSE 80 443

LABEL org.opencontainers.image.source="https://github.com/taminum/lunvex-mail" \
      org.opencontainers.image.licenses="MIT" \
      org.opencontainers.image.description="Lunvex Mail hardened Nginx edge and TLS watcher image"

ENTRYPOINT ["/usr/local/bin/lunvex-web-entrypoint.sh"]
