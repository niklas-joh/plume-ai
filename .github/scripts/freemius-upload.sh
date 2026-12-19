#!/usr/bin/env bash
# Uploads the Plume Pro zip to Freemius and, unless held, releases it to buyers.
#
# Usage: FREEMIUS_DEPLOY_TOKEN=... [FREEMIUS_AUTO_RELEASE=false] \
#          .github/scripts/freemius-upload.sh path/to/plume-pro-X.Y.Z.zip
#
# What it does, in order:
#   1. Checks the zip is what bin/build-pro.sh makes: right name, one root folder, version
#      header matching the file name, the Freemius product id stamped, no secret key.
#   2. Asks Freemius whether that version is already there (so a re-run is harmless).
#   3. Uploads it. Freemius keeps a new upload as "pending", which no buyer can see, and
#      the script fails loudly if it is anything else at that point. Freemius answers a
#      good upload with HTTP 201 (its docs say 200), so both count. If it says the version
#      already exists although the list did not show it (seen on 18 Dec, right after a
#      first upload), the script asks for the latest deployment of any kind and carries on.
#   4. Sets it to "released" so licence holders get the update. Set FREEMIUS_AUTO_RELEASE to
#      "false" to stop after step 3 and leave the version pending for a dashboard release.
#      A pending version found from an earlier run is released the same way.
#
# It never sets "beta", never touches a version that is already released or beta, and never
# deletes anything. If step 4 fails the version stays pending, which is the safe side.
#
# API (checked against https://api.freemius.com/v1/openapi.json on 8 and 18 Dec 2026):
#   GET  /v1/products/{id}/tags.json            list versions (paged with count and offset)
#   GET  /v1/products/{id}/tags/latest.json     latest version of a kind (type=pending or all)
#   POST /v1/products/{id}/tags.json            multipart/form-data, field "file" (zip), no "data" for plugins
#   PUT  /v1/products/{id}/tags/{tag_id}.json   application/json, {"release_mode": "released"}
# Auth: "Authorization: Bearer <API Bearer Authorization Token>" from the product's Settings.
#
# The token is read from the environment only. It goes to curl through a header file in a
# private temp directory, never on the command line, and is never printed.
set -euo pipefail

API="https://api.freemius.com/v1"
# Must match FS_PRODUCT_ID in bin/build-pro.sh. Step 1 fails the upload if the zip disagrees.
PRODUCT_ID="47394"
SLUG="plume-pro"
PAGE_SIZE=50
MAX_PAGES=20
AUTO_RELEASE="${FREEMIUS_AUTO_RELEASE:-true}"
[[ "$AUTO_RELEASE" == "true" || "$AUTO_RELEASE" == "false" ]] || {
    echo "::error::freemius-upload: FREEMIUS_AUTO_RELEASE must be true or false." >&2
    exit 1
}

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
# Freemius reads this call on deployment and refuses it unless the settings array is in the call.
grep -qzE "fs_dynamic_init\([[:space:]]*(\[|array\()" <<< "$FS_CLASS" || fail "fs_dynamic_init() in the zip must be given its settings array written directly in the call, not a variable (Freemius would reject the upload)."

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

summary() {
    {
        echo "### Freemius upload"
        printf '%s\n' "$@"
    } >> "${GITHUB_STEP_SUMMARY:-/dev/null}"
}

# Sets a deployment to "released". On any problem the version simply stays pending.
release() {
    local tag_id="$1"
    [[ "$tag_id" =~ ^[0-9]+$ ]] || fail "Freemius gave no usable deployment id, so ${VERSION} stays pending. Release it in the dashboard."
    local code
    code="$(api -X PUT -H 'Content-Type: application/json' --data '{"release_mode":"released"}' "${API}/products/${PRODUCT_ID}/tags/${tag_id}.json")" || fail "could not reach Freemius; ${VERSION} stays pending."
    [[ "$code" == "200" ]] || fail "releasing ${VERSION} failed with HTTP ${code}: $(explain). It stays pending."
    [[ "$(jq -r '.release_mode // empty' "$WORK/body.json")" == "released" ]] || fail "Freemius did not confirm the release of ${VERSION}. Check the dashboard."
    echo "::notice::Released ${SLUG} ${VERSION} on Freemius (deployment ${tag_id})."
}

