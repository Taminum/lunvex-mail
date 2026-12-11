#!/usr/bin/env bash
set -euo pipefail

# Wait for MariaDB container readiness
until mariadb-admin ping -h"${DB_HOST:-db}" -uroot -p"${DB_ROOT_PASSWORD:-test-root-password}" --silent; do
    sleep 1
done

# Configure database and main app user first so migrations can create tables/views
mariadb -h"${DB_HOST:-db}" -uroot -p"${DB_ROOT_PASSWORD:-test-root-password}" <<SQL
CREATE DATABASE IF NOT EXISTS ${DB_NAME:-lunvex_mail} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${DB_USER:-lunvex_app}'@'%' IDENTIFIED BY '${DB_PASSWORD:-test-app-password}';
GRANT ALL PRIVILEGES ON ${DB_NAME:-lunvex_mail}.* TO '${DB_USER:-lunvex_app}'@'%';
FLUSH PRIVILEGES;
SQL

# Write runtime .env outside webroot
cat >/etc/lunvex-mail/.env <<EOF
APP_ENV=testing
APP_DEBUG=false
APP_URL=${APP_URL:-http://temp.example.test}
APP_SECRET=${APP_SECRET:-0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef}
MAIL_PRIMARY_DOMAIN=${MAIL_PRIMARY_DOMAIN:-example.test}
MAIL_HOST=${MAIL_HOST:-mail.example.test}
DB_HOST=${DB_HOST:-db}
DB_PORT=3306
DB_NAME=${DB_NAME:-lunvex_mail}
DB_USER=${DB_USER:-lunvex_app}
DB_PASSWORD=${DB_PASSWORD:-test-app-password}
INGEST_DB_USER=${INGEST_DB_USER:-lunvex_ingest}
INGEST_DB_PASSWORD=${INGEST_DB_PASSWORD:-test-ingest-password}
STORAGE_PATH=/var/lib/lunvex-mail/storage
BACKUPS_PATH=/var/backups/lunvex-mail
LOG_PATH=/var/log/lunvex-mail
MAX_MESSAGE_BYTES=10485760
MAX_ATTACHMENT_BYTES=2097152
MAX_ATTACHMENTS_PER_MESSAGE=20
MAX_MIME_PARTS=100
MAX_MIME_DEPTH=12
MAX_STORAGE_BYTES=536870912
DISK_RESERVE_BYTES=67108864
DISK_RESERVE_MIN_BYTES=16777216
STORE_RAW_EML=true
DEFAULT_TTL_PRESET=24h
ALLOW_RANDOM_ADDRESS_GENERATION=true
LOGIN_MAX_ATTEMPTS=5
LOGIN_LOCKOUT_SECONDS=60
SESSION_NAME=lunvex_sid
SESSION_TTL_SECONDS=86400
SESSION_COOKIE_SECURE=false
SESSION_COOKIE_SAMESITE=Lax
EOF

chown root:lunvex /etc/lunvex-mail/.env
chmod 0640 /etc/lunvex-mail/.env

mkdir -p /var/lib/lunvex-mail/storage /var/lib/lunvex-mail/sessions /var/log/lunvex-mail /var/backups/lunvex-mail/local /var/backups/lunvex-mail/staging /etc/lunvex-mail/rclone
chown -R lunvex:lunvex /var/lib/lunvex-mail /var/log/lunvex-mail
chown -R lunvex-backup:lunvex /var/backups/lunvex-mail
chown -R lunvex-backup:lunvex-backup /var/backups/lunvex-mail/staging /etc/lunvex-mail/rclone
chmod 0750 /var/lib/lunvex-mail /var/lib/lunvex-mail/storage
chmod 2750 /var/backups/lunvex-mail /var/backups/lunvex-mail/local
chmod 0700 /var/lib/lunvex-mail/sessions /var/backups/lunvex-mail/staging /etc/lunvex-mail/rclone

export LUNVEX_ENV_FILE=/etc/lunvex-mail/.env

# Run idempotent migrations BEFORE least-privilege table/view grants
php /app/bin/migrate.php

mariadb -h"${DB_HOST:-db}" -uroot -p"${DB_ROOT_PASSWORD:-test-root-password}" <<SQL
CREATE USER IF NOT EXISTS '${INGEST_DB_USER:-lunvex_ingest}'@'%' IDENTIFIED BY '${INGEST_DB_PASSWORD:-test-ingest-password}';
GRANT SELECT ON ${DB_NAME:-lunvex_mail}.mail_domains TO '${INGEST_DB_USER:-lunvex_ingest}'@'%';
GRANT SELECT ON ${DB_NAME:-lunvex_mail}.mail_addresses TO '${INGEST_DB_USER:-lunvex_ingest}'@'%';
GRANT SELECT ON ${DB_NAME:-lunvex_mail}.owner_domain_permissions TO '${INGEST_DB_USER:-lunvex_ingest}'@'%';
GRANT SELECT ON ${DB_NAME:-lunvex_mail}.v_ingest_account_state TO '${INGEST_DB_USER:-lunvex_ingest}'@'%';
GRANT SELECT, INSERT ON ${DB_NAME:-lunvex_mail}.messages TO '${INGEST_DB_USER:-lunvex_ingest}'@'%';
GRANT INSERT ON ${DB_NAME:-lunvex_mail}.message_attachments TO '${INGEST_DB_USER:-lunvex_ingest}'@'%';
GRANT SELECT ON ${DB_NAME:-lunvex_mail}.system_policies TO '${INGEST_DB_USER:-lunvex_ingest}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON ${DB_NAME:-lunvex_mail}.storage_usage_counters TO '${INGEST_DB_USER:-lunvex_ingest}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON ${DB_NAME:-lunvex_mail}.owner_storage_usage_counters TO '${INGEST_DB_USER:-lunvex_ingest}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON ${DB_NAME:-lunvex_mail}.storage_reservations TO '${INGEST_DB_USER:-lunvex_ingest}'@'%';
GRANT INSERT ON ${DB_NAME:-lunvex_mail}.system_events TO '${INGEST_DB_USER:-lunvex_ingest}'@'%';
GRANT SELECT ON ${DB_NAME:-lunvex_mail}.spam_list_entries TO '${INGEST_DB_USER:-lunvex_ingest}'@'%';
GRANT SELECT, UPDATE ON ${DB_NAME:-lunvex_mail}.spam_rules TO '${INGEST_DB_USER:-lunvex_ingest}'@'%';
CREATE USER IF NOT EXISTS '${POSTFIX_DB_USER:-lunvex_postfix}'@'%' IDENTIFIED BY '${POSTFIX_DB_PASSWORD:-test-postfix-password}';
GRANT SELECT ON ${DB_NAME:-lunvex_mail}.v_active_postfix_domains TO '${POSTFIX_DB_USER:-lunvex_postfix}'@'%';
GRANT SELECT ON ${DB_NAME:-lunvex_mail}.v_active_postfix_recipients TO '${POSTFIX_DB_USER:-lunvex_postfix}'@'%';
FLUSH PRIVILEGES;
SQL

if [[ -n "${TEST_OWNER_PASSWORD:-}" ]]; then
    php /app/bin/owner.php --username="${TEST_OWNER_USERNAME:-owner}" --password="${TEST_OWNER_PASSWORD}"
fi

# Configure PHP-FPM isolated pool with mail() disabled
cat >/etc/php/8.3/fpm/pool.d/www.conf <<'EOF'
[lunvex-mail]
user = lunvex
group = lunvex
listen = /run/php/lunvex-mail-fpm.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = dynamic
pm.max_children = 8
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
php_admin_value[disable_functions] = mail,exec,passthru,shell_exec,system,proc_open,popen,pcntl_exec
php_admin_flag[allow_url_fopen] = off
php_admin_flag[expose_php] = off
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = on
php_admin_value[error_log] = /var/log/lunvex-mail/php-fpm.log
php_admin_value[session.save_path] = /var/lib/lunvex-mail/sessions
php_admin_value[open_basedir] = /app:/etc/lunvex-mail:/var/lib/lunvex-mail:/var/backups/lunvex-mail:/tmp
EOF

# Configure Nginx (HTTP test server + second vhost check + strict internal block)
rm -f /etc/nginx/sites-enabled/default
cat >/etc/nginx/sites-enabled/00-default.conf <<'EOF'
server {
    listen 80 default_server;
    server_name _;
    return 444;
}
EOF

cat >/etc/nginx/sites-enabled/lunvex-mail.conf <<'EOF'
server {
    listen 80;
    server_name localhost 127.0.0.1 temp.example.test;

    root /app/public;
    index index.php;
    client_max_body_size 1m;
    server_tokens off;

    add_header X-Content-Type-Options "nosniff" always;
    add_header X-Frame-Options "DENY" always;
    add_header Referrer-Policy "no-referrer" always;

    location ~ /\. {
        return 404;
    }

    location ~* ^/assets/ {
        expires 7d;
        add_header Cache-Control "public, max-age=604800";
        add_header X-Content-Type-Options "nosniff" always;
        try_files $uri =404;
    }

    location = /manifest.webmanifest {
        default_type application/manifest+json;
        try_files $uri =404;
    }

    location = /sw.js {
        default_type application/javascript;
        add_header Cache-Control "no-cache, max-age=0";
        try_files $uri =404;
    }

    location = /api {
        try_files /nonexistent /api.php$is_args$args;
    }

    location ^~ /api/ {
        try_files /nonexistent /api.php$is_args$args;
    }

    location ^~ /downloads/extensions/ {
        autoindex off;
        types {
            application/x-xpinstall xpi;
            application/zip zip;
            application/json json;
        }
        default_type application/octet-stream;
        add_header Cache-Control "no-cache";
        add_header X-Content-Type-Options "nosniff" always;
        add_header X-Frame-Options "DENY" always;
        add_header Referrer-Policy "no-referrer" always;
        try_files $uri =404;
    }

    location = / {
        try_files /nonexistent /index.php$is_args$args;
    }

    location / {
        return 404;
    }

    location ~ ^/(index|api)\.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param LUNVEX_ENV_FILE /etc/lunvex-mail/.env;
        fastcgi_pass unix:/run/php/lunvex-mail-fpm.sock;
        fastcgi_read_timeout 30s;
        fastcgi_hide_header X-Content-Type-Options;
        fastcgi_hide_header X-Frame-Options;
        fastcgi_hide_header Referrer-Policy;
    }

    location ~ \.php$ {
        return 404;
    }
}
EOF

