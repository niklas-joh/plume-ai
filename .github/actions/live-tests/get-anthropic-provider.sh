#!/usr/bin/env bash
# Puts the pinned Anthropic provider plugin in .artifacts/connected-provider/, for the
# tests that run on Claude connected in WordPress. Run from the repository root.
# It leaves ai-provider-for-anthropic/plugin.php in that folder, which action.yml and
# tests/E2E/playwright/helpers/connected-claude.php name.
#
# The copy is checked before it is unpacked, because it is the code that is handed the
# API key. Keep this file under .github/actions/live-tests/ so a change to it goes to
# the owner.
set -euo pipefail

version=1.0.6
checksum=873819c19d994a88902dd0cb91384d6cf6d19ca1771fd6ff2ec64c2a490f24ff
dir=.artifacts/connected-provider

mkdir -p "$dir"
curl --fail --silent --show-error --location --retry 3 \
  --output "$dir/provider.zip" \
  "https://downloads.wordpress.org/plugin/ai-provider-for-anthropic.${version}.zip"
echo "${checksum}  $dir/provider.zip" | sha256sum --check
unzip -q -o "$dir/provider.zip" -d "$dir"
