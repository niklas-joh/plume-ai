#!/usr/bin/env bash
# One-time setup for the Merge Gate (.github/workflows/merge-gate.yml).
# Run by the repo owner after the gate PR is merged:  bin/setup-merge-gate.sh
# Idempotent: safe to re-run.
set -euo pipefail
REPO="${1:-niklas-joh/plume-ai}"

echo "→ Labels"
label() { gh label create "$1" --color "$2" --description "$3" --repo "$REPO" --force >/dev/null && echo "  ✓ $1"; }
label "risk:t0"         "0e8a16" "T0: docs, tests, lint, deps, no-behaviour refactors. Gate merges automatically"
label "risk:t1"         "fbca04" "T1: fixes and features. Gate merges after review + CI"
label "risk:t2"         "b60205" "T2: the owner decides. Merged by him, or cleared by Claude"
label "claude-cleared"  "0e8a16" "T2 that needs no GitHub approval (autonomy policy, section 3)"
label "needs-owner"     "5319e7" "Held for the owner's decision"
label "agent:blocked"   "d93f0b" "Agent stopped: something outside its reach is missing"
label "agent:queued"    "c5def5" "Queued for an agent"
label "agent:in-progress" "1d76db" "An agent is working on this"

echo "→ Required status check gate/merge on the 'Protect main' ruleset"
id=$(gh api "repos/$REPO/rulesets" --jq '.[] | select(.name=="Protect main") | .id')
if [[ -z "$id" ]]; then echo "  ✗ ruleset 'Protect main' not found"; exit 1; fi
gh api "repos/$REPO/rulesets/$id" > /tmp/ruleset.json
if jq -e '.rules[] | select(.type=="required_status_checks")' /tmp/ruleset.json >/dev/null; then
  echo "  ✓ required_status_checks rule already present (left unchanged)"
else
  jq '{name, target, enforcement, conditions, bypass_actors,
       rules: (.rules + [{type:"required_status_checks",
         parameters:{strict_required_status_checks_policy:false,
                     do_not_enforce_on_create:false,
                     required_status_checks:[{context:"gate/merge"}]}}])}' /tmp/ruleset.json \
    | gh api -X PUT "repos/$REPO/rulesets/$id" --input - >/dev/null
  echo "  ✓ gate/merge is now required on main"
fi
echo "Done. Note: repository admins (you, and agents acting as you) stay exempt"
echo "from the ruleset; the gate's own merge logic is what enforces T0/T1/T2."
