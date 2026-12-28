#!/usr/bin/env bash
# bin/build-pro.sh: produce the Plume Pro zip for Freemius.
# Usage: ./bin/build-pro.sh [--version 1.2.3] [--skip-build]
#   --skip-build  Skip the npm build (use when CI has already built assets).
#
# Writes only to dist-pro/, never dist/, so the WordPress.org release asset glob
# (dist/plume-*.zip) can never pick up the Pro zip. The Pro zip is never a public
# GitHub release asset.
#
# Stamps the Freemius product id and public key into the COPY of
# includes/Licensing/Freemius.php that goes into the zip. The source file keeps both
# constants empty on purpose, so that no CI job or development site starts the SDK.
# Both values are public by design. Never put a secret here.
set -euo pipefail

REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PRO_DIR="${REPO_DIR}/plume-pro"
PLUGIN_SLUG="plume-pro"
FS_PRODUCT_ID='47394'
FS_PUBLIC_KEY='pk_13a5ffff46c6804c7d02f772f9eeb'
FS_CLASS_FILE="includes/Licensing/Freemius.php"
FS_SDK_FILE="${PLUGIN_SLUG}/vendor/freemius/wordpress-sdk/start.php"
# The bundles of plume-pro/webpack.config.js. They are build output, so a zip made without
# `npm run build` would ship admin screens that load nothing.
PRO_BUNDLES=(calendar inbox plan-week site-setup site-words site-check)
VERSION=""
SKIP_BUILD=false

while [[ $# -gt 0 ]]; do
    case $1 in
        --version) VERSION="$2"; shift 2 ;;
        --skip-build) SKIP_BUILD=true; shift ;;
        *) shift ;;
    esac
done

# Fail closed: only a numeric product id and a public (pk_) key may be stamped.
if [[ ! "$FS_PRODUCT_ID" =~ ^[0-9]+$ ]]; then
    echo "build-pro: the Freemius product id must be numeric." >&2
    exit 1
fi
if [[ ! "$FS_PUBLIC_KEY" =~ ^pk_[A-Za-z0-9]+$ ]]; then
    echo "build-pro: the Freemius public key must start with pk_ and use letters and digits only." >&2
    exit 1
fi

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

# Stamp the Freemius product into the staged copy; the working tree is never touched.
STAMP_FILE="${BUILD_DIR}/${FS_CLASS_FILE}"
STAMP_ID_EMPTY="^[[:space:]]*public const PRODUCT_ID = '';[[:space:]]*\$"
STAMP_KEY_EMPTY="^[[:space:]]*public const PUBLIC_KEY = '';[[:space:]]*\$"
STAMP_ID_SET="^[[:space:]]*public const PRODUCT_ID = '${FS_PRODUCT_ID}';[[:space:]]*\$"
STAMP_KEY_SET="^[[:space:]]*public const PUBLIC_KEY = '${FS_PUBLIC_KEY}';[[:space:]]*\$"

stamp_fail() {
    echo "build-pro: $1" >&2
    rm -rf "${DIST_DIR}"
    exit 1
}

# grep -c exits 1 on zero matches, so the count is read with a fallback.
count_lines() {
    grep -cE -- "$1" "${STAMP_FILE}" || true
}

[[ -f "$STAMP_FILE" ]] || stamp_fail "${FS_CLASS_FILE} is missing from the staged plugin."
if [[ "$(count_lines "$STAMP_ID_EMPTY")" != "1" || "$(count_lines "$STAMP_KEY_EMPTY")" != "1" ]]; then
    stamp_fail "the stamp points moved: each empty PRODUCT_ID and PUBLIC_KEY constant must appear exactly once in ${FS_CLASS_FILE}. Update bin/build-pro.sh and FreemiusTest together."
fi

# sed -i.bak then rm works on both GNU and BSD sed.
sed -i.bak \
    -e "s/^\([[:space:]]*public const PRODUCT_ID = '\)';/\1${FS_PRODUCT_ID}';/" \
    -e "s/^\([[:space:]]*public const PUBLIC_KEY = '\)';/\1${FS_PUBLIC_KEY}';/" \
    "$STAMP_FILE"
rm -f "${STAMP_FILE}.bak"

if [[ "$(count_lines "$STAMP_ID_SET")" != "1" || "$(count_lines "$STAMP_KEY_SET")" != "1" ]]; then
    stamp_fail "the Freemius stamp did not apply to ${FS_CLASS_FILE}."
