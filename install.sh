#!/usr/bin/env bash
set -euo pipefail

# Lunvex Mail — One-Command Installer (Production & Local Demo)
# Supports:
#   - Local Demo (--demo): Ubuntu / Debian / WSL2 amd64 on 127.0.0.1
#   - Production: Ubuntu 24.04 / 26.04 LTS amd64 with isolated Docker Compose stack
#
# Usage:
#   curl -fsSL https://raw.githubusercontent.com/taminum/lunvex-mail/v1.4.2-rc.6/install.sh | bash -s -- --demo
#   curl -fsSL https://raw.githubusercontent.com/taminum/lunvex-mail/v1.4.2-rc.6/install.sh | sudo bash

INSTALLER_VERSION="1.4.2-rc.6"
DEFAULT_REF="v1.4.2-rc.6"
GITHUB_REPO="taminum/lunvex-mail"

MODE="production"
TLS_MODE="certbot"
WEB_HOST=""
PRIMARY_DOMAIN=""
MAIL_HOST=""
ACME_EMAIL=""
OWNER_USER="owner"
DEMO_PORT="18088"
PROXY_PORT="8080"
PORT_EXPLICIT=0
STACK_DIR=""
IMAGE_TAG="${LUNVEX_IMAGE_TAG:-1.4.2-rc.6}"
INSTALL_REF="${LUNVEX_INSTALL_REF:-$DEFAULT_REF}"
LOCAL_IMAGES=0
DRY_RUN=0
NON_INTERACTIVE=0
REQUIRE_TLS=0
ALLOW_UNSUPPORTED_OS=0
WITH_RSPAMD=0
SKIP_OWNER_CREATION=0

PAYLOAD_TMPDIR=""

log() { echo "[lunvex-install] $*"; }
warn() { echo "[lunvex-install] WARNING: $*" >&2; }
die() { echo "[lunvex-install] ERROR: $*" >&2; exit 1; }

cleanup() {
    if [[ -n "$PAYLOAD_TMPDIR" && -d "$PAYLOAD_TMPDIR" ]]; then
        rm -rf "$PAYLOAD_TMPDIR"
    fi
}
trap cleanup EXIT

usage() {
    cat <<'EOF'
Lunvex Mail One-Command Installer (v1.4.2-rc.6)

Usage:
  install.sh [options]

Modes:
  (default)                 Standalone production setup on Ubuntu 24.04 / 26.04 LTS (amd64)
  --demo                    Zero-domain local demo on 127.0.0.1 (Linux / WSL2 amd64)
  --external-proxy          Production behind existing host reverse proxy (binds web to 127.0.0.1)

Options:
  --web-host <hostname>     Web panel hostname (e.g. inbox.example.com)
  --domain <domain>         Primary receiving mail domain (e.g. example.com)
  --mail-host <hostname>    MX mail server hostname (e.g. mail.example.com)
  --email <email>           Email address for Let's Encrypt notifications (optional)
  --owner <username>        Initial admin username (default: owner)
  --port <port>             Local bind port for --demo (default: 18088) or --external-proxy (default: 8080)
  --stack-dir <path>        Target directory for Compose stack, .env, and secrets
  --tag <image-tag>         Docker image tag to deploy (default: 1.4.2-rc.6)
  --ref <git-ref>           Release tag/ref used when downloading payload via curl|bash (default: v1.4.2-rc.6)
  --with-rspamd             Enable optional Rspamd container profile
  --local-images            Use already-loaded local Docker images instead of pulling from GHCR
  --require-tls             Exit non-zero if Let's Encrypt certificate cannot be issued right away
  --dry-run                 Validate host checks and print installation plan without modifying system
  --non-interactive, -y     Do not prompt (use CLI flags/defaults; auto-approve official Docker install)
  --help, -h                Show this help text
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --demo) MODE="demo"; TLS_MODE="disabled"; shift ;;
        --external-proxy) TLS_MODE="external_proxy"; shift ;;
        --web-host) WEB_HOST="${2:-}"; shift 2 ;;
        --domain) PRIMARY_DOMAIN="${2:-}"; shift 2 ;;
        --mail-host) MAIL_HOST="${2:-}"; shift 2 ;;
        --email) ACME_EMAIL="${2:-}"; shift 2 ;;
        --owner) OWNER_USER="${2:-}"; shift 2 ;;
        --port) DEMO_PORT="${2:-}"; PROXY_PORT="${2:-}"; PORT_EXPLICIT=1; shift 2 ;;
        --stack-dir) STACK_DIR="${2:-}"; shift 2 ;;
        --tag) IMAGE_TAG="${2:-}"; shift 2 ;;
        --ref) INSTALL_REF="${2:-}"; shift 2 ;;
        --with-rspamd) WITH_RSPAMD=1; shift ;;
        --local-images) LOCAL_IMAGES=1; shift ;;
        --require-tls) REQUIRE_TLS=1; shift ;;
        --allow-unsupported-os) ALLOW_UNSUPPORTED_OS=1; shift ;;
        --dry-run) DRY_RUN=1; shift ;;
        --non-interactive|-y|--yes) NON_INTERACTIVE=1; shift ;;
        --help|-h) usage; exit 0 ;;
        *) die "Unknown option: $1 (run with --help)" ;;
    esac
