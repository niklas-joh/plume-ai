#!/usr/bin/env bash
# Uploads the Plume Pro zip to Freemius as a NEW, UNRELEASED version.
#
# Usage: FREEMIUS_DEPLOY_TOKEN=... .github/scripts/freemius-upload.sh path/to/plume-pro-X.Y.Z.zip
#
# What it does, in order:
#   1. Checks the zip is what bin/build-pro.sh makes: right name, one root folder, version
#      header matching the file name, the Freemius product id stamped, no secret key.
#   2. Asks Freemius whether that version is already there (so a re-run is harmless).
#   3. Uploads it. Freemius keeps a new upload as "pending", which no buyer can see.
#
# What it never does: set the release mode to "released" or "beta". The owner does that in
# the Freemius dashboard. If Freemius ever answers with anything other than "pending", the
# script fails loudly so nobody assumes buyers are safe.
#
# API (checked against https://api.freemius.com/v1/openapi.json on 8 Dec 2026):
#   GET  /v1/products/{id}/tags.json   list versions (paged with count and offset)
#   POST /v1/products/{id}/tags.json   multipart/form-data, field "file" (zip), no "data" for plugins
# Auth: "Authorization: Bearer <API Bearer Authorization Token>" from the product's Settings.
#
# The token is read from the environment only. It goes to curl through a header file in a
# private temp directory, never on the command line, and is never printed.
set -euo pipefail

API="https://api.freemius.com/v1"
PRODUCT_ID="47394"
SLUG="plume-pro"
PAGE_SIZE=50
MAX_PAGES=20

fail() {
    echo "::error::freemius-upload: $1" >&2
    exit 1
}

ZIP="${1:-}"
[[ -n "$ZIP" && -f "$ZIP" ]] || fail "give the path of the Pro zip as the first argument."
[[ -n "${FREEMIUS_DEPLOY_TOKEN:-}" ]] || fail "FREEMIUS_DEPLOY_TOKEN is not set."

NAME="$(basename "$ZIP")"
if [[ ! "$NAME" =~ ^${SLUG}-([0-9]+\.[0-9]+\.[0-9]+)\.zip$ ]]; then
    fail "the zip must be named ${SLUG}-X.Y.Z.zip (got ${NAME})."
fi
VERSION="${BASH_REMATCH[1]}"

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

# ── 1. Check the zip ───────────────────────────────────────────────────────
LISTING="$(unzip -Z1 "$ZIP")" || fail "the zip cannot be read."
if grep -qvE "^${SLUG}/" <<< "$LISTING"; then
    fail "every file in the zip must sit inside ${SLUG}/."
fi
grep -qxF "${SLUG}/${SLUG}.php" <<< "$LISTING" || fail "${SLUG}/${SLUG}.php is missing from the zip."
grep -qxF "${SLUG}/includes/Licensing/Freemius.php" <<< "$LISTING" || fail "the Freemius class is missing from the zip."
grep -qF "${SLUG}/vendor/freemius/wordpress-sdk/start.php" <<< "$LISTING" || fail "the Freemius SDK is missing from the zip."

# grep exits 1 when the header is missing; the check below gives the friendly message.
HEADER_VERSION="$(unzip -p "$ZIP" "${SLUG}/${SLUG}.php" | grep -m1 -E '^[[:space:]*]*Version:' | sed -E 's/.*Version:[[:space:]]*//' | tr -d '[:space:]' || true)"
[[ "$HEADER_VERSION" == "$VERSION" ]] || fail "the plugin header says ${HEADER_VERSION:-nothing} but the file name says ${VERSION}."

FS_CLASS="$(unzip -p "$ZIP" "${SLUG}/includes/Licensing/Freemius.php")"
grep -qE "public const PRODUCT_ID = '${PRODUCT_ID}';" <<< "$FS_CLASS" || fail "the zip does not carry Freemius product id ${PRODUCT_ID}."
grep -qE "public const PUBLIC_KEY = 'pk_[A-Za-z0-9]+';" <<< "$FS_CLASS" || fail "the zip does not carry a Freemius public key."

