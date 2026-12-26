# Coding Conventions and Best Practices

All coders MUST adhere to the following when writing implementations:

## Prefixing
- Use the prefix, namespace and text domain stated in the repo's own `CLAUDE.md`. Different repos use different ones (some use a function prefix, others a PHP namespace), so never assume one from this file. If the repo states none, pick a sensible default, record it under Assumptions in the PR, and label the work `agent:blocked` only if it cannot be resolved.
- All custom functions, global variables, and options must use that prefix (or namespace) to prevent collisions.

## Language and i18n
- Use British English in content.
- All user-facing strings MUST be translatable using standard WP functions (`__()`, `_e()`, `esc_html__()`, etc).
- Use the text domain the repo's `CLAUDE.md` names.

## PHP Standards (Brief)
- Prevent direct file access in plugins:
  ```php
  if ( ! defined( 'ABSPATH' ) ) {
      exit;
  }
  ```
- Use descriptive hook names with prefixes.
- Follow WordPress Coding Standards (run the check command the repo's `CLAUDE.md` gives, as the command differs between repos).

## CSS Standards (Block Theme)

If this repo is a block theme, CSS must follow the block-theme styling hierarchy:

1. `theme.json` first — colors, spacing, typography, per-block styles
2. `wp_enqueue_block_style()` — per-block CSS, loaded on-demand
3. `wp_enqueue_style()` — only for global styles with no per-block equivalent
4. **Never** use `add_action('wp_head', ...)` to output inline styles

**Specificity:** Always wrap selectors in `:root :where()`:
```css
:root :where(.wp-block-cover) { min-height: 400px; }
```

**Preset variables:** Never hardcode values that exist as theme.json presets:
```css
/* Correct */   color: var(--wp--preset--color--primary);
/* Wrong */     color: #06b6d4;
```

**Naming:** Prefix custom classes with the repo's CSS prefix (see its `CLAUDE.md`). Use BEM: `<prefix>-block__element--modifier`.
Use WordPress admin color variables in wp-admin UI.

## JavaScript Standards
- Write modular ES6+ compliant code.
- Prefix globals if necessary.
- Follow Block Editor `@wordpress/blocks` standards for custom Gutenberg blocks.
