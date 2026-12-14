#!/usr/bin/env bash
set -euo pipefail

CMD="${1:-php-fpm}"
shift || true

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

init_app_dirs() {
    mkdir -p /var/lib/lunvex-mail/storage /var/lib/lunvex-mail/sessions /var/log/lunvex-mail /run/lunvex-mail
    chown -R lunvex:lunvex /var/lib/lunvex-mail /var/log/lunvex-mail
    chmod 0750 /var/lib/lunvex-mail /var/lib/lunvex-mail/storage /var/log/lunvex-mail
    chmod 0700 /var/lib/lunvex-mail/sessions
    chown root:lunvex /run/lunvex-mail
    chmod 0770 /run/lunvex-mail
}

init_backup_dirs() {
    mkdir -p /var/backups/lunvex-mail/local /var/backups/lunvex-mail/staging /etc/lunvex-mail/rclone /run/lunvex-mail
    chown -R lunvex-backup:lunvex /var/backups/lunvex-mail
    chmod 2750 /var/backups/lunvex-mail /var/backups/lunvex-mail/local
    chown -R lunvex-backup:lunvex-backup /var/backups/lunvex-mail/staging /etc/lunvex-mail/rclone
    chmod 0700 /var/backups/lunvex-mail/staging /etc/lunvex-mail/rclone
    chown root:lunvex /run/lunvex-mail
    chmod 0770 /run/lunvex-mail
}

# Stages mounted read-only /run/secrets/* files (which Docker binds with host ownership)
# into a per-container root:lunvex (0750/0440) directory without weakening host 0600 permissions.
stage_runtime_secrets() {
    mkdir -p /run/lunvex-secrets
    chown root:lunvex /run/lunvex-secrets
    chmod 0750 /run/lunvex-secrets

    local var_name file_var src_path base dst_path
    for var_name in APP_SECRET DB_PASSWORD INGEST_DB_PASSWORD DEMO_OWNER_PASSWORD; do
        file_var="${var_name}_FILE"
        src_path="${!file_var:-}"
        if [[ -n "$src_path" && -r "$src_path" ]]; then
            base="$(basename "$src_path")"
            dst_path="/run/lunvex-secrets/${base}"
            tr -d '\r\n' < "$src_path" > "$dst_path"
            chown root:lunvex "$dst_path"
            chmod 0440 "$dst_path"
            export "${file_var}=${dst_path}"
        fi
    done
}

wait_for_db_port() {
    local host="${DB_HOST:-db}"
    local port="${DB_PORT:-3306}"
    for _ in $(seq 1 60); do
        if php -r '
            $s = @fsockopen($argv[1], (int)$argv[2], $e, $err, 2.0);
            if (is_resource($s)) { fclose($s); exit(0); }
            exit(1);
        ' "$host" "$port" 2>/dev/null; then
            return 0
        fi
        sleep 1
    done
    echo "Timed out waiting for MariaDB at ${host}:${port}" >&2
    return 1
}

sql_escape() {
    printf "%s" "$1" | sed "s/'/''/g"
}