done

has_interactive_tty() {
    [[ "$NON_INTERACTIVE" -eq 1 ]] && return 1
    [[ "${CI:-}" == "true" || "${GITHUB_ACTIONS:-}" == "true" ]] && return 1
    if [[ -t 0 ]]; then
        return 0
    fi
    if [[ -p /dev/stdin ]] && [[ -c /dev/tty && -r /dev/tty ]] && (exec </dev/tty && [[ -t 0 ]]) 2>/dev/null; then
        return 0
    fi
    return 1
}

tty_prompt() {
    local prompt_text="$1"
    local default_val="${2:-}"
    local result=""

    if [[ "$NON_INTERACTIVE" -eq 1 ]]; then
        printf '%s' "$default_val"
        return 0
    fi
    if ! has_interactive_tty; then
        if [[ -n "$default_val" ]]; then
            printf '%s' "$default_val"
            return 0
        fi
        die "Interactive prompt required (${prompt_text}), but no TTY is available. Pass explicit flags and --non-interactive."
    fi

    local tty_fd="/dev/stdin"
    [[ -t 0 ]] || tty_fd="/dev/tty"
    if [[ -n "$default_val" ]]; then
        read -r -p "${prompt_text} [${default_val}]: " result <"$tty_fd"
        printf '%s' "${result:-$default_val}"
    else
        read -r -p "${prompt_text}: " result <"$tty_fd"
        printf '%s' "$result"
    fi
}

tty_confirm() {
    local prompt_text="$1"
    local default_yes="${2:-1}"
    local ans=""

    if [[ "$NON_INTERACTIVE" -eq 1 ]]; then
        return 0
    fi
    if ! has_interactive_tty; then
        die "Confirmation required (${prompt_text}), but no TTY is available. Pass --non-interactive to unattended runs."
    fi

    local tty_fd="/dev/stdin"
    [[ -t 0 ]] || tty_fd="/dev/tty"
    if [[ "$default_yes" -eq 1 ]]; then
        read -r -p "${prompt_text} [Y/n]: " ans <"$tty_fd"
        ans="${ans:-y}"
    else
        read -r -p "${prompt_text} [y/N]: " ans <"$tty_fd"
        ans="${ans:-n}"
    fi
    [[ "$ans" =~ ^[Yy]([Ee][Ss])?$ ]]
}

validate_hostname() {
    local label="$1"
    local val="$2"
    [[ -n "$val" ]] || die "${label} cannot be empty."
    if [[ ! "$val" =~ ^[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?)+$ ]]; then
        die "Invalid ${label} '${val}'. Expected a valid DNS hostname without http:// or trailing slash."
    fi
}

derive_primary_domain() {
    local host="$1"
    local dot_count
    dot_count="$(awk -F'.' '{print NF-1}' <<< "$host")"
    if [[ "$dot_count" -ge 2 ]]; then
        printf '%s' "${host#*.}"
    else
        printf '%s' "$host"
    fi
}

check_platform() {
    local kernel arch os_id="" os_ver=""
    kernel="$(uname -s)"
    arch="$(uname -m)"

    [[ "$kernel" == "Linux" ]] || die "Unsupported OS '${kernel}'. Linux x86_64/amd64 is required (macOS is not supported)."
    [[ "$arch" == "x86_64" || "$arch" == "amd64" ]] || die "Unsupported architecture '${arch}'. Only x86_64 / amd64 is officially supported in v1.4.2-rc.6."

    if [[ -r /etc/os-release ]]; then
        # shellcheck disable=SC1091
        . /etc/os-release
        os_id="${ID:-}"
        os_ver="${VERSION_ID:-}"
    fi

    if [[ "$MODE" == "production" && "$ALLOW_UNSUPPORTED_OS" -ne 1 ]]; then
        if [[ "$os_id" != "ubuntu" || ( "$os_ver" != "24.04" && "$os_ver" != "26.04" ) ]]; then
            die "Production mode officially supports Ubuntu 24.04 or 26.04 LTS (amd64); detected '${os_id:-unknown} ${os_ver:-unknown}'. Use --demo for evaluation on other Linux/WSL2 amd64 hosts."
        fi
    fi
}

check_privileges_and_paths() {
    if [[ "$MODE" == "production" ]]; then
        if [[ "$DRY_RUN" -ne 1 && "$(id -u)" -ne 0 ]]; then
            die "Production installation requires root privileges. Run with sudo."
        fi
        STACK_DIR="${STACK_DIR:-/opt/lunvex-mail/stack}"
        CLI_TARGET="/usr/local/bin/lunvex-mail"
        POINTER_FILE="/etc/lunvex-mail/stack-path"
    else
        if [[ "$(id -u)" -eq 0 ]]; then
            STACK_DIR="${STACK_DIR:-/opt/lunvex-mail/demo-stack}"
            CLI_TARGET="/usr/local/bin/lunvex-mail"
            POINTER_FILE="/etc/lunvex-mail/stack-path"
        else
            STACK_DIR="${STACK_DIR:-${XDG_DATA_HOME:-${HOME:-/root}/.local/share}/lunvex-mail/demo}"
            CLI_TARGET="${HOME:-/root}/.local/bin/lunvex-mail"
            POINTER_FILE="${XDG_CONFIG_HOME:-${HOME:-/root}/.config}/lunvex-mail/stack-path"
        fi
    fi

    [[ "$IMAGE_TAG" =~ ^[A-Za-z0-9._-]+$ ]] || die "Invalid image tag '${IMAGE_TAG}'."
    if [[ "$MODE" == "demo" ]]; then
        [[ "$DEMO_PORT" =~ ^[0-9]+$ ]] && (( DEMO_PORT >= 1 && DEMO_PORT <= 65535 )) || die "Invalid --port '${DEMO_PORT}'."
    fi
    if [[ "$TLS_MODE" == "external_proxy" ]]; then
        [[ "$PROXY_PORT" =~ ^[0-9]+$ ]] && (( PROXY_PORT >= 1 && PROXY_PORT <= 65535 )) || die "Invalid --port '${PROXY_PORT}'."
    fi
}

