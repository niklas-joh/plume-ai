# File Hygiene — Agent Artifacts

## Rule: All agent-generated files go in `.artifacts/`

Agents MUST save all transient files to `.artifacts/` in the repository root.
This directory is gitignored. Nothing in it is ever committed.

### Sub-directories

| Sub-directory | Use |
|---|---|
| `.artifacts/screenshots/` | Playwright screenshots, MCP browser captures, visual comparisons |
| `.artifacts/reports/` | File-based review reports, HTML diffs, JSON exports |

### Naming convention for screenshots

```
{timestamp}-{context}-{breakpoint}.{ext}
```

- `timestamp`: `date +%Y%m%d-%H%M%S` — always first, enables chronological sorting and bulk deletion
- `context`: what is being reviewed (e.g. `review-homepage`, `verify-blog-grid`, `coder-site-editor`)
- `breakpoint`: viewport width in px (e.g. `1280`, `900`, `375`) or `full`
- `ext`: `jpeg` for screenshots, `png` for diagrams/overlays

Example: `.artifacts/screenshots/20260323-143022-review-homepage-1280.jpeg`

### Create the directories if missing

Paths are relative to the repository root, so this works on any machine, in cloud sessions and in CI:

```bash
ROOT="$(git rev-parse --show-toplevel)"
mkdir -p "$ROOT/.artifacts/screenshots" "$ROOT/.artifacts/reports"
```

### Cleanup policy

Each agent deletes **only the specific files it created**, never a wholesale directory wipe.
This is safe for parallel agents. At task completion, delete only files you saved:

```bash
# List the exact files you created and delete only those
rm -f .artifacts/screenshots/20260323-143022-review-homepage-1280.jpeg
rm -f .artifacts/screenshots/20260323-143055-verify-blog-grid-375.jpeg
```

**Never** run `rm -f .artifacts/screenshots/*` — other agents may be running concurrently.

Some repos have `bin/clean-artifacts.sh` to wipe everything. It is for people only, never for agents.

### What is NOT a transient artifact

- Agent role files (`.claude/agents/`) are version controlled
- Shared standards (`.claude/standards/`) — version controlled
- State files (`/state/current-task.yml`) — gitignored, dedicated path
- Plans (`plans/`) — gitignored, dedicated path
- Production code, which belongs in the repo's own source folders

### Enforcement

Some repos enforce this with a `PreToolUse` hook (`.claude/hooks/enforce-artifact-path.sh`) on Write
tool calls. Where it is installed, if a `.png`, `.jpeg`, `.jpg`, `.gif`, `.webp`, `.html`, or `.htm` file is written to the
repository root, the hook blocks the call and prints the correct target path.

MCP browser tools (Playwright, Claude Preview, etc.) bypass the Write hook — for those,
the agent instructions above are the enforcement mechanism.
