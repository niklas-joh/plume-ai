# Block-First Reference Guide

This project uses a **block theme (FSE)**. Before writing any custom code, agents MUST exhaust core WordPress blocks, theme.json, and block patterns. Custom code is a last resort.

---

## Block-First Decision Tree

When implementing any UI requirement, work through this in order:

1. **Does a core block solve this?** → Use it (see reference table below)
2. **Does a block variation or block style solve this?** → Register via `register_block_style()`
3. **Can theme.json handle the styling?** → Add to `theme.json`
4. **Does a block pattern cover the layout?** → Register via `register_block_pattern()`
5. **Only if all above fail** → Consider a custom block

---

## Core Block Reference

| UI Need | Use This | NOT This |
|---------|----------|----------|
| Multi-column layout | `core/columns` + `core/column` | Custom flex div |
| Hero / banner | `core/cover` | Custom HTML `<section>` |
| CTA button(s) | `core/buttons` + `core/button` | Custom HTML anchor |
| Post grid / loop | `core/query` + `core/post-template` | Custom PHP `WP_Query` loop |
| Single image | `core/image` | `<img>` tag |
| Image gallery | `core/gallery` | Custom grid |
| Generic container | `core/group` (layout: constrained / flex) | Custom `<div>` |
| Text content | `core/paragraph`, `core/heading` | Custom HTML |
| Divider | `core/separator` | `<hr>` + custom CSS |
| Navigation menu | `core/navigation` | Custom PHP nav walker |
| Site logo | `core/site-logo` | Hardcoded `<img>` |
| Site title | `core/site-title` | Hardcoded `<h1>` |
| Post title | `core/post-title` | Custom PHP title output |
| Featured image | `core/post-featured-image` | Custom PHP thumbnail |
| Post excerpt | `core/post-excerpt` | Custom PHP excerpt |
| Post date | `core/post-date` | Custom PHP date |
| Sidebar | `core/template-part` (part: sidebar) | Custom PHP sidebar |
| Social links | `core/social-links` + `core/social-link` | Custom icon links |
| Spacer | `core/spacer` | `margin`/`padding` hacks |
| List | `core/list` + `core/list-item` | Custom `<ul>` |
| Quote | `core/quote` or `core/pullquote` | Custom blockquote CSS |
| Table | `core/table` | Custom HTML table |
| Video | `core/video` or `core/embed` | Custom `<video>` |
| Search form | `core/search` | Custom PHP search form |
| Tag/category cloud | `core/tag-cloud` | Custom PHP taxonomy loop |
| Comments | `core/comments` | Custom PHP comment template |

---

## Styling Hierarchy

Apply styles in this order — use the lowest level that achieves the goal:

```
1. theme.json  (design tokens, global settings, per-block styles)
        ↓
2. wp_enqueue_block_style()  (per-block CSS file, loaded on-demand only)
        ↓
3. block.json `style` property  (for custom blocks only)
        ↓
4. wp_enqueue_style()  (only for global styles with no per-block equivalent)
        ↓
5. add_action('wp_head', ...)  ← NEVER use for styles
```

### `wp_enqueue_block_style()` pattern (preferred for per-block overrides)

```php
add_action( 'init', function() {
    wp_enqueue_block_style( 'core/cover', [
        'handle' => '<prefix>-block-cover',
        'src'    => get_theme_file_uri( 'assets/css/blocks/core-cover.css' ),
        'path'   => get_theme_file_path( 'assets/css/blocks/core-cover.css' ), // required
        'ver'    => wp_get_theme()->get( 'Version' ),
    ] );
} );
```

Block stylesheets live at `assets/css/blocks/{block-name}.css`.

---

## CSS Specificity Rule

Wrap selectors in `:root :where()` to match Core block specificity, allowing users to override via the Site Editor Styles panel:

```css
/* Correct — matches Core specificity, overrideable by users */
:root :where(.wp-block-cover) {
    min-height: 400px;
}

/* Wrong — too specific, overrides user customisations */
.wp-block-cover {
    min-height: 400px;
}
```

---

## theme.json Tokens — Always Use Presets

Never hardcode values that exist as theme.json presets:

```css
/* Correct */
color: var(--wp--preset--color--primary);
padding: var(--wp--preset--spacing--md);
font-size: var(--wp--preset--font-size--large);

/* Wrong */
color: #06b6d4;
padding: 1.5rem;
font-size: 1.25rem;
```

---

## Block Patterns vs Custom Blocks

Use **block patterns** for reusable layouts (hero sections, card grids, CTAs). Only create a custom block when:
- The UI requires interactive JavaScript behaviour that no core block provides
- The block must expose unique settings in the editor sidebar
- A block pattern cannot represent the content model

Register patterns in `patterns/` directory (auto-loaded in WordPress 6.0+):

```php
// patterns/hero-section.php
<?php
/**
 * Title: Hero Section
 * Slug: <theme>/hero-section
 * Categories: featured
 */
?>
<!-- wp:cover {"minHeight":500} -->
...
<!-- /wp:cover -->
```