check_native_install_conflict() {
    if [[ -d /opt/lunvex-mail/app && ! -f "${STACK_DIR}/.lunvex-docker-install" ]]; then
        die "Detected existing native Lunvex Mail installation at /opt/lunvex-mail/app. Refusing to modify or collide with native services."
    fi
    if command -v systemctl >/dev/null 2>&1; then
        if systemctl list-unit-files 'lunvex-*' --no-legend 2>/dev/null | grep -q 'lunvex-'; then
            die "Detected existing native systemd units (lunvex-*). Refusing to overwrite a native deployment."
        fi
    fi
    if [[ "$MODE" == "production" && -f /etc/postfix/lunvex-mysql-domains.cf ]]; then
        die "Detected host Postfix configuration (/etc/postfix/lunvex-mysql-domains.cf). Refusing to overwrite host mail service."
    fi
}

check_disk_space() {
    local check_dir avail_kb min_kb
    check_dir="$STACK_DIR"
    while [[ ! -d "$check_dir" ]]; do
        check_dir="$(dirname "$check_dir")"
    done
    avail_kb="$(df -Pk "$check_dir" | awk 'NR==2 {print $4}')"
    min_kb=3145728 # 3 GiB production
    if [[ "$MODE" == "demo" ]]; then
        min_kb=2097152 # 2 GiB demo
    fi
    if [[ -n "$avail_kb" && "$avail_kb" -lt "$min_kb" ]]; then
        die "Insufficient free disk space at ${check_dir}: $((avail_kb / 1024)) MiB available, require at least $((min_kb / 1024)) MiB."
    fi
}

is_port_owned_by_project() {
    local port="$1" project="$2"
    if ! command -v docker >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then
        return 1
    fi
    docker ps --filter "label=com.docker.compose.project=${project}" --format '{{.Ports}}' 2>/dev/null \
        | grep -Eq "(^|[ ,]):${port}->|127\.0\.0\.1:${port}->|0\.0\.0\.0:${port}->"
}

is_port_in_use() {
    local port="$1"
    if command -v ss >/dev/null 2>&1; then
        ss -Htln 2>/dev/null | awk '{print $4}' | grep -Eq "(^|:)${port}$"
        return $?
    fi
    if command -v python3 >/dev/null 2>&1; then
        python3 -c '
import socket, sys
s = socket.socket()
try:
    s.bind(("127.0.0.1", int(sys.argv[1])))
    sys.exit(1)
except OSError:
    sys.exit(0)
finally:
    s.close()
' "$port"
        return $?
    fi
    return 1
}

find_next_free_port() {
    local start="$1" candidate
    for candidate in $(seq "$((start + 1))" "$((start + 50))"); do
        if ! is_port_in_use "$candidate"; then
            printf '%s' "$candidate"
            return 0
        fi
    done
    return 1
}

check_ports() {
    local project="$1"
    local ports_to_check=()
    if [[ "$MODE" == "demo" ]]; then
        ports_to_check=("$DEMO_PORT")
    elif [[ "$TLS_MODE" == "external_proxy" ]]; then
        ports_to_check=("$PROXY_PORT" 25)
    else
        ports_to_check=(80 443 25)
    fi

    local p suggested retry_cmd
    for p in "${ports_to_check[@]}"; do
        if is_port_in_use "$p"; then
            if is_port_owned_by_project "$p" "$project"; then
                log "Port ${p} is currently held by existing Lunvex Mail Docker project '${project}' (idempotent update)."
            else
                if [[ "$MODE" == "demo" || "$TLS_MODE" == "external_proxy" ]]; then
                    suggested="$(find_next_free_port "$p" || true)"
                    if [[ -n "$suggested" ]]; then
                        retry_cmd="bash install.sh $( [[ "$MODE" == "demo" ]] && echo "--demo " || echo "--external-proxy " )--port ${suggested}"
                        die "TCP port ${p} is already bound by another process on this host. Suggested free port: ${suggested}. Re-run with: ${retry_cmd}"
                    fi
                fi
                die "TCP port ${p} is already bound by another process on this host. Free port ${p} (or use --port / --external-proxy) before installing."
            fi
        fi
    done
}

