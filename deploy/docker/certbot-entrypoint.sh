#!/bin/sh
set -eu

# Automatic ACME certificate lifecycle for Lunvex Mail (web host + MX host)
# Uses HTTP-01 webroot (/var/www/acme) served by web container without sharing docker.sock.

WEB_HOST="${LUNVEX_WEB_HOST:?LUNVEX_WEB_HOST is required}"
MAIL_HOST="${MAIL_HOST:?MAIL_HOST is required}"
EMAIL="${LUNVEX_ACME_EMAIL:-}"

DOMAINS_ARGS="-d ${WEB_HOST}"
if [ "${MAIL_HOST}" != "${WEB_HOST}" ]; then
    DOMAINS_ARGS="${DOMAINS_ARGS} -d ${MAIL_HOST}"
fi

EMAIL_FLAG="--register-unsafely-without-email"
if [ -n "${EMAIL}" ]; then
    EMAIL_FLAG="--email ${EMAIL}"
fi

if [ ! -f "/etc/letsencrypt/live/${WEB_HOST}/fullchain.pem" ]; then
    echo "[certbot] Requesting initial TLS certificate for ${WEB_HOST} (${MAIL_HOST})..."
    certbot certonly --webroot -w /var/www/acme \
        ${DOMAINS_ARGS} \
        --cert-name "${WEB_HOST}" \
        --key-type ecdsa \
        --non-interactive \
        --agree-tos \
        ${EMAIL_FLAG}
fi

trap 'exit 0' TERM INT

while :; do
    echo "[certbot] Checking certificate renewal..."
    certbot renew --webroot -w /var/www/acme --non-interactive || echo "[certbot] renew returned non-zero; retrying next cycle." >&2
    # Sleep in short chunks so SIGTERM exits cleanly
    i=0
    while [ "$i" -lt 43200 ]; do
        sleep 5
        i=$((i + 5))
    done
done
