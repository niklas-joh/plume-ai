#!/usr/bin/env bash
# bin/apply-free-freemius-flavour.sh: turn the premium flavoured plume.php into the free one, in place.
# Usage: ./bin/apply-free-freemius-flavour.sh path/to/plume.php
#
# The repo copy of plume.php carries the owner's Freemius snippet with the premium flags, so the premium
# flow can be tried locally. Everything that must behave like the WordPress.org plugin runs the free
# flavour instead: bin/build-wporg.sh applies this to the shipped copy, and the CI jobs that load the
# checkout's plume.php (wp-env) apply it before starting wp-env. The rewrite drops the wp_org_gatekeeper
# line and the two comment lines above it, turns is_premium and is_premium_only off and passes false to
# set_basename. Running it twice is harmless.
#
# Line based on purpose, so a change in the snippet's shape fails the checks below instead of passing.
set -euo pipefail

FILE="${1:?Usage: apply-free-freemius-flavour.sh <path-to-plume.php>}"
if [[ ! -f "$FILE" ]]; then
    echo "apply-free-freemius-flavour: no such file: $FILE" >&2
    exit 2
fi

GATEKEEPER_LINE=$(grep -n "'wp_org_gatekeeper'" "${FILE}" | head -1 | cut -d: -f1 || true)
if [[ -n "${GATEKEEPER_LINE}" ]]; then
    if [[ "${GATEKEEPER_LINE}" -lt 3 ]] || [[ "$(sed -n "$((GATEKEEPER_LINE - 2)),$((GATEKEEPER_LINE - 1))p" "${FILE}" | grep -cE '^[[:space:]]*//')" -ne 2 ]]; then
        echo "apply-free-freemius-flavour: the two lines above wp_org_gatekeeper are not comments; the Freemius snippet changed shape." >&2
        exit 1
    fi
    sed -i.bak "$((GATEKEEPER_LINE - 2)),${GATEKEEPER_LINE}d" "${FILE}"
fi
sed -i.bak -E \
    -e "s/(['\"]is_premium['\"][[:space:]]*=>[[:space:]]*)[Tt][Rr][Uu][Ee]/\1false/" \
    -e "s/(['\"]is_premium_only['\"][[:space:]]*=>[[:space:]]*)[Tt][Rr][Uu][Ee]/\1false/" \
    -e "s/(set_basename\([[:space:]]*)[Tt][Rr][Uu][Ee]/\1false/" \
    "${FILE}"
rm -f "${FILE}.bak"

# Fail closed: check the whitespace-collapsed text, so a snippet reformatted over several lines that the
# line based rewrite could not change is refused too. The free settings must be present, not just the
# premium ones absent (bin/check-wporg-zip.sh repeats these checks on the zip).
MAIN_FLAT="$(tr -s '[:space:]' ' ' < "${FILE}")"
if grep -qiE "wp_org_gatekeeper|['\"]is_premium(_only)?['\"][[:space:]]*=>[[:space:]]*true|set_basename\([[:space:]]*true" <<<"${MAIN_FLAT}" \
    || ! grep -qiE "['\"]is_premium['\"][[:space:]]*=>[[:space:]]*false" <<<"${MAIN_FLAT}" \
    || ! grep -qiE "['\"]is_premium_only['\"][[:space:]]*=>[[:space:]]*false" <<<"${MAIN_FLAT}" \
    || ! grep -qiE "set_basename\([[:space:]]*false" <<<"${MAIN_FLAT}"; then
    echo "apply-free-freemius-flavour: plume.php does not have the free Freemius settings (flags false, set_basename false, no gatekeeper)." >&2
    exit 1
fi
if command -v php > /dev/null; then
    php -l "${FILE}" > /dev/null
fi