ensure_docker() {
    local need_docker=0
    if ! command -v docker >/dev/null 2>&1; then
        need_docker=1
    elif ! docker compose version >/dev/null 2>&1; then
        need_docker=1
    fi

    if [[ "$need_docker" -eq 0 ]]; then
        if ! docker info >/dev/null 2>&1; then
            if command -v systemctl >/dev/null 2>&1 && [[ "$(id -u)" -eq 0 ]]; then
                systemctl start docker || true
            fi
        fi
        docker info >/dev/null 2>&1 || die "Docker CLI is installed, but the Docker daemon is not reachable (check permissions / docker service / Docker Desktop WSL2 integration)."
        return 0
    fi

    if [[ "$DRY_RUN" -eq 1 ]]; then
        log "[dry-run] Would prompt and install Docker Engine + Docker Compose v2 plugin from official download.docker.com Ubuntu repository."
        return 0
    fi

    if [[ "$(id -u)" -ne 0 ]]; then
        die "Docker Engine with Docker Compose v2 is required. Install Docker first or run with sudo."
    fi

    if ! tty_confirm "Docker Engine / Compose v2 not found. Install official Docker packages via apt now?" 1; then
        die "Installation cancelled by user (Docker is required)."
    fi

    log "Installing Docker Engine and Compose v2 from official Docker apt repository..."
    export DEBIAN_FRONTEND=noninteractive
    apt-get -o DPkg::Lock::Timeout=120 update </dev/null
    apt-get -o DPkg::Lock::Timeout=120 install -y ca-certificates curl gnupg </dev/null
    install -m 0755 -d /etc/apt/keyrings
    curl -fsSL https://download.docker.com/linux/ubuntu/gpg | gpg --batch --yes --dearmor -o /etc/apt/keyrings/docker.gpg
    chmod a+r /etc/apt/keyrings/docker.gpg

    # shellcheck disable=SC1091
    . /etc/os-release
    local codename="${VERSION_CODENAME:-noble}"
    printf 'deb [arch=amd64 signed-by=/etc/apt/keyrings/docker.gpg] https://download.docker.com/linux/ubuntu %s stable\n' "$codename" > /etc/apt/sources.list.d/docker.list

    apt-get -o DPkg::Lock::Timeout=120 update </dev/null
    apt-get -o DPkg::Lock::Timeout=120 install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin </dev/null
    if command -v systemctl >/dev/null 2>&1; then
        systemctl enable --now docker >/dev/null 2>&1 || true
    fi
    docker info >/dev/null 2>&1 || die "Docker installed, but daemon failed to start."
    docker compose version >/dev/null 2>&1 || die "Docker Compose v2 plugin unavailable after install."
}

resolve_payload_dir() {
    local script_dir=""
    if [[ -n "${BASH_SOURCE[0]:-}" && -f "${BASH_SOURCE[0]}" ]]; then
        script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
    fi

    if [[ -n "$script_dir" && -f "${script_dir}/deploy/docker/compose.yml" && -f "${script_dir}/deploy/bin/lunvex-mail" ]]; then
        PAYLOAD_DIR="${script_dir}/deploy"
        log "Using local repository deployment assets: ${PAYLOAD_DIR}"
        return 0
    fi

    local ref_ver="${INSTALL_REF#v}"
    local tarball_url="${LUNVEX_TARBALL_URL:-https://github.com/${GITHUB_REPO}/releases/download/v${ref_ver}/lunvex-mail-v${ref_ver}.tar.gz}"
    local sums_url="${LUNVEX_SHA256SUMS_URL:-${tarball_url}.sha256}"

    PAYLOAD_TMPDIR="$(mktemp -d /tmp/lunvex-install-payload.XXXXXX)"
    log "Downloading pinned release payload (${INSTALL_REF}) and verifying SHA-256 checksum..."
    command -v curl >/dev/null 2>&1 || die "curl is required to download pinned release archive."
    command -v tar >/dev/null 2>&1 || die "tar is required to unpack release archive."

    curl -fsSL "$tarball_url" -o "${PAYLOAD_TMPDIR}/release.tar.gz" || die "Failed downloading ${tarball_url}"
    curl -fsSL "$sums_url" -o "${PAYLOAD_TMPDIR}/release.sha256" || die "Failed downloading checksum file ${sums_url}"

    local expected_hash actual_hash
    expected_hash="$(awk '{print $1}' "${PAYLOAD_TMPDIR}/release.sha256" | head -n 1 | tr -d '\r\n')"
    [[ "$expected_hash" =~ ^[0-9a-fA-F]{64}$ ]] || die "Invalid SHA-256 checksum format in ${sums_url}"
    actual_hash="$(sha256sum "${PAYLOAD_TMPDIR}/release.tar.gz" | awk '{print $1}')"
    [[ "${expected_hash,,}" == "${actual_hash,,}" ]] || die "SHA-256 verification failed! Expected ${expected_hash}, got ${actual_hash}"
    log "SHA-256 checksum verified: ${actual_hash}"

    tar -xzf "${PAYLOAD_TMPDIR}/release.tar.gz" -C "$PAYLOAD_TMPDIR"
    local found_compose
    found_compose="$(find "$PAYLOAD_TMPDIR" -maxdepth 6 -path '*/deploy/docker/compose.yml' | head -n 1 || true)"
    [[ -n "$found_compose" ]] || die "Downloaded release archive did not contain deploy/docker/compose.yml"
    PAYLOAD_DIR="$(dirname "$(dirname "$found_compose")")"
}

