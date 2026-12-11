- `task-orchestrator.md`
- `wordpress-coder.md`
- `wordpress-planner.md`
- `wordpress-reviewer.md`
- `wordpress-standards-validator.md`

## Rule for every agent file

No agent file may grant `merge_pull_request` (for example `mcp__github__merge_pull_request`). Merging belongs to the repo's merge gate or to the owner, as set out in the autonomy policy.

- A file that lists `tools:` must not include it.
- A file that inherits tools (no `tools:` line) must carry `disallowedTools: mcp__github__merge_pull_request`, so the inherited set cannot include it.
- The standards validator checks plans only, so its `tools:` list is read-only: no create, push, update, review or merge tools.
