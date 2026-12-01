#!/usr/bin/env bash
# bin/build-pro.sh: produce the Plume Pro zip for Freemius.
# Usage: ./bin/build-pro.sh [--version 1.2.3] [--skip-build]
#   --skip-build  Skip the npm build (use when CI has already built assets).
#
# Writes only to dist-pro/, never dist/, so the WordPress.org release asset glob
# (dist/plume-*.zip) can never pick up the Pro zip. The Pro zip is never a public
# GitHub release asset.
set -euo pipefail

REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PRO_DIR="${REPO_DIR}/plume-pro"
PLUGIN_SLUG="plume-pro"
VERSION=""
SKIP_BUILD=false

while [[ $# -gt 0 ]]; do
    case $1 in
        --version) VERSION="$2"; shift 2 ;;
        --skip-build) SKIP_BUILD=true; shift ;;
        *) shift ;;
    esac
done

if [[ -z "$VERSION" ]]; then
    VERSION=$(grep "Version:" "${PRO_DIR}/plume-pro.php" | head -1 | sed 's/.*Version:[[:space:]]*//' | tr -d '[:space:]')
fi

DIST_DIR="${REPO_DIR}/dist-pro"
ZIP_NAME="${PLUGIN_SLUG}-${VERSION}.zip"
BUILD_DIR="${DIST_DIR}/${PLUGIN_SLUG}"

echo "Building ${PLUGIN_SLUG} v${VERSION}..."

# Clean only dist-pro/; dist/ belongs to build-wporg.sh.
rm -rf "${DIST_DIR}"
mkdir -p "${BUILD_DIR}"

if [[ "$SKIP_BUILD" == "false" && -f "${PRO_DIR}/webpack.config.js" ]]; then
    echo "Running npm build:pro..."
    cd "${REPO_DIR}" && npm run build:pro
fi

# Pro's vendor/ holds the Freemius SDK, so it is always installed fresh without dev packages.
echo "Installing Plume Pro PHP dependencies..."
composer install --working-dir="${PRO_DIR}" --no-dev --optimize-autoloader --no-interaction --prefer-dist

# Allow-list copy: new tooling in plume-pro/ never leaks into the zip. Dotfiles and
# Markdown are left out (the SDK's README has a sample secret key).
rsync -a \
    --exclude='.*' \
    --exclude='*.md' \
    --include='includes/***' \
    --include='assets/***' \
    --include='languages/***' \
    --include='vendor/***' \
    --include='plume-pro.php' \
    --include='readme.txt' \
    --exclude='*' \
    "${PRO_DIR}/" "${BUILD_DIR}/"

cd "${DIST_DIR}"
zip -rq "${ZIP_NAME}" "${PLUGIN_SLUG}/"

# Secret guard: a Freemius secret key must never ship.
SECRET_FAILED=0
CONTENT_DIR="${BUILD_DIR}"
if [[ -n "${PLUME_PRO_FS_SECRET_KEY:-}" ]] && grep -rqF -- "${PLUME_PRO_FS_SECRET_KEY}" "${CONTENT_DIR}"; then
    echo "build-pro: the PLUME_PRO_FS_SECRET_KEY value is in the zip." >&2
    SECRET_FAILED=1
fi
if grep -rIlE "['\"]secret_key['\"][[:space:]]*=>[[:space:]]*['\"][^'\"]+['\"]" "${CONTENT_DIR}"; then
    echo "build-pro: a literal secret_key value is in the zip (files above)." >&2
    SECRET_FAILED=1
fi
if grep -rIlE "(^|[^A-Za-z0-9_])sk_[^'\"[:space:]]{20,}" "${CONTENT_DIR}"; then
    echo "build-pro: something that looks like a Freemius secret key (sk_...) is in the zip (files above)." >&2
    SECRET_FAILED=1
fi
if [[ "$SECRET_FAILED" -ne 0 ]]; then
    rm -f "${DIST_DIR}/${ZIP_NAME}"
    exit 1
fi

echo "Created: ${DIST_DIR}/${ZIP_NAME}"
unzip -l "${ZIP_NAME}" | tail -1