collect_inputs() {
    if [[ "$MODE" == "demo" ]]; then
        WEB_HOST="${WEB_HOST:-localhost}"
        PRIMARY_DOMAIN="${PRIMARY_DOMAIN:-demo.lunvex.local}"
        MAIL_HOST="${MAIL_HOST:-mail.demo.lunvex.local}"
        OWNER_USER="${OWNER_USER:-owner}"
        if [[ "$PORT_EXPLICIT" -eq 0 && -f "${STACK_DIR}/.env" && -f "${STACK_DIR}/.lunvex-docker-install" ]]; then
            local existing_port
            existing_port="$(grep -E '^LUNVEX_DEMO_PORT=' "${STACK_DIR}/.env" | tail -n 1 | cut -d= -f2- | tr -d '"\r\n' || true)"
            if [[ "$existing_port" =~ ^[0-9]+$ ]] && (( existing_port >= 1 && existing_port <= 65535 )); then
                DEMO_PORT="$existing_port"
            fi
        fi
        APP_URL="http://127.0.0.1:${DEMO_PORT}"
        return 0
    fi

    if [[ -z "$WEB_HOST" ]]; then
        WEB_HOST="$(tty_prompt "Enter the web domain for Lunvex Mail (e.g. inbox.example.com)")"
    fi
    validate_hostname "web domain (--web-host)" "$WEB_HOST"

    local default_primary
    default_primary="$(derive_primary_domain "$WEB_HOST")"
    if [[ -z "$PRIMARY_DOMAIN" ]]; then
        if [[ "$NON_INTERACTIVE" -eq 1 ]]; then
            PRIMARY_DOMAIN="$default_primary"
        else
            PRIMARY_DOMAIN="$(tty_prompt "Enter primary receiving email domain" "$default_primary")"
        fi
    fi
    validate_hostname "primary email domain (--domain)" "$PRIMARY_DOMAIN"

    local default_mail_host="mail.${PRIMARY_DOMAIN}"
    if [[ -z "$MAIL_HOST" ]]; then
        if [[ "$NON_INTERACTIVE" -eq 1 ]]; then
            MAIL_HOST="$default_mail_host"
        else
            MAIL_HOST="$(tty_prompt "Enter MX hostname for inbound SMTP" "$default_mail_host")"
        fi
    fi
    validate_hostname "MX hostname (--mail-host)" "$MAIL_HOST"

    if [[ "$TLS_MODE" == "certbot" && -z "$ACME_EMAIL" && "$NON_INTERACTIVE" -eq 0 ]]; then
        ACME_EMAIL="$(tty_prompt "Optional Let's Encrypt expiry notice email (leave empty to skip)" "")"
    fi

    if [[ "$NON_INTERACTIVE" -eq 0 && "$OWNER_USER" == "owner" ]]; then
        OWNER_USER="$(tty_prompt "Initial admin username" "owner")"
    fi
    [[ "$OWNER_USER" =~ ^[a-z0-9._-]{3,32}$ ]] || die "Invalid owner username '${OWNER_USER}' (expected 3-32 lowercase [a-z0-9._-])."
    APP_URL="https://${WEB_HOST}"
}

generate_secret_if_missing() {
    local target="$1" bytes="$2" mode_hex="$3"
    if [[ -s "$target" ]]; then
        chmod 0600 "$target"
        return 0
    fi
    if [[ "$mode_hex" == "hex" ]]; then
        head -c "$bytes" /dev/urandom | od -An -tx1 | tr -d ' \n' > "$target"
    else
        head -c "$((bytes * 4))" /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c "$bytes" > "$target"
    fi
    chmod 0600 "$target"
}

detect_public_ip() {
    local ip=""
    ip="$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src") {print $(i+1); exit}}' || true)"
    printf '%s' "${ip:-<YOUR_SERVER_IP>}"
}

host_resolves_to_ip() {
    local host="$1" target_ip="$2"
    [[ "$target_ip" != "<YOUR_SERVER_IP>" ]] || return 1
    python3 -c '
import socket, sys
try:
    ips = {i[4][0] for i in socket.getaddrinfo(sys.argv[1], None, socket.AF_INET)}
    sys.exit(0 if sys.argv[2] in ips else 1)
except Exception:
    sys.exit(1)
' "$host" "$target_ip" 2>/dev/null
}

print_dns_instructions() {
    local pub_ip="$1"
    cat <<EOF

------------------------------------------------------------------------
Required DNS records for ${PRIMARY_DOMAIN}:
  Type  Name / Host             Value
  A     ${WEB_HOST}             ${pub_ip}
  A     ${MAIL_HOST}            ${pub_ip}
  MX    ${PRIMARY_DOMAIN} (10)  ${MAIL_HOST}
Recommended:
  TXT   ${PRIMARY_DOMAIN}       "v=spf1 -all" (or allow your outbound relay)
  TXT   _dmarc.${PRIMARY_DOMAIN} "v=DMARC1; p=quarantine;"
Firewall (UFW / Cloud Security Group):
  Allow inbound TCP 80 (ACME HTTP-01 + redirect), 443 (HTTPS), 25 (SMTP)
------------------------------------------------------------------------
EOF
}

