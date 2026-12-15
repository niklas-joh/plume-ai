# Database Access Guide for AI Agents

## Overview
The local development environment provides direct database access for AI agents to read, modify, and analyze WordPress data. This enables complete development workflows including database-dependent features.

## Database Configuration
Read the real values from the repo's own `CLAUDE.md` (and `docker-compose.yml` or `.env`). Never copy a database password into instruction files, plans or PRs. In this guide:
- `<db-container>` is the database container name.
- `<db-user>` and `<db-password>` are the local database login.
- `<db-name>` is the database name.
- `<prefix>` is the table prefix (often `wp_`, but check).

## Access Methods

### 1. Direct SQL Queries
```bash
# Basic database access
docker exec <db-container> mysql -u<db-user> -p<db-password> <db-name>

# Execute specific query
docker exec <db-container> mysql -u<db-user> -p<db-password> <db-name> -e "SELECT * FROM <prefix>posts WHERE post_type='post' LIMIT 5;"
```

### 2. Common WordPress Queries

#### Content Analysis
```sql
-- Get all published posts
SELECT ID, post_title, post_status, post_date
FROM <prefix>posts
WHERE post_type='post' AND post_status='publish'
ORDER BY post_date DESC;

-- Count content by type
SELECT post_type, post_status, COUNT(*) as count
FROM <prefix>posts
GROUP BY post_type, post_status;

-- Get post metadata
SELECT p.post_title, pm.meta_key, pm.meta_value
FROM <prefix>posts p
JOIN <prefix>postmeta pm ON p.ID = pm.post_id
WHERE p.post_type='post' AND pm.meta_key LIKE '_custom_%';
```

#### WordPress Options
```sql
-- View site configuration
SELECT option_name, option_value
FROM <prefix>options
WHERE option_name IN ('siteurl', 'blogname', 'active_plugins', 'template');

-- Search for specific options
SELECT option_name, option_value
FROM <prefix>options
WHERE option_name LIKE '%theme%' OR option_name LIKE '%plugin%';
```

#### User Management
```sql
-- List all users
SELECT ID, user_login, user_email, user_registered
FROM <prefix>users;

-- User capabilities and metadata
SELECT u.user_login, um.meta_key, um.meta_value
FROM <prefix>users u
JOIN <prefix>usermeta um ON u.ID = um.user_id
WHERE um.meta_key IN ('wp_capabilities', 'nickname', 'first_name', 'last_name');
```

## WordPress-Specific Tables

| Table | Purpose | Key Columns |
|-------|---------|-------------|
| <prefix>posts | Posts, pages, custom post types | ID, post_title, post_content, post_type, post_status |
| <prefix>postmeta | Post metadata | post_id, meta_key, meta_value |
| <prefix>options | Site configuration | option_name, option_value |
| <prefix>users | User accounts | ID, user_login, user_email |
| <prefix>usermeta | User metadata | user_id, meta_key, meta_value |
| <prefix>terms | Categories, tags, taxonomies | term_id, name, slug |
| <prefix>term_taxonomy | Taxonomy definitions | term_id, taxonomy, parent |
| <prefix>term_relationships | Post-term associations | object_id, term_taxonomy_id |

## Agent Development Patterns

### 1. Content Creation
```sql
-- Create new post (get next available ID first)
INSERT INTO <prefix>posts (post_title, post_content, post_status, post_type, post_date, post_date_gmt)
VALUES ('New Post Title', '<p>Post content here</p>', 'draft', 'post', NOW(), UTC_TIMESTAMP());

-- Add metadata to new post
INSERT INTO <prefix>postmeta (post_id, meta_key, meta_value)
VALUES (LAST_INSERT_ID(), '_custom_field', 'value');
```

### 2. Configuration Updates
```sql
-- Update WordPress options
UPDATE <prefix>options SET option_value = 'New Site Title' WHERE option_name = 'blogname';

-- Add new option
INSERT INTO <prefix>options (option_name, option_value, autoload)
VALUES ('custom_setting', 'value', 'yes');
```

### 3. Data Analysis
```sql
-- Content statistics for reporting
SELECT
    post_type,
    post_status,
    COUNT(*) as count,
    MAX(post_date) as latest_post
FROM <prefix>posts
GROUP BY post_type, post_status;

-- Plugin usage analysis
SELECT
    SUBSTRING_INDEX(SUBSTRING_INDEX(option_value, '"', 2), '"', -1) as plugin_name
FROM <prefix>options
WHERE option_name = 'active_plugins'
    AND option_value LIKE '%a:%';
```

## Safety Guidelines

### 1. Read-First Approach
- Always SELECT before UPDATE/DELETE
- Use LIMIT clauses when testing queries
- Verify data with multiple queries before modifications