mkdir -p /var/www/site2
echo 'site2-ok' >/var/www/site2/index.html
cat >/etc/nginx/sites-enabled/site2-test.conf <<'EOF'
server {
    listen 80;
    server_name site2.example.test;
    root /var/www/site2;
    location / {
        try_files $uri /index.html;
    }
}
EOF

# Configure Postfix with MariaDB multi-domain & recipient lookups and lunvex_pipe delivery
cat >/etc/postfix/lunvex-mysql-domains.cf <<EOF
user = ${POSTFIX_DB_USER:-lunvex_postfix}
password = ${POSTFIX_DB_PASSWORD:-test-postfix-password}
hosts = ${DB_HOST:-db}
dbname = ${DB_NAME:-lunvex_mail}
query = SELECT domain FROM v_active_postfix_domains WHERE domain = '%s' LIMIT 1
EOF
chown root:postfix /etc/postfix/lunvex-mysql-domains.cf
chmod 0640 /etc/postfix/lunvex-mysql-domains.cf

cat >/etc/postfix/lunvex-mysql-recipients.cf <<EOF
user = ${POSTFIX_DB_USER:-lunvex_postfix}
password = ${POSTFIX_DB_PASSWORD:-test-postfix-password}
hosts = ${DB_HOST:-db}
dbname = ${DB_NAME:-lunvex_mail}
query = SELECT full_address FROM v_active_postfix_recipients WHERE full_address = '%s' LIMIT 1
EOF
chown root:postfix /etc/postfix/lunvex-mysql-recipients.cf
chmod 0640 /etc/postfix/lunvex-mysql-recipients.cf

