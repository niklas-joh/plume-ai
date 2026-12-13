#!/usr/bin/env bash
# Prints the tag of the newest GitHub release, drafts included, or "none" when there is no release.
#
# Used twice by release.yml, before and after semantic-release runs, to see whether it made a new
# release. releases/latest cannot be used: semantic-release creates the release as a draft (see
# .releaserc.json) and publish-release publishes it later, and /latest never lists drafts.
#
# Needs GH_TOKEN and GITHUB_REPOSITORY in the environment. Any API error fails the script, so a
# hiccup is never mistaken for "no release".
set -euo pipefail

if ! out=$(gh api "repos/${GITHUB_REPOSITORY}/releases?per_page=1" --jq '.[0].tag_name // "none"' 2>&1); then
    echo "::error::Could not read the releases: ${out}" >&2
    exit 1
fi
echo "$out"
