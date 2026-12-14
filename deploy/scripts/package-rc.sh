#!/usr/bin/env bash
set -euo pipefail

# Builds a clean deployment archive from a Git ref/HEAD without dev/test clutter
# (.git, vendor, tests, docker, prototype, .github, dist, .env).
#
# By default, produces the clean open-source release payload WITH extension/ source
# (minus node_modules/dist/artifacts) and WITHOUT prebuilt .xpi/.zip/.json packages in
# public/downloads/extensions/.
#
# Pass --production-overlay as the 3rd argument to build an auxiliary overlay archive
# containing the local signed/built packages from public/downloads/extensions/ under
# dist/lunvex-mail-<version>-production-extensions.tar.gz.
#
# Usage:
#   ./deploy/scripts/package-rc.sh [version-label] [git-ref] [--production-overlay]
# Example:
#   ./deploy/scripts/package-rc.sh v1.4.1 HEAD

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"
VERSION_LABEL="${1:-v1.4.2-rc.2}"
GIT_REF="${2:-HEAD}"
MODE="${3:-}"

DIST_DIR="${REPO_ROOT}/dist"
STAGE_PARENT="$(mktemp -d)"
PREFIX="lunvex-mail-${VERSION_LABEL}"

cleanup() {
    rm -rf "${STAGE_PARENT}"
}
trap cleanup EXIT

mkdir -p "${DIST_DIR}"

if [ "${MODE}" = "--production-overlay" ]; then
    EXT_SRC="${REPO_ROOT}/public/downloads/extensions"
    if [ ! -d "${EXT_SRC}" ]; then
        echo "Error: ${EXT_SRC} does not exist for --production-overlay." >&2
        exit 1
    fi
    OVERLAY_PREFIX="${PREFIX}-production-extensions"
    STAGE_DIR="${STAGE_PARENT}/${OVERLAY_PREFIX}"
    ARCHIVE_PATH="${DIST_DIR}/${OVERLAY_PREFIX}.tar.gz"
    SHA_PATH="${ARCHIVE_PATH}.sha256"

    mkdir -p "${STAGE_DIR}/public/downloads/extensions"
    find "${EXT_SRC}" -maxdepth 1 -type f \( -name '*.xpi' -o -name '*.zip' -o -name '*.json' \) -exec cp {} "${STAGE_DIR}/public/downloads/extensions/" \;
    COUNT="$(find "${STAGE_DIR}/public/downloads/extensions" -maxdepth 1 -type f | wc -l | tr -d ' ')"
    if [ "${COUNT}" = "0" ]; then
        echo "Error: no prebuilt .xpi/.zip/.json files found in ${EXT_SRC}." >&2
        exit 1
    fi

    tar -C "${STAGE_PARENT}" --sort=name --numeric-owner -czf "${ARCHIVE_PATH}" "${OVERLAY_PREFIX}"
    if command -v sha256sum >/dev/null 2>&1; then
        (cd "${DIST_DIR}" && sha256sum "${OVERLAY_PREFIX}.tar.gz" > "${OVERLAY_PREFIX}.tar.gz.sha256")
    else
        shasum -a 256 "${ARCHIVE_PATH}" > "${SHA_PATH}"
    fi
    echo "Built production extension overlay archive: ${ARCHIVE_PATH}"
    cat "${SHA_PATH}"
    exit 0
fi

STAGE_DIR="${STAGE_PARENT}/${PREFIX}"
ARCHIVE_PATH="${DIST_DIR}/${PREFIX}.tar.gz"
SHA_PATH="${ARCHIVE_PATH}.sha256"
SUMS_PATH="${DIST_DIR}/SHA256SUMS.txt"

mkdir -p "${STAGE_DIR}"
git -c safe.directory="${REPO_ROOT}" -C "${REPO_ROOT}" archive --format=tar "${GIT_REF}" | tar -x -C "${STAGE_DIR}"

# Exclude development/test-only trees and keep extension/ source without built binaries or node_modules
rm -rf \
    "${STAGE_DIR}/tests" \
    "${STAGE_DIR}/docker" \
    "${STAGE_DIR}/.github" \
    "${STAGE_DIR}/prototype" \
    "${STAGE_DIR}/extension/node_modules" \
    "${STAGE_DIR}/extension/dist" \
    "${STAGE_DIR}/extension/artifacts" \
    "${STAGE_DIR}/docs/screenshots" \
    "${STAGE_DIR}/docs/prototype.md" \
    "${STAGE_DIR}"/Lunvex_* \
    "${STAGE_DIR}/phpunit.xml.dist" \
    "${STAGE_DIR}/.gitignore" \
    "${STAGE_DIR}/.gitattributes" \
    "${STAGE_DIR}/.env" \
    "${STAGE_DIR}/vendor"

# Ensure public release archive contains no prebuilt extension packages or production catalog/updates manifests
if [ -d "${STAGE_DIR}/public/downloads/extensions" ]; then
    find "${STAGE_DIR}/public/downloads/extensions" -maxdepth 1 -type f \( -name '*.xpi' -o -name '*.zip' -o -name '*.json' \) -delete
fi

tar -C "${STAGE_PARENT}" --sort=name --numeric-owner -czf "${ARCHIVE_PATH}" "${PREFIX}"

if command -v sha256sum >/dev/null 2>&1; then
    (cd "${DIST_DIR}" && sha256sum "${PREFIX}.tar.gz" > "${PREFIX}.tar.gz.sha256")
    (cd "${DIST_DIR}" && sha256sum "${PREFIX}.tar.gz" > SHA256SUMS.txt)
else
    shasum -a 256 "${ARCHIVE_PATH}" > "${SHA_PATH}"
    cp "${SHA_PATH}" "${SUMS_PATH}"
fi

echo "Built deployment archive: ${ARCHIVE_PATH}"
cat "${SHA_PATH}"
