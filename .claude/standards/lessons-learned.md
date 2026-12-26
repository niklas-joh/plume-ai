# Lessons Learned

> Names starting `nj-` in the examples below come from the blog repo, where these lessons were learned. Use your own repo's names and paths.

Lessons are referenced by ID in code comments and agent rules. Format: `L-YYYY-MM-DD-NNN`.

---

## L-2026-03-13-001: FSE block template DB edits must preserve the save() contract

**Date:** 2026-03-13
**Applies to:** coder, planner, wordpress-standards-validator
**Technologies:** Gutenberg, FSE, MySQL, core/group, core/paragraph

### What Happened

Direct SQL REPLACE() operations on FSE template `post_content` produced two categories of Gutenberg block validation errors:

1. **Nested `<p>` tags** — A REPLACE() that targeted a substring inside an existing `<p>` element and substituted a value containing a new `<p>` tag created `<p><p>...</p></p>`, which is invalid HTML. Gutenberg's `save()` function for `core/paragraph` never produces nested block-level elements, so validation failed on every editor load.

2. **Inline style mismatch** — A REPLACE() that appended `position:sticky;top:0` directly to an HTML `style` attribute on a `core/group` block. The `save()` function does not write these properties into the inline style; it relies on the `is-position-sticky` class injected via the position block support. The stored HTML therefore no longer matched `save()` output, causing validation failure.

### Root Cause

Gutenberg validates each block by re-running its `save()` function against the JSON attributes stored in the block comment delimiter and comparing the output byte-for-byte to the HTML stored between the delimiters. Any manual manipulation of the inner HTML that does not match `save()` output triggers a validation error. SQL REPLACE() on inner HTML bypasses this contract.

### Correct Approach

**For inner HTML changes:** Use `parse_blocks()` to parse the content into a block tree, modify only the `attrs` array of the target block, then call `serialize_blocks()` to regenerate the correct HTML from the attributes.

**For attribute-only changes (no inner HTML modification needed):** A targeted REPLACE() on the block comment JSON (the `<!-- wp:blockname {...} -->` delimiter) is safe because Gutenberg reads the JSON directly from the delimiter, not from the HTML.

**For `position:sticky` specifically:** Set `"position":{"type":"sticky"}` at the **root level** of the block comment JSON — NOT inside the `"style"` object (that is the Style API, a separate mechanism). WordPress's PHP rendering (`WP_Block::render()`) injects the `is-position-sticky` class and adds `position:sticky;top:0` to the output at runtime. The JavaScript `save()` function produces neither the class nor the inline style. Do not copy browser DevTools / server-rendered HTML into template `.html` files — it includes server-side additions that `save()` does not produce.

### Verification Step

The save() contract applies to ALL block HTML — whether stored in the database (`wp_posts`/`wp_template`) or in theme `.html` template/part files. After **any** FSE template modification (DB or file), open the Site Editor (`/wp-admin/site-editor.php`), navigate to the modified template, open the browser console, and confirm zero "Block validation failed" messages before committing or deploying.

**Important:** Because template parts (e.g. header) are embedded in every template, a single validation error in a part will surface on every template in the editor — it can look like "all blocks are broken" when only one file has the bug.

### References

- `parse_blocks()`: https://developer.wordpress.org/reference/functions/parse_blocks/
- `serialize_block()`: https://developer.wordpress.org/reference/functions/serialize_block/
- Position block support (WP 6.2+): https://make.wordpress.org/core/2023/03/07/sticky-position-block-support/
- Block Edit and Save: https://developer.wordpress.org/block-editor/reference-guides/block-api/block-edit-save/
- `.claude/standards/database-access.md` — "FSE Block Template Modifications" section

---

## L-2026-03-14-001: Block support classes and version-drifted HTML in .html template files

**Date:** 2026-03-14
**Applies to:** coder, planner, wordpress-standards-validator, wordpress-reviewer
**Technologies:** Gutenberg, FSE, core/group, core/heading, core/paragraph, core/button, core/columns, core/image

### What Happened

The `front-page.html` template accumulated seven distinct categories of block validation errors over multiple editing sessions. All had the same root cause: the HTML between block delimiters was hand-authored by AI without running `serialize_blocks()`, so it did not match what the current Gutenberg `save()` functions produce.

### The Save() / Block Support Split (the fundamental rule)

Gutenberg has two separate rendering paths:

