#!/usr/bin/env bash
# bin/check-pro-msgids.sh: fail when a Plume Pro string appears in the free plugin.
# Usage: ./bin/check-pro-msgids.sh <plume-pro.pot> <free.pot>
#
# Make the free POT with `wp i18n make-pot ... --ignore-domain` so a Pro string that
# leaked into free code is caught whatever text domain it carries. Plugin header
# entries ("Author of the plugin" and so on) are skipped: both plugins share an author.
# This also skips the Pro plugin name "Plume Pro" when it only comes from the header;
# that is intentional, as the free plugin may name the add-on in its own strings.
# The everyday words in bin/pro-shared-msgids.txt may appear in both plugins.
set -euo pipefail

PRO_POT="${1:?Usage: check-pro-msgids.sh <plume-pro.pot> <free.pot>}"
FREE_POT="${2:?Usage: check-pro-msgids.sh <plume-pro.pot> <free.pot>}"

# Print each non-empty msgid that does not come from a plugin header.
code_msgids() {
    awk '
        /^#\. .* of the plugin$/ { header = 1; next }
        /^msgid "/ {
            if (!header && $0 != "msgid \"\"") { print }
            header = 0
            next
        }
        /^$/ { header = 0 }
    ' "$1" | sort -u
}

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
code_msgids "$PRO_POT" > "$WORK/pro"
code_msgids "$FREE_POT" > "$WORK/free"

if [[ ! -s "$WORK/pro" ]]; then
    echo "check-pro-msgids: no strings found in $PRO_POT" >&2
    exit 2
fi

ALLOWED="$(dirname "${BASH_SOURCE[0]}")/pro-shared-msgids.txt"
sed -e '/^#/d' -e '/^$/d' -e 's/.*/msgid "&"/' "$ALLOWED" > "$WORK/allowed"
# grep exits 1 when nothing is left, which is the passing case.
SHARED="$(comm -12 "$WORK/pro" "$WORK/free" | grep -vxF -f "$WORK/allowed" || true)"
if [[ -n "$SHARED" ]]; then
    echo "check-pro-msgids: Plume Pro strings found in the free plugin:" >&2
    echo "$SHARED" >&2
    exit 1
fi

echo "check-pro-msgids: OK, none of the $(wc -l < "$WORK/pro" | tr -d ' ') Plume Pro strings are in the free plugin, apart from the listed everyday words."