# What to do with a version that is already on Freemius. Never returns.
handle_existing() {
    local mode="$1" found_id="$2"
    # The mode comes from the API and is printed below, so only plain words pass.
    [[ "$mode" =~ ^[a-z_]+$ ]] || mode="unknown"
    if [[ "$mode" == "pending" && "$AUTO_RELEASE" == "true" ]]; then
        echo "Version ${VERSION} is on Freemius but still pending (an earlier run stopped before releasing it). Releasing it."
        release "$found_id"
        summary "Version **${VERSION}** was already uploaded and pending. It is now **released**."
        exit 0
    fi
    echo "::notice::Version ${VERSION} is already on Freemius (release mode: ${mode}). Nothing uploaded."
    summary "Version **${VERSION}** is already on Freemius with release mode **${mode}**. Nothing was changed."
    exit 0
}

# The id and release mode of whatever is in $WORK/body.json.
body_id() { jq -r '.id // empty' "$WORK/body.json"; }
body_mode() { jq -r '.release_mode // "unknown"' "$WORK/body.json"; }

# True when the latest deployment of the given kind (pending or all) is this version. The body
# is left in $WORK/body.json. Any other answer counts as "not this version".
latest_is_this_version() {
    local code
    code="$(api "${API}/products/${PRODUCT_ID}/tags/latest.json?type=$1")" || return 1
    [[ "$code" == "200" ]] || return 1
    jq -e --arg v "$VERSION" '.version == $v' "$WORK/body.json" > /dev/null
}

# Freemius refused the upload because this version exists, but the list did not show it.
# Find it another way, and handle it like a version found in the list. Never returns.
recover_from_duplicate() {
    echo "::warning::Freemius says ${VERSION} already exists, although the version list did not show it. Looking for it directly."
    if latest_is_this_version pending; then
        handle_existing pending "$(body_id)"
    fi
    if latest_is_this_version all; then
        handle_existing "$(body_mode)" "$(body_id)"
    fi
    fail "Freemius says ${VERSION} already exists but did not show it. In the Freemius dashboard (Plume Pro, Deployment) set ${VERSION} to Released, then run this again."
}

# ── 2. Is this version already there? ──────────────────────────────────────
offset=0
for (( page = 0; page < MAX_PAGES; page++ )); do
    code="$(api "${API}/products/${PRODUCT_ID}/tags.json?count=${PAGE_SIZE}&offset=${offset}")" || fail "could not reach Freemius."
    [[ "$code" == "200" ]] || fail "listing versions failed with HTTP ${code}: $(explain)"
    jq -e '.tags | type == "array"' "$WORK/body.json" > /dev/null || fail "Freemius sent a version list in a shape this script does not know."

    # A tag counts as found even if Freemius left its release mode out.
    found="$(jq -c --arg v "$VERSION" '[.tags[] | select(.version == $v)] | if length == 0 then empty else {id: .[0].id, mode: (.[0].release_mode // "unknown")} end' "$WORK/body.json")"
    if [[ -n "$found" ]]; then
        handle_existing "$(jq -r '.mode' <<< "$found")" "$(jq -r '.id // empty' <<< "$found")"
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
if [[ "$code" == "400" && "$(jq -r '(.error // .) | .code // empty' "$WORK/body.json" 2> /dev/null)" == "duplicate_plugin_version" ]]; then
    recover_from_duplicate
fi
# Freemius answers 201 for a created deployment, although its docs say 200.
[[ "$code" == "200" || "$code" == "201" ]] || fail "the upload failed with HTTP ${code}: $(explain)"

got_version="$(jq -r '.version // empty' "$WORK/body.json")"
got_mode="$(jq -r '.release_mode // empty' "$WORK/body.json")"
got_id="$(jq -r '.id // empty' "$WORK/body.json")"
[[ "$got_version" == "$VERSION" ]] || fail "Freemius accepted a file but reports version '${got_version}', not ${VERSION}. Check the dashboard."
if [[ "$got_mode" != "pending" ]]; then
    fail "Freemius reports release mode '${got_mode}', not 'pending'. Check the dashboard now: version ${VERSION} may already be visible to buyers."
fi

echo "Uploaded ${SLUG} ${VERSION} (deployment ${got_id}), release mode pending."

# ── 4. Release, unless held ────────────────────────────────────────────────
if [[ "$AUTO_RELEASE" == "true" ]]; then
    release "$got_id"
    summary "Uploaded **${SLUG} ${VERSION}** (deployment ${got_id}) and set it to **released**." "" "To hold future versions back, set the repository variable FREEMIUS_AUTO_RELEASE to false."
else
    echo "::notice::FREEMIUS_AUTO_RELEASE is false, so ${VERSION} stays pending."
    summary "Uploaded **${SLUG} ${VERSION}** (deployment ${got_id}). Release mode is **pending**, so no buyer can see it." "" "To release it: Freemius dashboard, Plume Pro, Deployment, then set version ${VERSION} to Released."
fi
