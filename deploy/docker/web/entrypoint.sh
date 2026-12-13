#!/usr/bin/env bash
set -euo pipefail

WEB_HOST="${LUNVEX_WEB_HOST:-localhost}"
TLS_MODE="${TLS_MODE:-certbot}"
TLS_CERT_DIR="${LUNVEX_TLS_CERT_DIR:-$WEB_HOST}"
CERT_FILE="/etc/letsencrypt/live/${TLS_CERT_DIR}/fullchain.pem"
KEY_FILE="/etc/letsencrypt/live/${TLS_CERT_DIR}/privkey.pem"
CONF_TARGET="/etc/nginx/conf.d/default.conf"
LAST_HASH=""

render_config() {
    local mode="$1"
    local tpl=""
    case "$mode" in
        demo)
            tpl="/etc/nginx/lunvex-templates/demo.conf.template"
            ;;
        external_proxy)
            tpl="/etc/nginx/lunvex-templates/external-proxy.conf.template"
            ;;
        https)
            tpl="/etc/nginx/lunvex-templates/production-https.conf.template"
            ;;
        acme_bootstrap)
            tpl="/etc/nginx/lunvex-templates/acme-bootstrap.conf.template"
            ;;
        *)
            echo "[web] Unsupported mode: $mode" >&2
            return 1
            ;;
    esac

    sed \
        -e "s|__WEB_HOST__|${WEB_HOST}|g" \
        -e "s|__TLS_CERT_DIR__|${TLS_CERT_DIR}|g" \
        "$tpl" > "${CONF_TARGET}.tmp"
    mv "${CONF_TARGET}.tmp" "$CONF_TARGET"
    nginx -t
}

current_cert_hash() {
    if [[ -r "$CERT_FILE" && -r "$KEY_FILE" ]]; then
        sha256sum "$CERT_FILE" "$KEY_FILE" 2>/dev/null | sha256sum | awk '{print $1}'
    else
        echo "none"
    fi
}

if [[ "$TLS_MODE" == "disabled" || "${LUNVEX_DEMO_MODE:-false}" == "true" ]]; then
    render_config demo
elif [[ "$TLS_MODE" == "external_proxy" ]]; then
    render_config external_proxy
else
    h="$(current_cert_hash)"
    if [[ "$h" != "none" ]]; then
        LAST_HASH="$h"
        render_config https
    else
        LAST_HASH="none"
        render_config acme_bootstrap
    fi

    # Background non-privileged certificate watcher (reloads Nginx without docker.sock on cert issue or renewal)
    (
        while true; do
            sleep 15
            next_h="$(current_cert_hash)"
            if [[ "$next_h" != "$LAST_HASH" ]]; then
                echo "[web] Detected TLS certificate change (${LAST_HASH} -> ${next_h}), reloading Nginx..."
                if [[ "$next_h" != "none" ]]; then
                    if render_config https && nginx -s reload; then
                        LAST_HASH="$next_h"
                    fi
                else
                    if render_config acme_bootstrap && nginx -s reload; then
                        LAST_HASH="none"
                    fi
                fi
            fi
        done
    ) &
    WATCHER_PID=$!
    trap 'kill "$WATCHER_PID" 2>/dev/null || true' EXIT TERM INT
fi

exec nginx -g "daemon off;"