run_migrate_with_isolated_role() {
    local db_host="${DB_HOST:-db}"
    local db_port="${DB_PORT:-3306}"
    local db_name="${DB_NAME:-lunvex_mail}"
    local app_user="${DB_USER:-lunvex_app}"
    local ingest_user="${INGEST_DB_USER:-lunvex_ingest}"
    local postfix_user="${POSTFIX_DB_USER:-lunvex_postfix}"
    local migrator_user="${MIGRATOR_DB_USER:-lunvex_migrator}"

    local root_pass app_pass ingest_pass postfix_pass migrator_pass
    root_pass="$(read_secret_file MARIADB_ROOT_PASSWORD)"
    app_pass="$(read_secret_file DB_PASSWORD)"
    ingest_pass="$(read_secret_file INGEST_DB_PASSWORD)"
    postfix_pass="$(read_secret_file POSTFIX_DB_PASSWORD)"
    migrator_pass="$(php -r 'echo bin2hex(random_bytes(24));')"

    echo "[migrate] Waiting for MariaDB..."
    until MYSQL_PWD="${root_pass}" mariadb-admin ping -h"${db_host}" -P"${db_port}" -uroot --silent >/dev/null 2>&1; do
        sleep 1
    done

    local app_pass_esc ingest_pass_esc postfix_pass_esc migrator_pass_esc
    app_pass_esc="$(sql_escape "$app_pass")"
    ingest_pass_esc="$(sql_escape "$ingest_pass")"
    postfix_pass_esc="$(sql_escape "$postfix_pass")"
    migrator_pass_esc="$(sql_escape "$migrator_pass")"

    # Global trap state (EXIT fires outside local scope on error)
    _TRAP_DB_HOST="$db_host"
    _TRAP_DB_PORT="$db_port"
    _TRAP_MIGRATOR_USER="$migrator_user"
    _TRAP_ROOT_PASS="$root_pass"

    # Always revoke and lock temporary migrator privileges on EXIT (including migration failure)
    cleanup_migrator_ddl() {
        if [[ -n "${_TRAP_ROOT_PASS:-}" && -n "${_TRAP_DB_HOST:-}" ]]; then
            MYSQL_PWD="${_TRAP_ROOT_PASS}" mariadb -h"${_TRAP_DB_HOST}" -P"${_TRAP_DB_PORT:-3306}" -uroot >/dev/null 2>&1 <<SQL || true
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '${_TRAP_MIGRATOR_USER}'@'%';
ALTER USER IF EXISTS '${_TRAP_MIGRATOR_USER}'@'%' ACCOUNT LOCK;
FLUSH PRIVILEGES;
SQL
        fi
    }
    trap cleanup_migrator_ddl EXIT INT TERM

    echo "[migrate] Provisioning database, runtime CRUD user, and temporary locked migrator..."
    MYSQL_PWD="${root_pass}" mariadb -h"${db_host}" -P"${db_port}" -uroot <<SQL
CREATE DATABASE IF NOT EXISTS \`${db_name}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- 1. Runtime app user gets CRUD ONLY (never DDL)
CREATE USER IF NOT EXISTS '${app_user}'@'%' IDENTIFIED BY '${app_pass_esc}';
ALTER USER '${app_user}'@'%' IDENTIFIED BY '${app_pass_esc}';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${db_name}\`.* TO '${app_user}'@'%';

-- 2. Dedicated migrator user granted temporary DDL strictly for this run
CREATE USER IF NOT EXISTS '${migrator_user}'@'%' IDENTIFIED BY '${migrator_pass_esc}';
ALTER USER '${migrator_user}'@'%' IDENTIFIED BY '${migrator_pass_esc}' ACCOUNT UNLOCK;
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW
  ON \`${db_name}\`.* TO '${migrator_user}'@'%';
FLUSH PRIVILEGES;
SQL

    echo "[migrate] Running bin/migrate.php under ${migrator_user}..."
    stage_runtime_secrets
    env DB_USER="${migrator_user}" DB_PASSWORD="${migrator_pass}" DB_PASSWORD_FILE="" \
        gosu lunvex:lunvex php /app/bin/migrate.php

    echo "[migrate] Rebinding SQL SECURITY DEFINER views to ${app_user}..."
    MYSQL_PWD="${root_pass}" php -r '
        $pdo = new PDO(
            sprintf("mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4", $argv[1], (int)$argv[2], $argv[3]),
            "root",
            getenv("MYSQL_PWD") ?: "",
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $migrator = $argv[4];
        $appUser = $argv[5];
        $stmt = $pdo->prepare("SELECT TABLE_NAME, VIEW_DEFINITION FROM information_schema.VIEWS WHERE TABLE_SCHEMA = :s AND DEFINER LIKE :d");
        $stmt->execute(["s" => $argv[3], "d" => $migrator . "@%"]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = "`" . str_replace("`", "``", (string)$row["TABLE_NAME"]) . "`";
            $def = (string)$row["VIEW_DEFINITION"];
            $appSql = $pdo->quote($appUser);
            $pdo->exec("CREATE OR REPLACE DEFINER = {$appSql}@\x27%\x27 SQL SECURITY DEFINER VIEW {$name} AS {$def}");
        }
    ' "${db_host}" "${db_port}" "${db_name}" "${migrator_user}" "${app_user}"

    echo "[migrate] Revoking migrator DDL and updating least-privilege ingest & postfix accounts..."
    cleanup_migrator_ddl
    trap - EXIT INT TERM

    MYSQL_PWD="${root_pass}" mariadb -h"${db_host}" -P"${db_port}" -uroot <<SQL
