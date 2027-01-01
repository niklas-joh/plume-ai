#!/usr/bin/env bash
# bin/check-wporg-zip.sh: fail when the WordPress.org zip contains Plume Pro or Freemius code,
# or is missing the compiled admin bundle.
# Usage: ./bin/check-wporg-zip.sh dist/plume-1.2.3.zip
#
# The free plugin on WordPress.org must never ship Pro code or the Freemius SDK.
# The compiled bundles in assets/ are build output and are not committed, so a zip made
# without `npm run build` would ship admin screens that load nothing. Check 0 catches that.
# Needs only unzip and grep, so it runs unchanged in CI and in release.yml.
set -euo pipefail

ZIP="${1:?Usage: check-wporg-zip.sh <zip>}"
if [[ ! -f "$ZIP" ]]; then
    echo "check-wporg-zip: no such file: $ZIP" >&2
    exit 2
fi

FAILED=0

# 0. Every compiled bundle must be in the zip, at the plugin root (see the note above). These are
# the entry points in webpack.config.js, so add a new one here too. JS + asset.php presence is
# treated as proof the build ran. Some screens, like commands, emit no CSS, but where there is an
# index.css there must be an index-rtl.css, which replaces it on right to left sites.
ZIP_LIST=$(unzip -Z1 "$ZIP")
for ENTRY in admin settings editor seo images background commands designer; do
    for FILE in index.js index.asset.php; do
        REQUIRED="assets/${ENTRY}/${FILE}"
        PATTERN="^[^/]+/${REQUIRED//./\\.}\$"
        if ! grep -qE "$PATTERN" <<< "$ZIP_LIST"; then
            echo "check-wporg-zip: ${REQUIRED} is missing. Run 'npm run build' before packaging." >&2
            FAILED=1
        fi
    done
    CSS_PATTERN="^[^/]+/assets/${ENTRY}/index\.css\$"
    RTL_PATTERN="^[^/]+/assets/${ENTRY}/index-rtl\.css\$"
    if grep -qE "$CSS_PATTERN" <<< "$ZIP_LIST" && ! grep -qE "$RTL_PATTERN" <<< "$ZIP_LIST"; then
        echo "check-wporg-zip: assets/${ENTRY}/index-rtl.css is missing. Run 'npm run build' before packaging." >&2
        FAILED=1
    fi
done

# The card drawn inside AI apps is put into its page by PHP, and has no right to left copy.
for FILE in index.js index.asset.php index.css; do
    if ! grep -qE "^[^/]+/assets/card/${FILE//./\\.}\$" <<< "$ZIP_LIST"; then
        echo "check-wporg-zip: assets/card/${FILE} is missing. Run 'npm run build' before packaging." >&2
        FAILED=1
    fi
done

# Pictures that are not built but must travel with the plugin: the photo on the first screen's
# sample page, the picture on the Plan and usage card and the example of each page design style
# and look.
for PICTURE in cafe site-setup design-{clear,magazine,mosaic,showcase,sidebar,poster} \
    feel-{theme,professional,stylish,playful,painted,strict,solid,colourful}; do
    if ! grep -qE "^[^/]+/assets/samples/${PICTURE}\.webp$" <<< "$ZIP_LIST"; then
        echo "check-wporg-zip: assets/samples/${PICTURE}.webp is missing." >&2
        FAILED=1
    fi
done

# The display font (its file name may carry a content hash) and its licence, which must travel with it.
for PATTERN in '^[^/]+/assets/fonts/fraunces-latin-600(\.[a-f0-9]+)?\.woff2$' '^[^/]+/assets/fonts/OFL\.txt$'; do
    if ! grep -qE "$PATTERN" <<< "$ZIP_LIST"; then
        echo "check-wporg-zip: the display font or its licence is missing (assets/fonts/). Run 'npm run build' before packaging." >&2
        FAILED=1
    fi
done

# The fonts of the looks' examples and their licence.
for FONT in public-sans-{400,700} bodoni-moda-400 jost-400 bagel-fat-one-400 nunito-400 caveat-brush-400 \
    karla-400 archivo-{400,700} dela-gothic-one-400 bricolage-grotesque-{400,700}; do
    if ! grep -qE "^[^/]+/assets/samples/fonts/${FONT}\.woff2$" <<< "$ZIP_LIST"; then
        echo "check-wporg-zip: assets/samples/fonts/${FONT}.woff2 is missing." >&2
        FAILED=1
    fi
done
if ! grep -qE '^[^/]+/assets/samples/fonts/OFL\.txt$' <<< "$ZIP_LIST"; then
    echo "check-wporg-zip: the licence of the looks' fonts is missing (assets/samples/fonts/OFL.txt)." >&2
    FAILED=1
fi

# 1. Paths that must never be in the zip.
FORBIDDEN_PATHS='(^|/)(plume-pro|freemius|includes/Pro)/'
PATH_HITS=$(unzip -Z1 "$ZIP" | grep -E "$FORBIDDEN_PATHS" || true)
if [[ -n "$PATH_HITS" ]]; then
    echo "check-wporg-zip: forbidden paths found:" >&2
    echo "$PATH_HITS" | head -20 >&2
    FAILED=1
fi

# 2. Freemius SDK and Plume Pro signatures in file contents.
# Allowed: checkout.freemius.com, customers.freemius.com and dashboard.freemius.com links,
# and the word "Freemius" in prose.
# CHANGELOG.md is skipped: it quotes pull request titles, not code.
SIGNATURES=(
    'fs_dynamic_init'
    'class Freemius'
    'freemius/wordpress-sdk'
    'api\.freemius\.com'
    'wp\.freemius\.com'
    'Plume\\{1,2}Pro\b'
    'plume_pro_'
    'plume-pro/v1'
    "'plume-pro'"
)

WORK_DIR="$(mktemp -d)"
trap 'rm -rf "$WORK_DIR"' EXIT
unzip -q "$ZIP" -d "$WORK_DIR"

# uninstall.php has to name Plume Pro's prefix to leave Pro's rows in place. Only that one
# expression is taken out before the search, so any other use of the prefix there still fails.
for script in "$WORK_DIR"/*/uninstall.php; do
    if [[ -f "$script" ]]; then
        sed "s/esc_like( 'plume_pro_' )/esc_like()/g" "$script" > "${script}.checked"
        mv "${script}.checked" "$script"
    fi
done

for signature in "${SIGNATURES[@]}"; do
    HITS=$(grep -rIlE --exclude='CHANGELOG.md' -e "$signature" "$WORK_DIR" | sed "s|^${WORK_DIR}/||" || true)
    if [[ -n "$HITS" ]]; then
        echo "check-wporg-zip: signature '${signature}' found in:" >&2
        echo "$HITS" | head -20 >&2
        FAILED=1
    fi
done

if [[ "$FAILED" -ne 0 ]]; then
    echo "check-wporg-zip: FAILED, see the messages above for $ZIP." >&2
    exit 1
fi

echo "check-wporg-zip: OK, $ZIP has the admin bundle and no Plume Pro or Freemius code."