# ---- Main execution ----

check_platform
check_privileges_and_paths

if [[ "$MODE" == "demo" ]]; then
    PROJECT_NAME="lunvex-mail-demo"
else
    PROJECT_NAME="lunvex-mail"
fi

check_native_install_conflict
if [[ -d "$STACK_DIR" && ! -f "${STACK_DIR}/.lunvex-docker-install" ]]; then
    if find "$STACK_DIR" -mindepth 1 -maxdepth 1 -print -quit 2>/dev/null | grep -q .; then
        die "Target directory '${STACK_DIR}' is non-empty and not a Lunvex Mail stack. Refusing to overwrite."
    fi
fi
collect_inputs
check_disk_space
check_ports "$PROJECT_NAME"
ensure_docker

if [[ "$DRY_RUN" -eq 1 ]]; then
    echo
    echo "=== Lunvex Mail Installer Dry-Run Plan ==="
    echo "Mode             : ${MODE} (TLS=${TLS_MODE})"
    echo "Stack directory  : ${STACK_DIR}"
    echo "CLI wrapper      : ${CLI_TARGET}"
    echo "Compose project  : ${PROJECT_NAME}"
    echo "Application URL  : ${APP_URL}"
    echo "Primary domain   : ${PRIMARY_DOMAIN} (MX: ${MAIL_HOST}, Web: ${WEB_HOST})"
    echo "Image tag        : ${IMAGE_TAG} (local_images=${LOCAL_IMAGES})"
    echo "Owner username   : ${OWNER_USER}"
    [[ "$MODE" == "production" ]] && print_dns_instructions "$(detect_public_ip)"
    echo "Dry-run complete. No changes were written."
    exit 0
fi

resolve_payload_dir

echo
log "Preparing isolated stack directory: ${STACK_DIR}"
mkdir -p "${STACK_DIR}/secrets"
chmod 0700 "${STACK_DIR}/secrets"

cp "${PAYLOAD_DIR}/docker/compose.yml" "${STACK_DIR}/compose.yml"
cp "${PAYLOAD_DIR}/docker/compose.demo.yml" "${STACK_DIR}/compose.demo.yml"
cp "${PAYLOAD_DIR}/docker/compose.external-proxy.yml" "${STACK_DIR}/compose.external-proxy.yml"
cp "${PAYLOAD_DIR}/docker/certbot-entrypoint.sh" "${STACK_DIR}/certbot-entrypoint.sh"
chmod +x "${STACK_DIR}/certbot-entrypoint.sh"
touch "${STACK_DIR}/.lunvex-docker-install"

generate_secret_if_missing "${STACK_DIR}/secrets/app_secret" 32 hex
generate_secret_if_missing "${STACK_DIR}/secrets/db_app_password" 32 alnum
generate_secret_if_missing "${STACK_DIR}/secrets/db_ingest_password" 32 alnum
generate_secret_if_missing "${STACK_DIR}/secrets/db_postfix_password" 32 alnum
generate_secret_if_missing "${STACK_DIR}/secrets/db_root_password" 32 alnum

INITIAL_OWNER_PASSWORD=""
if [[ "$MODE" == "demo" ]]; then
    if [[ -s "${STACK_DIR}/secrets/demo_owner_password" ]]; then
        chmod 0600 "${STACK_DIR}/secrets/demo_owner_password"
    else
        if [[ ! -s "${STACK_DIR}/secrets/initial_owner_password" ]]; then
            generate_secret_if_missing "${STACK_DIR}/secrets/initial_owner_password" 20 alnum
        fi
        cp "${STACK_DIR}/secrets/initial_owner_password" "${STACK_DIR}/secrets/demo_owner_password"
        chmod 0600 "${STACK_DIR}/secrets/demo_owner_password"
        rm -f "${STACK_DIR}/secrets/initial_owner_password"
    fi
else
    if [[ ! -s "${STACK_DIR}/secrets/initial_owner_password" ]]; then
        generate_secret_if_missing "${STACK_DIR}/secrets/initial_owner_password" 20 alnum
        INITIAL_OWNER_PASSWORD="$(tr -d '\r\n' < "${STACK_DIR}/secrets/initial_owner_password")"
    fi
fi

OVERRIDES=""
PROFILES=""
COOKIE_SECURE="true"
DEMO_FLAG="false"
if [[ "$MODE" == "demo" ]]; then
    OVERRIDES="compose.demo.yml"
    PROFILES="demo"
    COOKIE_SECURE="false"
    DEMO_FLAG="true"
elif [[ "$TLS_MODE" == "external_proxy" ]]; then
    OVERRIDES="compose.external-proxy.yml"
    PROFILES=""
else
    PROFILES="tls"
fi
if [[ "$WITH_RSPAMD" -eq 1 ]]; then
    PROFILES="${PROFILES:+${PROFILES},}rspamd"
fi

