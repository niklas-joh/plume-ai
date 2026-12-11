# WordPress Standards & Architecture

Agents must adhere strictly to the following principles across all development. Follow the decision checklist before implementing Themes or Plugins.

## Architecture Guidelines

### Theme Decision Checklist
- [ ] Is this a block theme (theme.json based)?
- [ ] Does it require Full Site Editing (FSE)?
- [ ] Does it need custom Gutenberg blocks?
- [ ] Is it a child theme of an existing theme?

**If block theme or custom blocks:**
- Use `@wordpress/scripts` for build pipeline.
- Set up package.json with WordPress scripts.
- Use JSX for block development.
- Follow `block.json` registration pattern.

**If classic theme:**
- Rely on PHP template hierarchy.
- Use `functions.php` for customizations.
- Use classic widget areas.

### Plugin Decision Checklist
- [ ] Single file plugin or multi-file structure?
- [ ] Does it need admin settings pages?
- [ ] Does it need custom database tables?
- [ ] Does it add Gutenberg blocks?
- [ ] Does it need REST API endpoints?
- [ ] Does it need cron jobs?

**Structure decision:**
- Simple functionality -> Single file plugin.
- Settings + features -> Multi-file with `/includes/`, `/admin/`, `/public/`.
- Blocks included -> Add `/src/` for JavaScript, `/build/` for compiled assets.

## Block-First Mandate

This project is a **block theme (FSE)**. All agents MUST follow the block-first approach before writing any custom code. See `_shared/block-reference.md` for the full decision tree and core block reference table.

**Before any implementation, verify in order:**
1. Does a core block solve this? (check `block-reference.md`)
2. Can `theme.json` handle the styling?
3. Does a block pattern cover the layout?
4. Only if all above fail → custom code is permitted

## Styling Rules (Block Themes)

**Hierarchy — use lowest level that achieves the goal:**
1. `theme.json` — for design tokens (colors, spacing, typography, per-block styles)
2. `wp_enqueue_block_style()` — per-block CSS files, loaded on-demand only
3. `block.json` `style` property — for custom blocks only
4. `wp_enqueue_style()` — only for truly global styles with no per-block equivalent
5. `add_action('wp_head', ...)` for styles → **NEVER**

**CSS Specificity:** Always wrap selectors in `:root :where()` to match Core block specificity and allow user overrides via the Site Editor.

**Always use theme.json preset variables:**
- Colors: `var(--wp--preset--color--{slug})`
- Spacing: `var(--wp--preset--spacing--{slug})`
- Typography: `var(--wp--preset--font-size--{slug})`
- Never hardcode hex values, `rem`/`px` spacing, or font sizes that exist as presets

## Core Directives
1. **Never** hack core WordPress files.
2. Adhere to **KISS** (Keep It Simple, Stupid) and **YAGNI**. Do not abstract unless required.
3. Validate and sanitize everything (see `security-checklist.md`).
4. Keep `CLAUDE.md` context prioritized.
5. **Block-first**: never create custom code when a core block, block pattern, or `theme.json` setting solves the problem.

## Block Serialization Integrity

Gutenberg stores each block as a pair: a **block comment delimiter** containing the canonical JSON attributes, and the **serialized HTML** between the delimiters. When the editor loads, it re-runs the block's `save()` function against the stored JSON and compares the output to the stored HTML byte-for-byte. Any mismatch is a block validation error.

### Rules Agents Must Follow

1. **The stored HTML must exactly match `save()` output.** Never hand-craft block inner HTML; always derive it from the block's attributes using `parse_blocks()` + `serialize_blocks()` or the Site Editor UI.

2. **Block supports set attributes, not raw HTML.** Features like `position:sticky`, `border`, and `spacing` are block supports. They must be expressed as JSON in the block comment delimiter (`"style":{"position":{"type":"sticky"}}`), not by injecting CSS into the HTML `style` attribute.

3. **Never create invalid HTML nesting.** A `<p>` element cannot contain another block-level element. A `core/paragraph` block's `save()` produces a single `<p>` — its inner content must be inline content only. Any REPLACE() that puts a `<p>` tag inside another `<p>` produces invalid HTML that Gutenberg cannot reconcile.

4. **Prefer `parse_blocks()` / `serialize_blocks()` for programmatic template edits.** This is the only safe PHP-level method to modify block content while guaranteeing the resulting HTML stays in sync with the block attributes.

5. **REPLACE() on block comment JSON is safe; REPLACE() on inner HTML is not.** You may safely swap the JSON object inside `<!-- wp:blockname {...} -->` because that text is plain JSON and Gutenberg re-generates the HTML from it. Swapping inner HTML directly bypasses `save()` and risks corruption.
