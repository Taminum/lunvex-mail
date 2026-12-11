#!/usr/bin/env bash
set -euo pipefail

# Builds a clean production deployment archive from a Git ref/HEAD without
# dev/test clutter (.git, vendor, tests, docker, prototype, .github, dist, .env).
#
# Usage:
#   ./deploy/scripts/package-rc.sh [version-label] [git-ref]
# Example:
#   ./deploy/scripts/package-rc.sh v1.0.0-rc.1 HEAD

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"
VERSION_LABEL="${1:-v1.0.0-rc.1}"
GIT_REF="${2:-HEAD}"

DIST_DIR="${REPO_ROOT}/dist"
STAGE_PARENT="$(mktemp -d)"
PREFIX="lunvex-mail-${VERSION_LABEL}"
STAGE_DIR="${STAGE_PARENT}/${PREFIX}"
ARCHIVE_PATH="${DIST_DIR}/${PREFIX}.tar.gz"
SHA_PATH="${ARCHIVE_PATH}.sha256"

cleanup() {
    rm -rf "${STAGE_PARENT}"
}
trap cleanup EXIT

mkdir -p "${DIST_DIR}" "${STAGE_DIR}"

git -c safe.directory="${REPO_ROOT}" -C "${REPO_ROOT}" archive --format=tar "${GIT_REF}" | tar -x -C "${STAGE_DIR}"

# Exclude development/test-only trees from the server deployment payload
rm -rf \
    "${STAGE_DIR}/tests" \
    "${STAGE_DIR}/docker" \
    "${STAGE_DIR}/.github" \
    "${STAGE_DIR}/prototype" \
    "${STAGE_DIR}/extension" \
    "${STAGE_DIR}/docs/screenshots" \
    "${STAGE_DIR}/docs/prototype.md" \
    "${STAGE_DIR}"/Lunvex_* \
    "${STAGE_DIR}/phpunit.xml.dist" \
    "${STAGE_DIR}/.gitignore" \
    "${STAGE_DIR}/.gitattributes" \
    "${STAGE_DIR}/.env" \
    "${STAGE_DIR}/vendor"

# Include built browser extension downloads/metadata in public/downloads/extensions/
if [ -d "${REPO_ROOT}/public/downloads/extensions" ]; then
    mkdir -p "${STAGE_DIR}/public/downloads/extensions"
    find "${REPO_ROOT}/public/downloads/extensions" -maxdepth 1 -type f \( -name '*.xpi' -o -name '*.zip' -o -name '*.json' \) -exec cp {} "${STAGE_DIR}/public/downloads/extensions/" \;
fi

tar -C "${STAGE_PARENT}" --sort=name --numeric-owner -czf "${ARCHIVE_PATH}" "${PREFIX}"

if command -v sha256sum >/dev/null 2>&1; then
    (cd "${DIST_DIR}" && sha256sum "${PREFIX}.tar.gz" > "${PREFIX}.tar.gz.sha256")
else
    shasum -a 256 "${ARCHIVE_PATH}" > "${SHA_PATH}"
fi

echo "Built deployment archive: ${ARCHIVE_PATH}"
cat "${SHA_PATH}"