mkdir "$WORK/unzipped"
unzip -q "$ZIP" -d "$WORK/unzipped"
if grep -rIlE "(^|[^A-Za-z0-9_])sk_[^'\"[:space:]]{20,}" "$WORK/unzipped" > /dev/null; then
    fail "something that looks like a Freemius secret key (sk_...) is in the zip."
fi
echo "Zip checks passed for ${SLUG} ${VERSION}."

# ── Talk to Freemius ───────────────────────────────────────────────────────
( umask 077; printf 'Authorization: Bearer %s\n' "$FREEMIUS_DEPLOY_TOKEN" > "$WORK/auth" )

# Prints the HTTP status and leaves the body in $WORK/body.json.
api() {
    curl -sS --max-time 600 -o "$WORK/body.json" -w '%{http_code}' -H "@$WORK/auth" "$@"
}

explain() {
    # Error bodies carry a type, message and code; nothing from our request headers.
    jq -r '(.error // .) | "\(.type // "error"): \(.message // "no message") (\(.code // "no code"))"' "$WORK/body.json" 2> /dev/null || echo "no readable error body"
}

# ── 2. Is this version already there? ──────────────────────────────────────
offset=0
for (( page = 0; page < MAX_PAGES; page++ )); do
    code="$(api "${API}/products/${PRODUCT_ID}/tags.json?count=${PAGE_SIZE}&offset=${offset}")" || fail "could not reach Freemius."
    [[ "$code" == "200" ]] || fail "listing versions failed with HTTP ${code}: $(explain)"
    jq -e '.tags | type == "array"' "$WORK/body.json" > /dev/null || fail "Freemius sent a version list in a shape this script does not know."

    # A tag counts as found even if Freemius left its release mode out.
    mode="$(jq -r --arg v "$VERSION" '[.tags[] | select(.version == $v)] | if length == 0 then empty else (.[0].release_mode // "unknown") end' "$WORK/body.json")"
    if [[ -n "$mode" ]]; then
        echo "::notice::Version ${VERSION} is already on Freemius (release mode: ${mode}). Nothing uploaded."
        {
            echo "### Freemius upload"
            echo "Version **${VERSION}** is already on Freemius with release mode **${mode}**. Nothing was uploaded."
        } >> "${GITHUB_STEP_SUMMARY:-/dev/null}"
        exit 0
    fi

    count="$(jq '.tags | length' "$WORK/body.json")"
    (( count == PAGE_SIZE )) || break
    offset=$(( offset + PAGE_SIZE ))
done
# Fail closed: if the list kept filling every page, we could not prove the version is absent.
if (( page == MAX_PAGES )); then
    fail "more than $(( MAX_PAGES * PAGE_SIZE )) versions listed; cannot tell whether ${VERSION} exists."
fi

# ── 3. Upload ──────────────────────────────────────────────────────────────
echo "Uploading ${NAME} to Freemius product ${PRODUCT_ID}..."
code="$(api -X POST -F "file=@${ZIP};type=application/zip" "${API}/products/${PRODUCT_ID}/tags.json")" || fail "could not reach Freemius."
[[ "$code" == "200" ]] || fail "the upload failed with HTTP ${code}: $(explain)"

got_version="$(jq -r '.version // empty' "$WORK/body.json")"
got_mode="$(jq -r '.release_mode // empty' "$WORK/body.json")"
got_id="$(jq -r '.id // empty' "$WORK/body.json")"
[[ "$got_version" == "$VERSION" ]] || fail "Freemius accepted a file but reports version '${got_version}', not ${VERSION}. Check the dashboard."
if [[ "$got_mode" != "pending" ]]; then
    fail "Freemius reports release mode '${got_mode}', not 'pending'. Check the dashboard now: buyers may be able to see version ${VERSION}."
fi

echo "::notice::Uploaded ${SLUG} ${VERSION} to Freemius (deployment ${got_id}), release mode pending. Nobody can download it until it is released in the dashboard."
{
    echo "### Freemius upload"
    echo "Uploaded **${SLUG} ${VERSION}** (deployment ${got_id}). Release mode is **pending**, so no buyer can see it."
    echo
    echo "To release it: Freemius dashboard, Plume Pro, Deployment, then set version ${VERSION} to Released."
} >> "${GITHUB_STEP_SUMMARY:-/dev/null}"