CREATE USER IF NOT EXISTS '${ingest_user}'@'%' IDENTIFIED BY '${ingest_pass_esc}';
ALTER USER '${ingest_user}'@'%' IDENTIFIED BY '${ingest_pass_esc}';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '${ingest_user}'@'%';
GRANT SELECT ON \`${db_name}\`.mail_domains TO '${ingest_user}'@'%';
GRANT SELECT ON \`${db_name}\`.mail_addresses TO '${ingest_user}'@'%';
GRANT SELECT ON \`${db_name}\`.owner_domain_permissions TO '${ingest_user}'@'%';
GRANT SELECT ON \`${db_name}\`.v_ingest_account_state TO '${ingest_user}'@'%';
GRANT SELECT, INSERT ON \`${db_name}\`.messages TO '${ingest_user}'@'%';
GRANT INSERT ON \`${db_name}\`.message_attachments TO '${ingest_user}'@'%';
GRANT SELECT ON \`${db_name}\`.system_policies TO '${ingest_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${db_name}\`.storage_usage_counters TO '${ingest_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${db_name}\`.owner_storage_usage_counters TO '${ingest_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${db_name}\`.storage_reservations TO '${ingest_user}'@'%';
GRANT INSERT ON \`${db_name}\`.system_events TO '${ingest_user}'@'%';
GRANT SELECT ON \`${db_name}\`.spam_list_entries TO '${ingest_user}'@'%';
GRANT SELECT, UPDATE ON \`${db_name}\`.spam_rules TO '${ingest_user}'@'%';

CREATE USER IF NOT EXISTS '${postfix_user}'@'%' IDENTIFIED BY '${postfix_pass_esc}';
ALTER USER '${postfix_user}'@'%' IDENTIFIED BY '${postfix_pass_esc}';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '${postfix_user}'@'%';
GRANT SELECT ON \`${db_name}\`.v_active_postfix_domains TO '${postfix_user}'@'%';
GRANT SELECT ON \`${db_name}\`.v_active_postfix_recipients TO '${postfix_user}'@'%';

FLUSH PRIVILEGES;
SQL
    MYSQL_PWD="${root_pass}" mariadb -h"${db_host}" -P"${db_port}" -uroot -Nse "SHOW GRANTS FOR '${app_user}'@'%'; SHOW GRANTS FOR '${migrator_user}'@'%';" \
        | sed -E "s/IDENTIFIED BY PASSWORD '[^']*'/IDENTIFIED BY PASSWORD '[REDACTED]'/g"
    echo "[migrate] Completed cleanly."
}

run_demo_seed() {
    init_app_dirs
    stage_runtime_secrets
    wait_for_db_port
    local owner_user="${DEMO_OWNER_USER:-owner}"
    local owner_pass
    owner_pass="$(read_secret_file DEMO_OWNER_PASSWORD)"

    if ! php -r '
        require "/app/vendor/autoload.php";
        $cfg = LunvexMail\Bootstrap::loadConfig();
        $pdo = LunvexMail\Bootstrap::createAppPdo($cfg);
        echo (int)$pdo->query("SELECT COUNT(*) FROM owners")->fetchColumn();
    ' | grep -qx '0'; then
        echo "[demo-seed] Demo data already initialized; skipping seed."
        return 0
    fi

    echo "[demo-seed] Creating demo owner, sample addresses, and synthetic OTP messages..."
    printf '%s\n' "${owner_pass}" | gosu lunvex:lunvex php /app/bin/owner.php --username="${owner_user}" >/dev/null

    gosu lunvex:lunvex php <<'EOPHP'
<?php
require "/app/vendor/autoload.php";
$cfg = LunvexMail\Bootstrap::loadConfig();
$pdo = LunvexMail\Bootstrap::createAppPdo($cfg);
$repo = new LunvexMail\Address\AddressRepository($pdo);
$colRepo = new LunvexMail\Address\CollectionRepository($pdo);
$colRepo->seedDefaultsIfNeeded(1);

$a1 = $repo->create(1, $cfg->primaryDomain, false, 'signup-demo', LunvexMail\Address\TtlPreset::TwentyFourHours, 'portal.example.test', 10, [], 0, 'auto', true);
$a2 = $repo->create(1, $cfg->primaryDomain, false, 'alerts-demo', LunvexMail\Address\TtlPreset::Never, 'monitor.example.test', 10, [], 0, 'auto', true);

$sendLmtp = static function (string $recipient, string $sender, string $subject, string $body): void {
    $sock = @stream_socket_client('tcp://ingest:2424', $e, $err, 5.0);
    if (!is_resource($sock)) {
        throw new RuntimeException("Demo LMTP connect failed: $err ($e)");
    }
    $expect = static function ($s, string $prefix): void {
        $line = '';
        while (($chunk = fgets($s, 4096)) !== false) {
            $line = $chunk;
            if (strlen($chunk) >= 4 && $chunk[3] === ' ') {
                break;
            }
        }
        if (!str_starts_with($line, $prefix)) {
            throw new RuntimeException("LMTP unexpected reply (wanted $prefix): $line");
        }
    };
    $expect($sock, '220');
    fwrite($sock, "LHLO demo-seed.local\r\n");
    $expect($sock, '250');
    fwrite($sock, "MAIL FROM:<{$sender}>\r\n");
    $expect($sock, '250');
    fwrite($sock, "RCPT TO:<{$recipient}>\r\n");
    $expect($sock, '250');
    fwrite($sock, "DATA\r\n");
    $expect($sock, '354');
    $msg = "From: {$sender}\r\nTo: {$recipient}\r\nSubject: {$subject}\r\nMIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n{$body}\r\n";
    fwrite($sock, $msg . "\r\n.\r\n");
    $expect($sock, '250');
    fwrite($sock, "QUIT\r\n");
    fclose($sock);
};

$sendLmtp(
    $a1['fullAddress'],
    'security@auth.example.test',
    'Verification code 482910 for Dev Portal',
    '<html><body><h2>Sign-in Verification</h2><p>Your one-time verification code is <strong>482910</strong>.</p><p>It expires in 10 minutes.</p></body></html>'
);
$sendLmtp(
    $a1['fullAddress'],
    'noreply@cloud.example.test',
    'Confirm your workspace email (code: 731904)',
    '<html><body><p>Welcome to Lunvex Mail Demo!</p><p>Confirmation code: <code>731904</code></p></body></html>'
);
$sendLmtp(
    $a2['fullAddress'],
    'ci-runner@builds.example.test',
    'Nightly build #418 passed',
    '<html><body><p>All release smoke checks succeeded on linux/amd64.</p></body></html>'
);
EOPHP
    gosu lunvex:lunvex php /app/bin/cleanup.php >/dev/null
    gosu lunvex:lunvex php /app/bin/collector.php >/dev/null
    echo "[demo-seed] Demo initialization complete."
}

case "$CMD" in
    php-fpm)
        init_app_dirs
        stage_runtime_secrets
        wait_for_db_port
        exec php-fpm -F
        ;;
    ingest)
        init_app_dirs
        stage_runtime_secrets
        wait_for_db_port
        exec gosu lunvex:lunvex php /app/bin/lmtp-ingest.php "$@"
        ;;
    scheduler)
        init_app_dirs
        stage_runtime_secrets
        wait_for_db_port
        interval="${LUNVEX_SCHEDULER_INTERVAL:-60}"
        stop_req=0
        trap 'stop_req=1' TERM INT
        while [[ "$stop_req" -eq 0 ]]; do
            gosu lunvex:lunvex php /app/bin/cleanup.php >/dev/null || echo "[scheduler] cleanup failed" >&2
            gosu lunvex:lunvex php /app/bin/collector.php >/dev/null || echo "[scheduler] collector failed" >&2
            for _ in $(seq 1 "$interval"); do
                [[ "$stop_req" -eq 1 ]] && break
                sleep 1
            done
        done
        ;;
    backup-worker)
        init_backup_dirs
        stage_runtime_secrets
        wait_for_db_port
        interval="${LUNVEX_WORKER_INTERVAL:-60}"
        stop_req=0
        trap 'stop_req=1' TERM INT
        # Reconcile permissions on optional mounted rclone.conf safely inside backup-worker only
        if [[ -f /etc/lunvex-mail/rclone/rclone.conf ]]; then
            chown lunvex-backup:lunvex-backup /etc/lunvex-mail/rclone/rclone.conf
            chmod 0600 /etc/lunvex-mail/rclone/rclone.conf
        fi
        while [[ "$stop_req" -eq 0 ]]; do
            gosu lunvex-backup:lunvex php /app/bin/worker.php --tick >/dev/null || echo "[backup-worker] tick failed" >&2
            for _ in $(seq 1 "$interval"); do
                [[ "$stop_req" -eq 1 ]] && break
                sleep 1
            done
        done
        ;;
    migrate)
        run_migrate_with_isolated_role
        ;;
    demo-seed)
        run_demo_seed
        ;;
    cli)
        init_app_dirs
        stage_runtime_secrets
        wait_for_db_port
        exec gosu lunvex:lunvex php "$@"
        ;;
    cli-backup)
        init_backup_dirs
        stage_runtime_secrets
        wait_for_db_port
        exec gosu lunvex-backup:lunvex php "$@"
        ;;
    *)
        exec "$CMD" "$@"
        ;;
esac