### 2. Backup Considerations
- Local environment is synced from staging via `./bin/db-pull.sh`
- Changes pushed to staging via `./bin/db-push.sh`
- Database changes are **not** automatically backed up (it's a playground)

### 3. WordPress Integrity
- Maintain foreign key relationships (post_id references, user_id references)
- Respect WordPress data formats (serialized arrays in meta_value)
- Use proper date formats (YYYY-MM-DD HH:MM:SS)
- Keep autoload='no' for large option values

## Integration with Multi-Agent System

### Planner Agent
- Query existing content structure for planning
- Analyze current configuration before proposing changes
- Estimate impact of database modifications

### Coder Agent
- Create/modify database content during development
- Test database-dependent features locally
- Implement custom database schemas

### Reviewer Agent
- Validate database changes meet requirements
- Check data integrity and relationships
- Verify performance implications of modifications

## Troubleshooting

### Connection Issues
```bash
# Check container status
docker compose ps

# Restart database container
docker compose restart db

# View database logs
docker logs <db-container>
```

### Data Sync Issues
```bash
# Fresh database sync
./bin/db-pull.sh

# Check database size
docker exec <db-container> mysql -u<db-user> -p<db-password> -e "
SELECT table_schema as 'Database',
       ROUND(SUM(data_length + index_length) / 1024 / 1024, 2) as 'Size (MB)'
FROM information_schema.tables
WHERE table_schema='<db-name>';"
```
---

## FSE Block Template Modifications — CRITICAL RULES

FSE templates are stored as `post_type='wp_template'` records in `<prefix>posts`. Modifying their `post_content` incorrectly **will cause Gutenberg block validation errors** every time the editor opens.

### Why Direct SQL REPLACE() on Block HTML Is Dangerous

Gutenberg stores block content as a two-part structure:

1. **Block comment delimiter** — contains the canonical block attributes as JSON:
   ```
   <!-- wp:group {"style":{"position":{"type":"sticky"}},"layout":{"type":"constrained"}} -->
   ```
2. **Serialized HTML** — the exact HTML that the block's `save()` function would produce for those attributes.

When the editor loads, it re-runs each block's `save()` function against the stored attributes and compares the output byte-for-byte with the stored HTML. If they differ, a **block validation error** is shown and the block is marked invalid.

**REPLACE() operations corrupt content in two known ways:**

**Corruption type 1 — Nested block elements (e.g. `<p>` inside `<p>`):**
A REPLACE() that swaps inner text content but targets a substring that is itself already inside a `<p>` element, and the replacement value contains a new `<p>` tag, produces invalid HTML: `<p>...<p>...</p></p>`. The `save()` function never produces this; validation fails immediately.

**Corruption type 2 — Inline style injection:**
A REPLACE() that appends CSS properties directly to an existing `style="..."` attribute (e.g. adding `position:sticky;top:0` to the HTML) creates a mismatch: the block's `save()` function does not know to produce those extra properties because they are not reflected in the block's JSON attributes. Validation fails.

### The Correct Methods for Modifying FSE Block Template Content

**Method A — parse_blocks / serialize_blocks (preferred for PHP scripts):**
```php
// Read the template record
$template_post = get_post( 46 ); // <prefix>posts ID=46 for front-page template
$blocks = parse_blocks( $template_post->post_content );

// Walk the block tree to find and modify the target block's attrs array.
// Never touch $block['innerHTML'] or $block['innerContent'] directly —
// serialize_block() will regenerate those from attrs.
foreach ( $blocks as &$block ) {
    if ( 'core/group' === $block['blockName'] && isset( $block['attrs']['slug'] ) && 'site-header' === $block['attrs']['slug'] ) {
        // Set position sticky via the block attribute — NOT via innerHTML
        $block['attrs']['style']['position']['type'] = 'sticky';
    }
}
unset( $block );

// Serialize back — this produces comment delimiters + correct HTML
$new_content = serialize_blocks( $blocks );
wp_update_post( [ 'ID' => 46, 'post_content' => $new_content ] );
```

**Method B — Targeted REPLACE() on the block comment delimiter only (safe for attribute-only changes):**
The block comment delimiter is a plain-text JSON blob and is NOT validated byte-for-byte by Gutenberg (only the HTML between delimiters is). A REPLACE() that modifies only the JSON inside `<!-- wp:blockname {...} -->` is safe, provided the new JSON encodes the intended attributes that match what `save()` will produce.

```sql
-- Safe: update only the JSON in the block comment, not the HTML
UPDATE <prefix>posts
SET post_content = REPLACE(
    post_content,
    '<!-- wp:group {"layout":{"type":"constrained"}} -->',
    '<!-- wp:group {"style":{"position":{"type":"sticky"}},"layout":{"type":"constrained"}} -->'
)
WHERE ID = 46;
```

**Method C — Update the theme template file (for structural changes):**
If the DB record was customised, delete the DB record to revert to the theme file, make the change in the theme `.html` file, then re-apply any DB customisations. The DB `wp_template` record always takes precedence over the theme file when it exists.

### What Gutenberg Does With `position:sticky`

`position:sticky` on a `core/group` block is a **block support** (added in WordPress 6.2). The correct serialized representation is:

```html
<!-- wp:group {"style":{"position":{"type":"sticky"}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group is-position-sticky" style="...padding vars...">
    <!-- inner blocks -->
</div>
<!-- /wp:group -->
```

Key points:
- `position:sticky` and `top:0` are **NOT written into the inline `style` attribute** by the `save()` function. Instead, WordPress injects the `is-position-sticky` class and handles the CSS via its block support stylesheet.
- Injecting `position:sticky;top:0` directly into the HTML `style` attribute via REPLACE() creates a style mismatch — `save()` will not produce it, so validation fails.
- The attribute must live in the block comment JSON: `"style":{"position":{"type":"sticky"}}`.

### Pre-modification Checklist for FSE Template DB Changes

Before running any SQL against `<prefix>posts.post_content`:

- [ ] Read the current post_content and identify the exact block comment delimiter of the target block.
- [ ] Confirm whether you are modifying the **block comment JSON** (safe with REPLACE) or the **HTML between delimiters** (prefer parse_blocks/serialize_blocks).
- [ ] If modifying HTML directly: verify the replacement HTML matches exactly what `save()` produces for the target block's attributes.
- [ ] Never insert a block-level element (e.g. `<p>`, `<div>`) as the inner content of another block-level element of the same type.
- [ ] After the SQL update, open the post/template in the local editor at `localhost:8080` and confirm zero block validation errors before committing.
- [ ] Run: `docker exec <db-container> mysql -u<db-user> -p<db-password> <db-name> -e "SELECT post_content FROM <prefix>posts WHERE ID=46\G"` to inspect the updated content.
