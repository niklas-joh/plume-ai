#!/usr/bin/env bash
# bin/check-wporg-zip.sh: fail when the WordPress.org zip contains Plume Pro code, a Freemius secret,
# Freemius code outside vendor/freemius, or the premium flavoured Freemius settings.
# Usage: ./bin/check-wporg-zip.sh dist/plume-1.2.3.zip
#
# The free plugin on WordPress.org may ship the Freemius SDK at <plugin folder>/vendor/freemius/ and
# the Freemius snippet in plume.php. It must never ship Plume Pro code, a Freemius secret key, or the
# premium flags (the repo copy of plume.php is the premium flavoured variant; bin/build-wporg.sh
# rewrites the shipped copy).
# Needs only unzip and grep, so it runs unchanged in CI and in release.yml.
set -euo pipefail

ZIP="${1:?Usage: check-wporg-zip.sh <zip>}"
if [[ ! -f "$ZIP" ]]; then
    echo "check-wporg-zip: no such file: $ZIP" >&2
    exit 2
fi

FAILED=0

ENTRIES="$(unzip -Z1 "$ZIP")"
# The plugin folder is the first path segment of the first entry (the zip holds one folder).
FOLDER="$(printf '%s\n' "$ENTRIES" | head -1 | cut -d/ -f1)"
# Escape regex metacharacters so the folder name can sit inside the allowed-path patterns.
FOLDER_RE="$(printf '%s' "$FOLDER" | sed 's/[][\.*^$+?(){}|]/\\&/g')"
SDK_RE="^${FOLDER_RE}/vendor/freemius/"
MAIN_RE="^${FOLDER_RE}/plume\.php$"

# 1. Paths that must never be in the zip.
FORBIDDEN_PATHS='(^|/)(plume-pro|includes/Pro|wordpress-sdk)/'
PATH_HITS=$(printf '%s\n' "$ENTRIES" | grep -E "$FORBIDDEN_PATHS" || true)
if [[ -n "$PATH_HITS" ]]; then
    echo "check-wporg-zip: forbidden paths found:" >&2
    echo "$PATH_HITS" | head -20 >&2
    FAILED=1
fi

# A freemius folder is allowed only as <plugin folder>/vendor/freemius; a second copy fails.
FREEMIUS_HITS=$(printf '%s\n' "$ENTRIES" | grep -E '(^|/)freemius(/|$)' | grep -vE "^${FOLDER_RE}/vendor/freemius(/|\$)" || true)
if [[ -n "$FREEMIUS_HITS" ]]; then
    echo "check-wporg-zip: freemius folder outside ${FOLDER}/vendor/freemius:" >&2
    echo "$FREEMIUS_HITS" | head -20 >&2
    FAILED=1
fi

WORK_DIR="$(mktemp -d)"
trap 'rm -rf "$WORK_DIR"' EXIT
unzip -q "$ZIP" -d "$WORK_DIR"

# 2. The main file must not require an SDK that is not in the zip (the plugin would fatal on load).
MAIN_FILE="${WORK_DIR}/${FOLDER}/plume.php"
if [[ -f "$MAIN_FILE" ]] && grep -q 'vendor/freemius/start\.php' "$MAIN_FILE"; then
    if ! printf '%s\n' "$ENTRIES" | grep -qx "${FOLDER}/vendor/freemius/start.php"; then
        echo "check-wporg-zip: plume.php requires vendor/freemius/start.php but the zip does not contain it." >&2
        FAILED=1
    fi
fi

# 3. Signatures in file contents.
# check_signature <regex> [<allowed path regex>]: report files that match the regex, ignoring files
# whose zip path matches the allowed pattern. CHANGELOG.md is skipped: it quotes pull request titles,
# not code. Allowed: checkout.freemius.com links and the word "Freemius" in prose.
check_signature() {
    local signature="$1" allowed="${2:-}" hits
    hits=$(grep -rIlE --exclude='CHANGELOG.md' -e "$signature" "$WORK_DIR" | sed "s|^${WORK_DIR}/||" || true)
    if [[ -n "$allowed" && -n "$hits" ]]; then
        hits=$(printf '%s\n' "$hits" | grep -vE "$allowed" || true)
    fi
    if [[ -n "$hits" ]]; then
        echo "check-wporg-zip: signature '${signature}' found in:" >&2
        echo "$hits" | head -20 >&2
        FAILED=1
    fi
}