cat > "${STACK_DIR}/.env.tmp" <<EOF
LUNVEX_PROJECT_NAME=${PROJECT_NAME}
LUNVEX_IMAGE_APP=ghcr.io/taminum/lunvex-mail
LUNVEX_IMAGE_WEB=ghcr.io/taminum/lunvex-mail-web
LUNVEX_IMAGE_POSTFIX=ghcr.io/taminum/lunvex-mail-postfix
LUNVEX_IMAGE_TAG=${IMAGE_TAG}
LUNVEX_SECRETS_DIR=${STACK_DIR}/secrets
LUNVEX_COMPOSE_OVERRIDES=${OVERRIDES}
COMPOSE_PROFILES=${PROFILES}
APP_ENV=production
APP_DEBUG=false
LUNVEX_WEB_HOST=${WEB_HOST}
APP_URL=${APP_URL}
MAIL_PRIMARY_DOMAIN=${PRIMARY_DOMAIN}
MAIL_HOST=${MAIL_HOST}
MAIL_HOST_IPV6_ENABLED=false
TLS_MODE=${TLS_MODE}
LUNVEX_TLS_CERT_DIR=${WEB_HOST}
LUNVEX_TLS_MAIL_CERT_DIR=${WEB_HOST}
LUNVEX_ACME_EMAIL=${ACME_EMAIL}
LUNVEX_DEMO_MODE=${DEMO_FLAG}
LUNVEX_DEMO_PORT=${DEMO_PORT}
LUNVEX_PROXY_PORT=${PROXY_PORT}
SESSION_COOKIE_SECURE=${COOKIE_SECURE}
SESSION_COOKIE_SAMESITE=Lax
DB_NAME=lunvex_mail
DB_USER=lunvex_app
INGEST_DB_USER=lunvex_ingest
POSTFIX_DB_USER=lunvex_postfix
RSPAMD_URL=$( [[ "$WITH_RSPAMD" -eq 1 ]] && echo "http://rspamd:11333/checkv2" || echo "" )
EOF
chmod 0640 "${STACK_DIR}/.env.tmp"
mv "${STACK_DIR}/.env.tmp" "${STACK_DIR}/.env"

# Install operational CLI wrapper & stack pointer
mkdir -p "$(dirname "$CLI_TARGET")" "$(dirname "$POINTER_FILE")"
cp "${PAYLOAD_DIR}/bin/lunvex-mail" "$CLI_TARGET"
sed -i 's/\r$//' "$CLI_TARGET"
chmod 0755 "$CLI_TARGET"
printf '%s\n' "$STACK_DIR" > "$POINTER_FILE"
chmod 0644 "$POINTER_FILE"

DC=(docker compose -p "$PROJECT_NAME" --env-file "${STACK_DIR}/.env" -f "${STACK_DIR}/compose.yml")
if [[ -n "$OVERRIDES" ]]; then
    IFS=',' read -r -a _ovr <<< "$OVERRIDES"
    for _item in "${_ovr[@]}"; do
        [[ -n "$_item" ]] && DC+=(-f "${STACK_DIR}/${_item}")
    done
fi

if [[ "$LOCAL_IMAGES" -ne 1 ]]; then
    log "Pulling prebuilt Lunvex Mail images from GHCR..."
    "${DC[@]}" pull </dev/null
else
    log "Using preloaded local images (--local-images)."
fi

log "Starting MariaDB and running isolated schema migration..."
"${DC[@]}" up -d db </dev/null
"${DC[@]}" run --rm -T migrate </dev/null

log "Starting Lunvex Mail services..."
"${DC[@]}" up -d app web ingest postfix scheduler backup-worker </dev/null
if [[ "$WITH_RSPAMD" -eq 1 ]]; then
    "${DC[@]}" up -d rspamd </dev/null
fi

if [[ "$MODE" == "demo" ]]; then
    log "Seeding demo owner, sample mailboxes, and OTP test messages..."
    "${DC[@]}" run --rm -T demo-seed </dev/null
fi

log "Waiting for core services to report healthy (up to 90s)..."
for i in $(seq 1 45); do
    BAD="$("${DC[@]}" ps --format json </dev/null | python3 -c '
import sys, json
bad = []
for line in sys.stdin:
    line = line.strip()
    if not line: continue
    c = json.loads(line)
    if c.get("State") != "running" or (c.get("Health") and c.get("Health") != "healthy"):
        svc = c.get("Service")
        bad.append(svc)
print(" ".join(bad))
' 2>/dev/null || echo "pending")"
    if [[ -z "$BAD" ]]; then
        break
    fi
    if [[ "$i" -eq 45 ]]; then
        for _svc in $BAD; do
            "${DC[@]}" logs --tail=20 "$_svc" </dev/null || true
        done
        die "Timed out waiting for services to become healthy: ${BAD}. Inspect logs with: lunvex-mail logs"
    fi
    sleep 2
done

if [[ "$MODE" == "demo" ]]; then
    local_ok=0
    for _ in $(seq 1 15); do
        if curl -fsS "http://127.0.0.1:${DEMO_PORT}/api/session" 2>/dev/null | grep -q '"authenticated":false'; then
            local_ok=1
            break
        fi
        sleep 2
    done
    [[ "$local_ok" -eq 1 ]] || die "Local web UI did not respond with healthy session JSON on http://127.0.0.1:${DEMO_PORT}"
    DEMO_PW="$(tr -d '\r\n' < "${STACK_DIR}/secrets/demo_owner_password")"
    cat <<EOF

