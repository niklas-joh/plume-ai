#!/usr/bin/env bash
# bin/build-wporg.sh — produce a WP.org-ready zip of the plugin.
# Usage: ./bin/build-wporg.sh [--version 1.2.3] [--skip-build]
#   --skip-build  Skip npm and composer steps (use when CI has already run them).
set -euo pipefail

PLUGIN_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PLUGIN_SLUG="plume"
VERSION=""
SKIP_BUILD=false

while [[ $# -gt 0 ]]; do
    case $1 in
        --version) VERSION="$2"; shift 2 ;;
        --skip-build) SKIP_BUILD=true; shift ;;
        *) shift ;;
    esac
done

# Fall back to version from main plugin file
if [[ -z "$VERSION" ]]; then
    VERSION=$(grep "Version:" "${PLUGIN_DIR}/plume.php" | head -1 | sed 's/.*Version:[[:space:]]*//' | tr -d '[:space:]')
fi

DIST_DIR="${PLUGIN_DIR}/dist"
ZIP_NAME="${PLUGIN_SLUG}-${VERSION}.zip"
BUILD_DIR="${DIST_DIR}/${PLUGIN_SLUG}"

echo "Building ${PLUGIN_SLUG} v${VERSION}..."

# Clean previous build
rm -rf "${DIST_DIR}"
mkdir -p "${BUILD_DIR}"

if [[ "$SKIP_BUILD" == "false" ]]; then
    echo "Running npm build..."
    cd "${PLUGIN_DIR}" && npm run build

    echo "Installing PHP dependencies..."
    cd "${PLUGIN_DIR}" && composer install --no-dev --optimize-autoloader --no-interaction
fi

# Copy only production files (allowlist — safe by default, new dev tooling never leaks in).
# Dotfiles are excluded first so dependency metadata (.gitignore, .editorconfig, …) never ships.
rsync -a \
    --exclude='.*' \
    --include='includes/***' \
    --include='languages/***' \
    --include='vendor/***' \
    --include='assets/***' \
    --include='composer.json' \
    --include='composer.lock' \
    --include='plume.php' \
    --include='readme.txt' \
    --include='uninstall.php' \
    --include='CHANGELOG.md' \
    --exclude='*' \
    "${PLUGIN_DIR}/" "${BUILD_DIR}/"

# The repo's plume.php is the premium flavoured variant (it carries the owner's Freemius snippet with
# the premium flags). The WordPress.org zip is the free build, so rewrite the shipped copy only: drop
# the wp_org_gatekeeper line and the two comment lines above it, and turn the premium flags off.
# Line based on purpose, so a change in the snippet's shape fails the checks below instead of passing.
MAIN_FILE="${BUILD_DIR}/plume.php"
GATEKEEPER_LINE=$(grep -n "'wp_org_gatekeeper'" "${MAIN_FILE}" | head -1 | cut -d: -f1 || true)
if [[ -n "${GATEKEEPER_LINE}" ]]; then
    if [[ "${GATEKEEPER_LINE}" -lt 3 ]] || [[ "$(sed -n "$((GATEKEEPER_LINE - 2)),$((GATEKEEPER_LINE - 1))p" "${MAIN_FILE}" | grep -cE '^[[:space:]]*//')" -ne 2 ]]; then
        echo "build-wporg: the two lines above wp_org_gatekeeper are not comments; the Freemius snippet changed shape." >&2
        exit 1
    fi
    sed -i.bak "$((GATEKEEPER_LINE - 2)),${GATEKEEPER_LINE}d" "${MAIN_FILE}"
fi
sed -i.bak -E \
    -e "s/(['\"]is_premium['\"][[:space:]]*=>[[:space:]]*)[Tt][Rr][Uu][Ee]/\1false/" \
    -e "s/(['\"]is_premium_only['\"][[:space:]]*=>[[:space:]]*)[Tt][Rr][Uu][Ee]/\1false/" \
    -e "s/(set_basename\([[:space:]]*)[Tt][Rr][Uu][Ee]/\1false/" \
    "${MAIN_FILE}"
rm -f "${MAIN_FILE}.bak"

# Fail closed: check the whitespace-collapsed text, so a snippet reformatted over several lines that the
# line based rewrite could not change is refused too. The free settings must be present, not just the
# premium ones absent (bin/check-wporg-zip.sh repeats these checks on the zip).
MAIN_FLAT="$(tr -s '[:space:]' ' ' < "${MAIN_FILE}")"
if grep -qiE "wp_org_gatekeeper|['\"]is_premium(_only)?['\"][[:space:]]*=>[[:space:]]*true|set_basename\([[:space:]]*true" <<<"${MAIN_FLAT}" \
    || ! grep -qiE "['\"]is_premium['\"][[:space:]]*=>[[:space:]]*false" <<<"${MAIN_FLAT}" \
    || ! grep -qiE "['\"]is_premium_only['\"][[:space:]]*=>[[:space:]]*false" <<<"${MAIN_FLAT}" \
    || ! grep -qiE "set_basename\([[:space:]]*false" <<<"${MAIN_FLAT}"; then
    echo "build-wporg: the shipped plume.php does not have the free Freemius settings (flags false, set_basename false, no gatekeeper)." >&2
    exit 1
fi
php -l "${MAIN_FILE}" >/dev/null

# Create zip
cd "${DIST_DIR}"
zip -r "${ZIP_NAME}" "${PLUGIN_SLUG}/"
echo "Created: ${DIST_DIR}/${ZIP_NAME}"

# Show contents summary
echo ""
echo "Contents:"
unzip -l "${ZIP_NAME}" | tail -5