cat >/etc/postfix/lunvex-local-aliases <<EOF
postmaster@${MAIL_PRIMARY_DOMAIN:-example.test} postmaster
EOF
postmap /etc/postfix/lunvex-local-aliases

postconf -e "myhostname = ${MAIL_HOST:-mail.example.test}"
postconf -e "mydomain = ${MAIL_PRIMARY_DOMAIN:-example.test}"
postconf -e 'myorigin = $mydomain'
postconf -e 'mydestination = localhost'
postconf -e 'inet_interfaces = all'
postconf -e 'inet_protocols = ipv4'
postconf -e 'mynetworks = 127.0.0.0/8 [::1]/128 172.16.0.0/12 192.168.0.0/16 10.0.0.0/8'
postconf -e 'smtpd_relay_restrictions = reject_unauth_destination'
postconf -e 'smtpd_recipient_restrictions = reject_unauth_destination'
postconf -e 'virtual_mailbox_domains = mysql:/etc/postfix/lunvex-mysql-domains.cf'
postconf -e 'virtual_mailbox_maps = mysql:/etc/postfix/lunvex-mysql-recipients.cf'
postconf -e 'virtual_alias_maps = hash:/etc/postfix/lunvex-local-aliases'
postconf -e 'virtual_transport = lunvex_pipe:'
postconf -e 'lunvex_pipe_destination_recipient_limit = 1'
postconf -e 'default_transport = error:Outbound mail delivery is disabled'
postconf -e 'relay_transport = error:Outbound mail relaying is disabled'
postconf -e 'message_size_limit = 10485760'
postconf -e 'disable_vrfy_command = yes'
postconf -F '*/*/chroot = n'
# Ensure Docker DNS lookups work cleanly

if ! grep -q '^lunvex_pipe ' /etc/postfix/master.cf; then
    cat >>/etc/postfix/master.cf <<'EOF'
lunvex_pipe unix  -       n       n       -       8       pipe
  flags=FRq user=lunvex argv=/usr/bin/env LUNVEX_ENV_FILE=/etc/lunvex-mail/.env /usr/bin/php /app/bin/ingest.php --recipient=${recipient} --sender=${sender}
EOF
fi

nginx -t
php-fpm8.3 -t

cat >/etc/supervisor/conf.d/lunvex.conf <<'EOF'
[supervisord]
nodaemon=true
user=root

[program:php-fpm]
command=/usr/sbin/php-fpm8.3 -F
autorestart=true

[program:nginx]
command=/usr/sbin/nginx -g "daemon off;"
autorestart=true

[program:postfix]
command=/usr/sbin/postfix start-fg
autorestart=true
EOF

exec /usr/bin/supervisord -c /etc/supervisor/conf.d/lunvex.conf
