#!/usr/bin/env bash
set -euo pipefail

read_secret_file() {
    local var_name="$1"
    local file_var="${var_name}_FILE"
    local val="${!var_name:-}"
    local fpath="${!file_var:-}"
    if [[ -n "$val" ]]; then
        printf '%s' "$val"
        return 0
    fi
    if [[ -n "$fpath" && -r "$fpath" ]]; then
        tr -d '\r\n' < "$fpath"
        return 0
    fi
    return 1
}

MAIL_HOST="${MAIL_HOST:-mail.example.test}"
PRIMARY_DOMAIN="${MAIL_PRIMARY_DOMAIN:-example.test}"
DB_HOST="${DB_HOST:-db}"
DB_PORT="${DB_PORT:-3306}"
DB_NAME="${DB_NAME:-lunvex_mail}"
POSTFIX_DB_USER="${POSTFIX_DB_USER:-lunvex_postfix}"
POSTFIX_DB_PASS="$(read_secret_file POSTFIX_DB_PASSWORD)"
LMTP_TARGET="${LUNVEX_LMTP_TARGET:-ingest:2424}"
MAX_MSG_BYTES="${MAX_MESSAGE_BYTES:-10485760}"
QUEUE_PROBE_PATH="${POSTFIX_QUEUE_PROBE_PATH:-/run/lunvex-mail/postfix-queue.json}"
TLS_MAIL_CERT_DIR="${LUNVEX_TLS_MAIL_CERT_DIR:-$MAIL_HOST}"
LE_CERT="/etc/letsencrypt/live/${TLS_MAIL_CERT_DIR}/fullchain.pem"
LE_KEY="/etc/letsencrypt/live/${TLS_MAIL_CERT_DIR}/privkey.pem"
FALLBACK_CERT="/etc/postfix/tls/bootstrap.crt"
FALLBACK_KEY="/etc/postfix/tls/bootstrap.key"

mkdir -p /run/lunvex-mail /etc/postfix/tls /var/spool/postfix
chown root:lunvex /run/lunvex-mail
chmod 0770 /run/lunvex-mail

# Ensure local snakeoil/bootstrap certificate exists so Postfix can always boot cleanly before ACME issuance
if [[ ! -r "$FALLBACK_CERT" || ! -r "$FALLBACK_KEY" ]]; then
    openssl req -x509 -newkey rsa:2048 -nodes -days 30 \
        -subj "/CN=${MAIL_HOST}" \
        -keyout "$FALLBACK_KEY" -out "$FALLBACK_CERT" >/dev/null 2>&1
    chmod 0600 "$FALLBACK_KEY"
    chmod 0644 "$FALLBACK_CERT"
fi

current_le_hash() {
    if [[ -r "$LE_CERT" && -r "$LE_KEY" ]]; then
        sha256sum "$LE_CERT" "$LE_KEY" 2>/dev/null | sha256sum | awk '{print $1}'
    else
        echo "none"
    fi
}

apply_tls_cert() {
    local cert="$FALLBACK_CERT"
    local key="$FALLBACK_KEY"
    if [[ -r "$LE_CERT" && -r "$LE_KEY" ]]; then
        cert="$LE_CERT"
        key="$LE_KEY"
    fi
    postconf -e "smtpd_tls_cert_file = ${cert}"
    postconf -e "smtpd_tls_key_file = ${key}"
}

# MariaDB virtual domain and recipient map lookups (read-only SQL views)
cat >/etc/postfix/lunvex-mysql-domains.cf <<EOF
user = ${POSTFIX_DB_USER}
password = ${POSTFIX_DB_PASS}
hosts = ${DB_HOST}:${DB_PORT}
dbname = ${DB_NAME}
query = SELECT domain FROM v_active_postfix_domains WHERE domain = '%s'
EOF

cat >/etc/postfix/lunvex-mysql-recipients.cf <<EOF
user = ${POSTFIX_DB_USER}
password = ${POSTFIX_DB_PASS}
hosts = ${DB_HOST}:${DB_PORT}
dbname = ${DB_NAME}
query = SELECT full_address FROM v_active_postfix_recipients WHERE full_address = '%s'
EOF