# Freemius SDK: plume.php may initialise it, only vendor/freemius may hold its code. readme.txt may
# name the Freemius domains because WordPress.org requires every external service to be listed.
check_signature 'fs_dynamic_init' "${MAIN_RE}|${SDK_RE}"
check_signature 'class Freemius' "$SDK_RE"
check_signature 'freemius/wordpress-sdk' "$SDK_RE"
check_signature 'api\.freemius\.com' "${SDK_RE}|^${FOLDER_RE}/readme\.txt$"
check_signature 'wp\.freemius\.com' "${SDK_RE}|^${FOLDER_RE}/readme\.txt$"

# Plume Pro code: allowed nowhere, including inside the SDK folder.
check_signature 'Plume\\{1,2}Pro\b'
check_signature 'plume_pro_'
check_signature 'plume-pro/v1'
check_signature "'plume-pro'"

# Freemius secrets: allowed nowhere, including the SDK folder and plume.php. The same two patterns
# as bin/build-pro.sh.
check_signature "(^|[^A-Za-z0-9_])sk_[^'\"[:space:]]{20,}"
check_signature "['\"]secret_key['\"][[:space:]]*=>[[:space:]]*['\"][^'\"]+['\"]"

# Premium flavoured settings: the repo plume.php carries them, the free zip must not. Line based
# over the whole zip, with either quote style and any case of true; plume.php is checked again below
# on its whitespace-collapsed text, so a reformatted snippet cannot slip through.
check_signature 'wp_org_gatekeeper'
check_signature "['\"]is_premium(_only)?['\"][[:space:]]*=>[[:space:]]*[Tt][Rr][Uu][Ee]"
check_signature 'set_basename\([[:space:]]*[Tt][Rr][Uu][Ee]'

# plume.php fails closed: collapse all whitespace and newlines so a key and its value on separate
# lines still match, refuse any premium setting, and require the free settings to be present.
if [[ -f "$MAIN_FILE" ]] && grep -qi 'fs_dynamic_init' "$MAIN_FILE"; then
    MAIN_FLAT="$(tr -s '[:space:]' ' ' < "$MAIN_FILE")"
    for flag in is_premium is_premium_only; do
        if grep -qiE "['\"]${flag}['\"][[:space:]]*=>[[:space:]]*true" <<<"$MAIN_FLAT"; then
            echo "check-wporg-zip: premium flag '${flag}' is true in plume.php." >&2
            FAILED=1
        elif ! grep -qiE "['\"]${flag}['\"][[:space:]]*=>[[:space:]]*false" <<<"$MAIN_FLAT"; then
            echo "check-wporg-zip: premium flag '${flag}' is not set to false in plume.php." >&2
            FAILED=1
        fi
    done
    if grep -qiE 'set_basename\([[:space:]]*true' <<<"$MAIN_FLAT"; then
        echo "check-wporg-zip: plume.php still calls set_basename with true." >&2
        FAILED=1
    elif ! grep -qiE 'set_basename\([[:space:]]*false' <<<"$MAIN_FLAT"; then
        echo "check-wporg-zip: plume.php does not call set_basename with false." >&2
        FAILED=1
    fi
fi

if [[ "$FAILED" -ne 0 ]]; then
    echo "check-wporg-zip: FAILED, $ZIP contains Plume Pro code, a Freemius secret, premium settings or Freemius code outside vendor/freemius." >&2
    exit 1
fi

echo "check-wporg-zip: OK, $ZIP contains no Plume Pro code and Freemius only in vendor/freemius."
