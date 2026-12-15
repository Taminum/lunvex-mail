#!/usr/bin/env bash
set -euo pipefail

# Generates a digest-pinned Compose override file (compose.release-lock.yml)
# from explicit SHA-256 digests so deployments avoid mutable tag drift.

APP_DIGEST=""
WEB_DIGEST=""
POSTFIX_DIGEST=""
APP_REPO="${LUNVEX_IMAGE_APP:-ghcr.io/taminum/lunvex-mail}"
WEB_REPO="${LUNVEX_IMAGE_WEB:-ghcr.io/taminum/lunvex-mail-web}"
POSTFIX_REPO="${LUNVEX_IMAGE_POSTFIX:-ghcr.io/taminum/lunvex-mail-postfix}"
OUTPUT_PATH="${1:-compose.release-lock.yml}"

usage() {
    cat <<'EOF'
Usage: pin-compose-digests.sh --app-digest sha256:... --web-digest sha256:... --postfix-digest sha256:... [--output path]
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --app-digest)
            APP_DIGEST="$2"
            shift 2
            ;;
        --web-digest)
            WEB_DIGEST="$2"
            shift 2
            ;;
        --postfix-digest)
            POSTFIX_DIGEST="$2"
            shift 2
            ;;
        --output|-o)
            OUTPUT_PATH="$2"
            shift 2
            ;;
        --help|-h)
            usage
            exit 0
            ;;
        *)
            echo "Unknown argument: $1" >&2
            usage >&2
            exit 1
            ;;
    esac
done

validate_digest() {
    local label="$1"
    local val="$2"
    if [[ ! "$val" =~ ^sha256:[0-9a-f]{64}$ ]]; then
        echo "Invalid ${label} digest: '${val}' (expected sha256:<64-hex>)" >&2
        exit 1
    fi
}

validate_digest "app" "$APP_DIGEST"
validate_digest "web" "$WEB_DIGEST"
validate_digest "postfix" "$POSTFIX_DIGEST"

cat >"${OUTPUT_PATH}.tmp" <<EOF
# Auto-generated immutable digest lockfile for Lunvex Mail
services:
  migrate:
    image: ${APP_REPO}@${APP_DIGEST}
  app:
    image: ${APP_REPO}@${APP_DIGEST}
  web:
    image: ${WEB_REPO}@${WEB_DIGEST}
  ingest:
    image: ${APP_REPO}@${APP_DIGEST}
  postfix:
    image: ${POSTFIX_REPO}@${POSTFIX_DIGEST}
  scheduler:
    image: ${APP_REPO}@${APP_DIGEST}
  backup-worker:
    image: ${APP_REPO}@${APP_DIGEST}
EOF
mv "${OUTPUT_PATH}.tmp" "$OUTPUT_PATH"
echo "Wrote digest lockfile: ${OUTPUT_PATH}"