fi
if [[ "$(count_lines "$STAMP_ID_EMPTY")" != "0" || "$(count_lines "$STAMP_KEY_EMPTY")" != "0" ]]; then
    stamp_fail "an empty Freemius constant is left in ${FS_CLASS_FILE} after stamping."
fi

# Freemius reads the fs_dynamic_init( ... ) call when the zip is deployed and wants plain values
# written directly in it, so the call's own id and public key are stamped too (the staged copy
# only). Freemius rejects a call that is not given an array in place.
CALL_ID_LINE="^[[:space:]]*'id'[[:space:]]*=> self::product_id\\(\\),[[:space:]]*\$"
CALL_KEY_LINE="^[[:space:]]*'public_key'[[:space:]]*=> self::public_key\\(\\),[[:space:]]*\$"
if [[ "$(count_lines "$CALL_ID_LINE")" != "1" || "$(count_lines "$CALL_KEY_LINE")" != "1" ]]; then
    stamp_fail "the fs_dynamic_init() call moved: its 'id' and 'public_key' lines must each appear exactly once in ${FS_CLASS_FILE}. Update bin/build-pro.sh and FreemiusTest together."
fi
sed -i.bak \
    -e "s/^\([[:space:]]*'id'[[:space:]]*=> \)self::product_id(),/\1'${FS_PRODUCT_ID}',/" \
    -e "s/^\([[:space:]]*'public_key'[[:space:]]*=> \)self::public_key(),/\1'${FS_PUBLIC_KEY}',/" \
    "$STAMP_FILE"
rm -f "${STAMP_FILE}.bak"
if [[ "$(count_lines "^[[:space:]]*'id'[[:space:]]*=> '${FS_PRODUCT_ID}',[[:space:]]*\$")" != "1" || "$(count_lines "^[[:space:]]*'public_key'[[:space:]]*=> '${FS_PUBLIC_KEY}',[[:space:]]*\$")" != "1" ]]; then
    stamp_fail "the fs_dynamic_init() call did not get its id and public key."
fi
if ! grep -qzE "fs_dynamic_init\([[:space:]]*(\[|array\()" "$STAMP_FILE"; then
    stamp_fail "fs_dynamic_init() must be called with its settings array written in place, not a variable."
fi

if command -v php > /dev/null 2>&1; then
    php -l "$STAMP_FILE" > /dev/null || stamp_fail "${FS_CLASS_FILE} no longer parses after stamping."
fi
echo "Stamped Freemius product id ${FS_PRODUCT_ID} into the build."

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

# Check what ships, not what was staged: the zip must hold the stamped class and the SDK.
ZIP_FAILED=0
ZIP_CLASS="$(unzip -p "${ZIP_NAME}" "${PLUGIN_SLUG}/${FS_CLASS_FILE}" 2> /dev/null || true)"
if ! grep -qE -- "$STAMP_ID_SET" <<< "$ZIP_CLASS" || ! grep -qE -- "$STAMP_KEY_SET" <<< "$ZIP_CLASS"; then
    echo "build-pro: the zip does not hold the stamped Freemius product id and public key." >&2
    ZIP_FAILED=1
fi
# Read the listing first: a pipe into grep -q can SIGPIPE unzip and trip pipefail.
ZIP_LISTING="$(unzip -l "${ZIP_NAME}")"
if ! grep -qF -- " ${FS_SDK_FILE}" <<< "$ZIP_LISTING"; then
    echo "build-pro: the Freemius SDK (${FS_SDK_FILE}) is missing from the zip." >&2
    ZIP_FAILED=1
fi
for entry in "${PRO_BUNDLES[@]}"; do
    # index-rtl.css replaces index.css on right to left sites, so both must ship.
    for file in index.js index.css index-rtl.css index.asset.php; do
        bundle="${PLUGIN_SLUG}/assets/build/${entry}/${file}"
        if ! grep -qE -- " ${bundle//./\\.}\$" <<< "$ZIP_LISTING"; then
            echo "build-pro: ${bundle} is missing from the zip. Run 'npm run build' before packaging." >&2
            ZIP_FAILED=1
        fi
    done
done
if [[ "$ZIP_FAILED" -ne 0 ]]; then
    rm -f "${DIST_DIR}/${ZIP_NAME}"
    exit 1
fi

echo "Created: ${DIST_DIR}/${ZIP_NAME}"
unzip -l "${ZIP_NAME}" | tail -1