chown root:postfix /etc/postfix/lunvex-mysql-domains.cf /etc/postfix/lunvex-mysql-recipients.cf
chmod 0640 /etc/postfix/lunvex-mysql-domains.cf /etc/postfix/lunvex-mysql-recipients.cf

cat >/etc/postfix/lunvex-local-aliases <<EOF
postmaster@${PRIMARY_DOMAIN}  postmaster
abuse@${PRIMARY_DOMAIN}       abuse
EOF
postmap /etc/postfix/lunvex-local-aliases

# Configure receive-only Postfix delegating delivery via internal LMTP transport
postconf -e "myhostname = ${MAIL_HOST}"
postconf -e "mydomain = ${PRIMARY_DOMAIN}"
postconf -e 'myorigin = $mydomain'
postconf -e "mydestination = localhost"
postconf -e "inet_interfaces = all"
postconf -e "inet_protocols = ipv4"
postconf -e "mynetworks ="
postconf -e "smtpd_relay_restrictions = reject_unauth_destination"
postconf -e "smtpd_recipient_restrictions = reject_non_fqdn_recipient, reject_unknown_recipient_domain, reject_unauth_destination, reject_unlisted_recipient"
postconf -e "virtual_mailbox_domains = mysql:/etc/postfix/lunvex-mysql-domains.cf"
postconf -e "virtual_mailbox_maps = mysql:/etc/postfix/lunvex-mysql-recipients.cf"
postconf -e "virtual_alias_maps = hash:/etc/postfix/lunvex-local-aliases"
postconf -e "virtual_transport = lmtp:inet:${LMTP_TARGET}"
postconf -e "lmtp_destination_recipient_limit = 1"
postconf -e "default_transport = error:Outbound mail delivery is disabled on this receive-only host"
postconf -e "relay_transport = error:Outbound mail relaying is disabled"
postconf -e "message_size_limit = ${MAX_MSG_BYTES}"
postconf -e "mailbox_size_limit = 0"
postconf -e "smtpd_recipient_limit = 20"
postconf -e "smtpd_error_sleep_time = 2s"
postconf -e "smtpd_soft_error_limit = 5"
postconf -e "smtpd_hard_error_limit = 10"
postconf -e "disable_vrfy_command = yes"
postconf -e "smtpd_helo_required = yes"
postconf -e "smtpd_tls_security_level = may"
postconf -e "smtpd_tls_protocols = >=TLSv1.2"
postconf -e "smtpd_tls_loglevel = 1"
postconf -e "maillog_file = /dev/stdout"

# Disable chroot on smtpd/cleanup/proxymap inside minimal container if needed for DNS/mysql
postconf -F '*/*/chroot = n'

LAST_TLS_HASH="$(current_le_hash)"
apply_tls_cert
postfix check

# Wait briefly for MariaDB so initial queue-probe and smtpd maps start cleanly
for _ in $(seq 1 30); do
    if php -r '$s=@fsockopen($argv[1],(int)$argv[2],$e,$er,2.0); if(is_resource($s)){fclose($s);exit(0);} exit(1);' "$DB_HOST" "$DB_PORT" 2>/dev/null; then
        break
    fi
    sleep 1
done

(
    # Wait briefly for postfix master/showq to open sockets after exec postfix start-fg
    for _ in $(seq 1 15); do
        if postfix status >/dev/null 2>&1; then
            break
        fi
        sleep 1
    done
    sleep 1
    gosu postfix:lunvex php /opt/lunvex-mail/bin/queue-probe.php --output="$QUEUE_PROBE_PATH" >/dev/null 2>&1 || true

    while true; do
        sleep 25
        gosu postfix:lunvex php /opt/lunvex-mail/bin/queue-probe.php --output="$QUEUE_PROBE_PATH" >/dev/null 2>&1 || true
        next_h="$(current_le_hash)"
        if [[ "$next_h" != "$LAST_TLS_HASH" ]]; then
            echo "[postfix] Detected TLS certificate change, reloading Postfix..."
            apply_tls_cert
            if postfix check >/dev/null 2>&1; then
                postfix reload >/dev/null 2>&1 || true
                LAST_TLS_HASH="$next_h"
            fi
        fi
    done
) &
BG_PID=$!
trap 'kill "$BG_PID" 2>/dev/null || true' EXIT TERM INT

exec postfix start-fg