========================================================================
READY — Lunvex Mail Local Demo is running!
========================================================================
  Web UI URL : ${APP_URL}
  Username   : ${OWNER_USER}
  Password   : ${DEMO_PW}
  Mail Domain: ${PRIMARY_DOMAIN} (local synthetic OTP messages seeded)

Manage stack:
  ${CLI_TARGET} status
  ${CLI_TARGET} logs -f
  ${CLI_TARGET} uninstall          (stops containers; preserves volumes)
  ${CLI_TARGET} uninstall --purge  (removes containers + demo volumes)
========================================================================
EOF
    exit 0
fi

# Production initial owner provisioning (preserve existing owners on re-run)
OWNER_COUNT="$("${DC[@]}" exec -T app /usr/local/bin/lunvex-app-entrypoint.sh cli -r '
    require "/app/vendor/autoload.php";
    $cfg = LunvexMail\Bootstrap::loadConfig();
    $pdo = LunvexMail\Bootstrap::createAppPdo($cfg);
    echo (int)$pdo->query("SELECT COUNT(*) FROM owners")->fetchColumn();
' </dev/null | tr -d '\r\n' || echo "0")"

OWNER_CREATED=0
OWNER_PW_DISPLAY=""
if [[ "$OWNER_COUNT" == "0" && "$SKIP_OWNER_CREATION" -ne 1 ]]; then
    OWNER_PW_DISPLAY="${INITIAL_OWNER_PASSWORD:-$(tr -d '\r\n' < "${STACK_DIR}/secrets/initial_owner_password")}"
    printf '%s\n' "$OWNER_PW_DISPLAY" | "${DC[@]}" exec -T app /usr/local/bin/lunvex-app-entrypoint.sh cli /app/bin/owner.php "--username=${OWNER_USER}" >/dev/null
    rm -f "${STACK_DIR}/secrets/initial_owner_password"
    OWNER_CREATED=1
fi

PUB_IP="$(detect_public_ip)"
print_dns_instructions "$PUB_IP"

FINAL_STATUS="READY"
TLS_NOTE="TLS active"
if [[ "$TLS_MODE" == "certbot" ]]; then
    DNS_READY=0
    if host_resolves_to_ip "$WEB_HOST" "$PUB_IP" && host_resolves_to_ip "$MAIL_HOST" "$PUB_IP"; then
        DNS_READY=1
    fi

    if [[ "$DNS_READY" -eq 1 || "$REQUIRE_TLS" -eq 1 ]]; then
        log "Starting Certbot TLS issuance for ${WEB_HOST} and ${MAIL_HOST}..."
        "${DC[@]}" --profile tls up -d certbot </dev/null
        for _ in $(seq 1 30); do
            if "${DC[@]}" exec -T web test -f "/etc/letsencrypt/live/${WEB_HOST}/fullchain.pem" </dev/null 2>/dev/null; then
                break
            fi
            sleep 2
        done
    else
        warn "DNS for ${WEB_HOST} / ${MAIL_HOST} does not yet point to ${PUB_IP}. Deferring Certbot ACME until DNS propagates."
    fi

    if "${DC[@]}" exec -T web test -f "/etc/letsencrypt/live/${WEB_HOST}/fullchain.pem" </dev/null 2>/dev/null; then
        TLS_NOTE="Let's Encrypt certificate issued and active"
    else
        FINAL_STATUS="PENDING_TLS"
        TLS_NOTE="Certificate NOT issued yet (Nginx serving 503 fail-closed until DNS resolves and TLS succeeds). Run: lunvex-mail tls issue"
        if [[ "$REQUIRE_TLS" -eq 1 ]]; then
            die "TLS certificate issuance failed while --require-tls was specified."
        fi
    fi
elif [[ "$TLS_MODE" == "external_proxy" ]]; then
    curl -fsS "http://127.0.0.1:${PROXY_PORT}/api/session" >/dev/null || die "Backend HTTP did not respond on 127.0.0.1:${PROXY_PORT}"
    TLS_NOTE="External reverse proxy mode active on 127.0.0.1:${PROXY_PORT} (point your host proxy here)"
fi

echo
echo "========================================================================"
if [[ "$FINAL_STATUS" == "READY" ]]; then
    echo "READY — Lunvex Mail Production Stack is running!"
else
    echo "STATUS: PENDING_TLS — Lunvex Mail services started (HTTPS not ready)"
fi
echo "========================================================================"
echo "  Web UI URL   : ${APP_URL}"
echo "  TLS Status   : ${TLS_NOTE}"
if [[ "$OWNER_CREATED" -eq 1 ]]; then
    echo "  Admin User   : ${OWNER_USER}"
    echo "  One-Time Pass: ${OWNER_PW_DISPLAY}"
    echo "  (Save this password now — initial_owner_password file was removed from disk)"
else
    echo "  Admin User   : existing owner preserved (use 'lunvex-mail owner <user>' to reset password)"
fi
echo "  CLI Manager  : ${CLI_TARGET} status | doctor | backup | tls issue | update"
echo "  Stack Dir    : ${STACK_DIR}"
echo "========================================================================"