1. **`save()` (JavaScript, client-side)** — serialises the block to HTML for storage. This is what Gutenberg validates against. It ONLY outputs what is explicitly in the React component's `save` function.
2. **Block supports (PHP, server-side)** — `WP_Block::render()` and the Layout block support add extra classes and styles at page-render time. These additions are NEVER in `save()` output and must NEVER appear in stored HTML.

**Any property controlled by a block support must live as a JSON attribute in the block comment delimiter, not in the HTML between delimiters.**

### Block Support Properties — Never Put These in Stored HTML

| Block support | JSON attribute (correct) | HTML that save() does NOT produce |
|---|---|---|
| Sticky position | `"position":{"type":"sticky"}` at root | `position:sticky;top:0` in style; `is-position-sticky` class |
| Column gap (blockGap) | `"style":{"spacing":{"blockGap":"var:preset|spacing|N"}}` | `gap:...` in style attribute |
| Layout gap | handled by Layout block support | `--wp--style--block-gap` inline |

### Block Support Classes — save() DOES Produce These

The following classes ARE produced by `save()` and MUST appear in stored HTML:

| Condition in JSON | Required class on HTML element |
|---|---|
| `"textColor":"..."` set | `has-{slug}-color` AND `has-text-color` |
| `"backgroundColor":"..."` set | `has-{slug}-background-color` AND `has-background` |
| `"style":{"border":{"color":"..."}}` set | `has-border-color` |
| `core/image` has any border set | `has-custom-border` on `<figure>`, `has-border-color` on `<img>` |

### core/image Border Structure (current save() output)

When `style.border` is set on `core/image`, the current save() puts ALL border AND dimension styles on `<img>`, and adds classes to both elements:

```html
<!-- CORRECT (current save() output) -->
<figure class="wp-block-image size-thumbnail is-resized has-custom-border nj-hero-image">
    <img class="has-border-color" style="border-color:...;border-style:...;border-width:...;border-radius:...;object-fit:cover;width:...;height:..."/>
</figure>

<!-- WRONG (older structure — border on figure, not img) -->
<figure class="wp-block-image size-thumbnail is-resized nj-hero-image" style="border-radius:...;border-color:...">
    <img style="border-radius:...;object-fit:cover;..."/>
</figure>
```

### core/columns blockGap

`blockGap` is a block support property. The current `save()` for `core/columns` does NOT output `gap` as an inline style. Remove any `gap:...` from columns HTML style attributes:

```html
<!-- CORRECT -->
<div class="wp-block-columns is-not-stacked-on-mobile">
<div class="wp-block-columns is-not-stacked-on-mobile" style="margin-bottom:var(--wp--preset--spacing--30)">

<!-- WRONG (gap is block-support-rendered, not save()) -->
<div class="wp-block-columns is-not-stacked-on-mobile" style="gap:var(--wp--preset--spacing--50)">
<div class="wp-block-columns is-not-stacked-on-mobile" style="gap:...;margin-bottom:...">
```

### Root Cause of Recurrence

AI agents hand-author `.html` template files using knowledge of block structure that may be stale or incomplete. The `wordpress-standards-validator` cannot execute JavaScript `save()` functions. The only way to guarantee contract compliance is to:

1. Always verify in the Site Editor (zero console errors) after any `.html` template change — this is a hard gate.
2. Use context7 + WebSearch to check current `save()` behaviour for any blocks being authored, before writing HTML.
3. Prefer `serialize_blocks()` over hand-authoring HTML wherever possible.

### Pre-commit Audit for Template Files

Before committing any `.html` template/part file, grep for known block-support HTML that must never appear in stored HTML:

```bash
# None of these should appear in HTML (between delimiters), only in block comment JSON
grep -rn "position:sticky" wp-content/themes/nj-theme/parts/ wp-content/themes/nj-theme/templates/
grep -rn "is-position-sticky" wp-content/themes/nj-theme/parts/ wp-content/themes/nj-theme/templates/
grep -rn 'style="gap:' wp-content/themes/nj-theme/parts/ wp-content/themes/nj-theme/templates/
grep -rn '"gap:' wp-content/themes/nj-theme/parts/ wp-content/themes/nj-theme/templates/
```

### References

- Block supports overview: https://developer.wordpress.org/block-editor/reference-guides/block-api/block-supports/
- Layout block support: https://developer.wordpress.org/block-editor/reference-guides/block-api/block-supports/#layout
- core/image block source (save function): https://github.com/WordPress/gutenberg/blob/trunk/packages/block-library/src/image/save.js
