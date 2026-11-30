# Images Studio 3a Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Turn the Images screen into layout C (full-width post cards that open their work area underneath) and add a site Look (8 presets plus the theme palette) that the server writes into every image prompt.

**Architecture:** A new `Plume\Modules\Images\ImageLook` class owns the presets, the `plume_image_look` option, palette reading and prompt composition; `ImagesModule::handle_generate()` composes before the provider call and still stores the user's own prompt. On the client, the shared `PostListTable` gains `layout="cards"` (table output untouched), and the Images screen adds `LookStrip`, a reshaped `ImagesWorkArea` and `ImagePreviews`, sharing the current Look through a React context.

**Tech Stack:** PHP 8 (WordPress 6.9+, Brain Monkey + PHPUnit), React via `@wordpress/element`, `@wordpress/api-fetch`, `@wordpress/i18n`, Jest (jsdom), `@wordpress/scripts` 37 build, Playwright for screenshots.

**Spec:** `docs/superpowers/specs/2026-11-29-images-studio-3a-design.md`

---

## Global Constraints

- No prices, costs or credit badges anywhere on the screen, in previews or in results.
- No blog card preview; only the social share card (1.91:1) and theme crops.
- GPL: no third-party style wording (Fooocus, twri or other) is copied; preset text is Plume's own.
- British English in UI copy, comments and preset passages ("colour", "watercolour", "grey").
- New PHP classes, methods and constants carry `@since NEXT_VERSION`; existing `@since` tags stay as they are (add a second `@since NEXT_VERSION` line for changed behaviour).
- No version bumps anywhere (`plume.php`, `readme.txt`, `package.json`); semantic-release owns them.
- SEO screen unchanged: `src/seo/*` and `tests/js/Seo*.test.jsx` are not edited and stay green; the table markup of `PostListTable` is byte-identical (snapshot).
- Reuse `PageHeader`, `Screen`, `Badge` and `src/styles/tokens.css`; no new colours, type sizes or button styles; WordPress `.button` / `.button-primary` only.
- `ImageLook` and both provider `do_generate_image()` methods carry a one-line pointer: `// Style is composed by ImageLook before this call; see #1166 before adding provider-specific style code.`
- Phones (below 783px): tap targets at least `var(--plume-tap-target)` (44px), form fields `var(--plume-touch-font-size)` on `(pointer: coarse)`; `min-width` media queries only.
- Default Look is none: option default `{ preset: '', use_palette: true }`; with no preset the prompt is sent unchanged.
- Namespace `Plume\`, text domain `plume`, escape output and sanitise input, phpcs ruleset `phpcs.xml.dist`.

## Review Focus

1. **Theme palette shapes:** classic theme (no `theme` origin), only a `custom` palette, entries with `var(--x)`, `rgb()`, 4 or 8 digit hex, missing `name`, duplicate hex in different case, more than 5 entries. Test: Task 2.
2. **Non-admin saving a Look:** an `upload_files` user without `manage_options` gets 403 from `/images/look` and sees disabled swatches with the explanation. Tests: Task 3 (REST), Task 6 (UI).
3. **Very long user prompt plus Look:** the prompt arg gains `maxLength` 4000; the composed prompt is the user prompt plus a bounded suffix (palette names capped at 40 characters). Test: Task 4.
4. **Deep link to a post that has an image while Images opens on "No image":** `initialPostId` must still open the post under "All". Tests: Task 5 (PostListTable) and Task 9 (ImagesApp props).
5. **Look save failure and quick successive choices:** a failed save restores the last confirmed Look and shows an error; saves are serialised (one in flight, only the latest pending choice is sent next), so the server ends on the newest choice. Test: Task 6.

(Also covered: sites with no cropped image sizes show no crop section, Task 3 and Task 8.)

---

## File Structure

| Path | Action | Responsibility |
|---|---|---|
| `includes/Modules/Images/ImageLook.php` | Create | Presets in parts, option read/save, palette reading, prompt composition, screen data |
| `includes/Modules/Images/ImagesModule.php` | Modify | `/images/look` route, localised `imageLook` + `imageSizes`, `theme_crop_sizes()`, compose in `handle_generate()`, prompt-writer instruction, prompt `maxLength` |
| `includes/Providers/OpenAIProvider.php`, `includes/Providers/GeminiProvider.php` | Modify | #1166 pointer comment only |
| `uninstall.php` | Modify | Comment naming `plume_image_look` (already removed by the `plume_%` delete) |
| `src/shared/PostListTable.jsx` | Modify | `layout` prop, `PostCard`, shared focus hook, column `slot` |
| `src/shared/PostStatusBadge.jsx` | Modify | Export `statusLabel()` |
| `src/shared/shared.css` | Modify | `.plume-post-cards` / `.plume-post-card*` rules |
| `src/images/lookContext.js` | Create | `ImageLookContext`, `lookLabel()` |
| `src/images/looks/*.svg` + `src/images/looks/index.js` | Create | 8 swatch SVGs and slug → URL map |
| `src/images/LookStrip.jsx` | Create | Site Look card |
| `src/images/ImagePreviews.jsx` | Create | Social card and theme crops |
| `src/images/ImagesWorkArea.jsx` | Modify | Look line, Advanced disclosure, source label, previews, Edit link moves to card |
| `src/images/ImagesBadge.jsx` | Modify | Card thumbnail slot (72 × 44 or dashed "No image") |
| `src/images/ImagesApp.jsx` | Modify | Header copy, LookStrip, context provider, cards, `initialTab="no-image"` |
| `src/images/images.css` | Modify | Strip, swatches, previews, Advanced, thumb; drop the table column width |
| Tests | Create/Modify | `tests/Unit/Modules/Images/ImageLookTest.php`, `ImagesRoutesTest.php`, `ImagesModuleUsageTest.php`, `tests/Unit/Modules/CreditStatusLocalisationTest.php`, `tests/js/PostListTable.test.jsx`, `PostListTableCards.test.jsx`, `PostListTableColumns.test.jsx`, `LookStrip.test.jsx`, `ImagePreviews.test.jsx`, `ImagesWorkArea.test.jsx`, `ImagesApp.test.jsx`, `designParity.test.js` |

## Commands

- PHP unit (one file): `./vendor/bin/phpunit tests/Unit/Modules/Images/ImageLookTest.php`; all: `./vendor/bin/phpunit tests/Unit/ --colors=always`
- JS (one file): `npm run test:unit-js -- tests/js/LookStrip.test.jsx`; all: `npm run test:unit-js`
- `./vendor/bin/phpcs --standard=phpcs.xml.dist --warning-severity=0`, `composer run phpstan`, `npm run lint:js`, `npm run lint:css`, `npm run build`

---

## Task 1: ImageLook presets and composition

**Files:** Create `includes/Modules/Images/ImageLook.php`; Test `tests/Unit/Modules/Images/ImageLookTest.php`.

**Interfaces (Produces):**

```php
namespace Plume\Modules\Images;
final class ImageLook {
	public const OPTION                 = 'plume_image_look';
	public const MAX_PALETTE_COLOURS    = 5;
	public const MAX_COLOUR_NAME_LENGTH = 40;
	public const NO_TEXT                = 'No text, letters, logos or watermarks.';
	/** Untranslated: slug => [ 'medium' => …, 'look' => …, 'avoid' => … ], table order. */
	private const PRESETS = [ /* the table below */ ];
	/** @return array<string, array{label: string, medium: string, look: string, avoid: string}> PRESETS plus translated labels */
	public static function presets(): array;
	/** @return list<string> array_keys( self::PRESETS ); calls no __(), so register_routes() can use it */
	public static function slugs(): array;
	public static function passage( string $slug ): string;                 // '' for unknown or ''
	/** @param array{preset: string, use_palette: bool} $look @param list<array{name: string, hex: string}> $palette */
	public static function compose( string $prompt, array $look, array $palette ): string;
}
```

Pinned rules: slugs and the English parts live only in the untranslated `private const PRESETS`; `slugs()`, `passage()` and `compose()` never call `__()` (`ImagesTierGatingTest` runs `register_routes()` without a `__` stub). Labels are added only in `presets()` (and so `for_screen()`), with one literal call per label, e.g. `__( 'Photo', 'plume' )`, so they stay extractable for translation. `passage()` returns `ucfirst( medium ) . '. ' . look . ' Avoid ' . avoid . '.'`. `compose()` returns `$prompt` unchanged when `preset` is '' or unknown; otherwise `$prompt . "\n\nStyle: " . passage . "\n" . [colours line . "\n"] . NO_TEXT`. Colours line only when `use_palette` and `$palette` is not empty: `Colours: Use a palette led by Navy (#1e3a5f), Sand (#e9dcc3).`; for `photo`: `Colours: Lean the colour grading towards Navy (#1e3a5f), Sand (#e9dcc3).` Class docblock: parts are kept apart so a keyword-style source can reuse them (#1166) plus the pointer comment from Global Constraints.

**First-draft preset wording (Plume's own; owner tests later):**

| Slug | Label | medium | look | avoid |
|---|---|---|---|---|
| `photo` | Photo | documentary-style photograph | Natural light, true-to-life colour and texture, a realistic lens with a shallow depth of field, and a calm, uncluttered composition. | illustration, painted or drawn effects, cartoon features, heavy filters |
| `editorial` | Editorial illustration | editorial illustration | Bold, simplified shapes with confident outlines, a small set of flat and softly textured colours, and one clear idea told through a visual metaphor. | photographic detail, clutter, glossy 3D rendering |
| `flat-vector` | Flat vector | flat vector illustration | Clean geometric shapes, solid fills without gradients, even line weights and plenty of empty space around the subject. | texture, shading, photographic detail, deep perspective |
| `isometric-3d` | Isometric 3D | isometric 3D illustration | A small scene seen from above at a fixed isometric angle, with smooth matte surfaces, soft even studio light and gentle shadows. | vanishing-point perspective, photographic realism, harsh shadows |
| `watercolour` | Watercolour | watercolour illustration | Loose, translucent washes that bleed softly into each other, visible paper grain, light pencil marks and some white paper left showing. | hard digital edges, flat solid fills, photographic detail |
| `risograph` | Risograph | risograph print | Two or three bold ink colours layered with slight misregistration, a coarse grain and halftone texture, and simple shapes on off-white paper. | smooth gradients, photographic detail, glossy finishes |
| `line-art` | Line art | line art drawing | Clean, continuous ink lines of an even weight on a plain light background, with all detail shown through line alone. | shading, colour fills, gradients, texture |
| `duotone` | Duotone | duotone image | A strong photograph or illustration printed in just two colours, one dark and one light, with high contrast and clear shapes. | full colour, more than two tones, soft low-contrast detail |

- [ ] **Step 1: Write the failing tests** (`setUp`: `Monkey\setUp()`, `Functions\when( '__' )->returnArg()`).

```php
public function test_presets_have_eight_slugs_in_order_with_all_parts(): void {
	$this->assertSame( [ 'photo', 'editorial', 'flat-vector', 'isometric-3d', 'watercolour', 'risograph', 'line-art', 'duotone' ], ImageLook::slugs() );
	foreach ( ImageLook::presets() as $preset ) {
		foreach ( [ 'label', 'medium', 'look', 'avoid' ] as $part ) {
			$this->assertNotSame( '', $preset[ $part ] );
		}
	}
	$this->assertSame( 'Editorial illustration', ImageLook::presets()['editorial']['label'] );
}
public function test_slugs_and_passages_need_no_translation_functions(): void {
	// Separate test class or a fresh Monkey setUp without the '__' stub: slugs() and passage() must not call __().
	$this->assertCount( 8, ImageLook::slugs() );
	$this->assertNotSame( '', ImageLook::passage( 'photo' ) );
}
public function test_passage_is_three_plain_sentences(): void {
	$this->assertSame(
		'Watercolour illustration. Loose, translucent washes that bleed softly into each other, visible paper grain, light pencil marks and some white paper left showing. Avoid hard digital edges, flat solid fills, photographic detail.',
		ImageLook::passage( 'watercolour' )
	);
	$this->assertSame( '', ImageLook::passage( 'oil-painting' ) );
}
public function test_no_look_sends_the_prompt_unchanged(): void {
	$this->assertSame( 'a lighthouse at dusk', ImageLook::compose( 'a lighthouse at dusk', [ 'preset' => '', 'use_palette' => true ], self::PALETTE ) );
	$this->assertSame( 'a lighthouse at dusk', ImageLook::compose( 'a lighthouse at dusk', [ 'preset' => 'bogus', 'use_palette' => true ], self::PALETTE ) );
}
public function test_look_without_palette(): void {
	$this->assertSame(
		"a lighthouse at dusk\n\nStyle: " . ImageLook::passage( 'watercolour' ) . "\nNo text, letters, logos or watermarks.",
		ImageLook::compose( 'a lighthouse at dusk', [ 'preset' => 'watercolour', 'use_palette' => false ], self::PALETTE )
	);
}
public function test_look_with_palette_names_the_colours(): void {
	$out = ImageLook::compose( 'x', [ 'preset' => 'flat-vector', 'use_palette' => true ], self::PALETTE );
	$this->assertStringContainsString( "\nColours: Use a palette led by Navy (#1e3a5f), Sand (#e9dcc3).\nNo text", $out );
}
public function test_photo_leans_the_grading_instead(): void {
	$out = ImageLook::compose( 'x', [ 'preset' => 'photo', 'use_palette' => true ], self::PALETTE );
	$this->assertStringContainsString( 'Colours: Lean the colour grading towards Navy (#1e3a5f), Sand (#e9dcc3).', $out );
}
public function test_empty_palette_skips_the_colours_line(): void {
	$this->assertStringNotContainsString( 'Colours:', ImageLook::compose( 'x', [ 'preset' => 'duotone', 'use_palette' => true ], [] ) );
}
// const PALETTE = [ [ 'name' => 'Navy', 'hex' => '#1e3a5f' ], [ 'name' => 'Sand', 'hex' => '#e9dcc3' ] ];
```

- [ ] **Step 2: Run** `./vendor/bin/phpunit tests/Unit/Modules/Images/ImageLookTest.php`. Expected: FAIL (class `ImageLook` not found).
- [ ] **Step 3: Implement** `ImageLook` with the constants, `presets()`, `slugs()` (`array_keys( presets() )`), `passage()`, `compose()` as pinned above. ABSPATH guard, `declare( strict_types=1 )`, PHPDoc with `@since NEXT_VERSION`.
- [ ] **Step 4: Run** the same command. Expected: PASS.
- [ ] **Step 5: Commit** `feat(images): add site Look presets and prompt composition`

## Task 2: Theme palette reading

**Files:** Modify `includes/Modules/Images/ImageLook.php`; Test `tests/Unit/Modules/Images/ImageLookTest.php`.

**Interfaces (Produces):** `/** @return list<array{name: string, hex: string}> */ public static function palette(): array;`
**Consumes:** `wp_get_global_settings( [ 'color', 'palette' ] )` → `array{theme?: list<array{slug?: string, color?: string, name?: string}>, custom?: …, default?: …}`.

Pinned rules: use the `theme` origin if non-empty, else `custom`, else return `[]` (the core `default` origin is never used). Keep only colours matching `/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i`, lowercased. Skip a hex already taken (compared lowercased). Name: `sanitize_text_field( name )`, falling back to `slug`, then to the hex; cut with `mb_substr( …, 0, MAX_COLOUR_NAME_LENGTH )`. Stop at `MAX_PALETTE_COLOURS`.

- [ ] **Step 1: Write the failing tests** (stub `sanitize_text_field` returnArg; `wp_get_global_settings` via `Functions\when()->justReturn()`):

```php
public function test_palette_prefers_the_theme_origin(): void   // theme [Navy #1E3A5F], custom [Red #f00] → [ ['name'=>'Navy','hex'=>'#1e3a5f'] ]
public function test_palette_falls_back_to_custom_then_none(): void // theme [] custom [Red #f00] → Red; then theme [] custom [] default [Black #000] → []
public function test_palette_skips_odd_values_and_fills_missing_names(): void
// input: [{color:'var(--x)',name:'A'},{color:'rgb(0,0,0)',name:'B'},{color:'#abcd',name:'C'},{color:'#ABC',slug:'accent'},{color:'#123456'}]
// expect: [ ['name'=>'accent','hex'=>'#abc'], ['name'=>'#123456','hex'=>'#123456'] ]
public function test_palette_drops_duplicates_and_caps_at_five(): void
// 7 entries including #aabbcc and #AABBCC ⇒ 5 entries, #aabbcc once
public function test_palette_caps_long_names(): void            // name of 60 'a' → mb_strlen === 40
```

- [ ] **Step 2: Run** `./vendor/bin/phpunit tests/Unit/Modules/Images/ImageLookTest.php --filter palette`. Expected: FAIL (method missing).
- [ ] **Step 3: Implement** `palette()` per the pinned rules.
- [ ] **Step 4: Run** again. Expected: PASS.
- [ ] **Step 5: Commit** `feat(images): read up to five theme palette colours for the site Look`

## Task 3: Look option, /images/look route, localised data, crop sizes, uninstall note

**Files:** Modify `ImageLook.php`, `ImagesModule.php`, `uninstall.php`; Test `ImageLookTest.php`, `tests/Unit/Modules/Images/ImagesRoutesTest.php`, `tests/Unit/Modules/CreditStatusLocalisationTest.php`.

**Interfaces (Produces):**

```php
// ImageLook
/** @return array{preset: string, use_palette: bool} */ public static function get(): array;
/** @return array{preset: string, use_palette: bool} */ public static function save( string $preset, bool $use_palette ): array; // update_option( OPTION, $look, false )
public static function compose_for_site( string $prompt ): string; // compose( $prompt, get(), get()['use_palette'] && '' !== preset ? palette() : [] )
/** @return array{look: array{preset: string, use_palette: bool}, presets: list<array{slug: string, label: string}>, palette: list<array{name: string, hex: string}>, canChange: bool} */
public static function for_screen( bool $can_change ): array;
// ImagesModule
public static function check_manage_permission(): bool;                 // current_user_can( 'manage_options' )
public static function handle_look( \WP_REST_Request $request ): \WP_REST_Response; // 200, body = ImageLook::save( (string) preset, (bool) use_palette )
/** @return list<array{name: string, width: int, height: int, position: array{0: string, 1: string}}> */ public static function theme_crop_sizes(): array;
```

REST: `POST /plume/v1/images/look`, args `preset` (`required`, `type: string`, `enum: array_merge( [ '' ], ImageLook::slugs() )`), `use_palette` (`required`, `type: boolean`), permission `check_manage_permission`. `handle_look()` casts `(string)` / `(bool)` before `ImageLook::save()`. Response `{ preset, use_palette }`.
Localised (in `enqueue_assets()`): `plumeData.imageLook = ImageLook::for_screen( current_user_can( 'manage_options' ) )`, `plumeData.imageSizes = ImagesModule::theme_crop_sizes()` (`plumeData.promptMaxLength` follows in Task 4).
`get()` normalisation: non-array option → defaults; unknown preset → ''; `use_palette` → `(bool)`, default true.
`theme_crop_sizes()`: from `wp_get_registered_image_subsizes()`, keep entries with truthy `crop` and width and height > 0; order `post-thumbnail` (if present), `thumbnail` (if present), then the remaining one with the largest `width * height`; at most 3; ints. `position` comes from `crop`: `true` gives `[ 'center', 'center' ]`; an array `[ x, y ]` is passed through, each value limited to `left|center|right` and `top|center|bottom` (anything else becomes `center`).

- [ ] **Step 1: Write the failing tests.**

```php
// ImageLookTest
public function test_get_defaults_to_no_look_with_palette_on(): void // get_option → false ⇒ ['preset'=>'','use_palette'=>true]
public function test_get_drops_an_unknown_preset(): void           // ['preset'=>'oil','use_palette'=>'0'] ⇒ ['preset'=>'','use_palette'=>false]
public function test_save_writes_the_option_without_autoload(): void // expect update_option( 'plume_image_look', ['preset'=>'risograph','use_palette'=>false], false )
public function test_for_screen_lists_presets_palette_and_permission(): void // presets[0] === ['slug'=>'photo','label'=>'Photo']; count 8; canChange false passes through
// ImagesRoutesTest
public function test_look_route_needs_manage_options(): void  // current_user_can: upload_files true, manage_options false ⇒ check_manage_permission() false
public function test_look_route_saves_and_returns_the_look(): void // handle_look( preset 'line-art', use_palette false ) ⇒ 200, data === ['preset'=>'line-art','use_palette'=>false], option stored
public function test_look_route_arg_rejects_unknown_presets(): void // register_rest_route captured: args['preset']['enum'] === array_merge( [''], ImageLook::slugs() ), args['use_palette']['required'] === true, permission_callback === [ImagesModule::class,'check_manage_permission']
public function test_crop_sizes_pick_post_thumbnail_thumbnail_and_largest(): void
// subsizes: thumbnail 150x150 crop true; medium 300x300 crop false; post-thumbnail 1200x675 crop true; card 600x400 crop true; hero 1600x900 crop [ 'center','center' ]; zero 0x200 crop true
// with hero crop [ 'left', 'top' ] ⇒ names [ 'post-thumbnail', 'thumbnail', 'hero' ], sizes 1200x675, 150x150, 1600x900,
// positions [ 'center','center' ], [ 'center','center' ], [ 'left','top' ]
public function test_crop_sizes_are_empty_without_cropped_sizes(): void // only medium/large crop false ⇒ []
// CreditStatusLocalisationTest: add 'wp_get_global_settings' => [] and 'wp_get_registered_image_subsizes' => [] to setUp's Functions\stubs; new
public function test_images_screen_localises_the_look_and_sizes(): void // $_GET['page']='plume-images'; keys imageLook (look/presets/palette/canChange) and imageSizes === []
```

- [ ] **Step 2: Run** `./vendor/bin/phpunit tests/Unit/Modules/Images/ tests/Unit/Modules/CreditStatusLocalisationTest.php`. Expected: FAIL (missing methods, missing keys).
- [ ] **Step 3: Implement** the methods, the route in `register_routes()` (add `@since NEXT_VERSION Adds /images/look.`), the two localised keys (nested arrays so booleans survive `wp_localize_script()`), and in `uninstall.php` extend the comment above the `plume_%` delete: "…also removes plume_image_look (the site Look)". No new uninstall code: the existing `plume_%` LIKE delete already removes the option.
- [ ] **Step 4: Run** the same command. Expected: PASS (existing Images and localisation tests still green).
- [ ] **Step 5: Commit** `feat(images): store the site Look and expose it to the Images screen`

## Task 4: handle_generate composes, stores the user's prompt; prompt writer leaves style out

**Files:** Modify `ImagesModule.php`, `OpenAIProvider.php`, `GeminiProvider.php` (comment only); Test `tests/Unit/Modules/Images/ImagesModuleUsageTest.php`, `ImagesRoutesTest.php`, `ImagesTierGatingTest.php`.

**Interfaces:** Consumes `ImageLook::compose_for_site( string ): string`. Produces `public const PROMPT_MAX_LENGTH = 4000;` on `ImagesModule` and `'maxLength' => self::PROMPT_MAX_LENGTH` on the `prompt` arg of `/images/generate`. `$provider->generate_image( $composed, $options )`; `ImageDrafts::create( …, $user_id, $post_id, $prompt )` keeps the user's prompt.
Prompt writer: only when `'' !== ImageLook::get()['preset']`, add to `$ask` after the scene sentence: `"Describe only what the image shows. Do not name an art style, medium or colour palette: the site's Look adds those.\n"`. With no Look the request stays byte-identical to today. Also localise `'promptMaxLength' => self::PROMPT_MAX_LENGTH` in `enqueue_assets()`.

- [ ] **Step 1: Write the failing tests.**

```php
// ImagesModuleUsageTest (get_option alias also returns ['preset'=>'watercolour','use_palette'=>true] for 'plume_image_look';
// wp_get_global_settings → ['theme'=>[['name'=>'Navy','color'=>'#1e3a5f']]]; sanitize_text_field returnArg; set_transient alias captures values)
public function test_generate_sends_the_composed_prompt_but_stores_the_users_prompt(): void {
	// capture OpenAI body; handle_generate( request(1) )
	$this->assertStringStartsWith( "a lighthouse at dusk\n\nStyle: Watercolour illustration.", $sent['prompt'] );
	$this->assertStringContainsString( 'Colours: Use a palette led by Navy (#1e3a5f).', $sent['prompt'] );
	$this->assertSame( 'a lighthouse at dusk', $stored_draft['prompt'] );
}
public function test_generate_without_a_look_sends_the_prompt_unchanged(): void // option absent ⇒ $sent['prompt'] === 'a lighthouse at dusk'
// ImagesTierGatingTest (route args captured as in test_aspect_ratio_arg…)
public function test_prompt_arg_is_capped_at_4000_characters(): void // args['prompt']['maxLength'] === 4000
// ImagesRoutesTest
public function test_prompt_writer_leaves_style_out_only_with_a_look(): void // stub_claude, get_option 'plume_image_look' ⇒ ['preset'=>'duotone','use_palette'=>true]: json_encode($sent()) contains 'Do not name an art style'; option absent: it does not
// CreditStatusLocalisationTest::test_images_screen_localises_the_look_and_sizes also asserts promptMaxLength === 4000
```

- [ ] **Step 2: Run** `./vendor/bin/phpunit tests/Unit/Modules/Images/`. Expected: FAIL (raw prompt sent; no maxLength; instruction missing).
- [ ] **Step 3: Implement:** compose once before the loop (`$composed = ImageLook::compose_for_site( $prompt );`), pass it to `generate_image()`, leave `ImageDrafts::create()`'s prompt as `$prompt`; add the constant, arg and instruction; add `@since NEXT_VERSION Applies the site Look (ImageLook) to the prompt sent.` to `handle_generate()`; add the #1166 pointer comment above both `do_generate_image()` methods and on `ImageLook`.
- [ ] **Step 4: Run** `./vendor/bin/phpunit tests/Unit/`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(images): apply the site Look to every generated image`

## Task 5: PostListTable layout="cards"

**Files:** Modify `src/shared/PostListTable.jsx`, `src/shared/PostStatusBadge.jsx`, `src/shared/shared.css`; Test `tests/js/PostListTable.test.jsx` (snapshot only), create `tests/js/PostListTableCards.test.jsx`.

**Interfaces (Produces):**
- `PostListTable` new prop `layout = 'table'` (`'table' | 'cards'`); column definitions gain optional `slot: 'thumb' | 'meta'` (default `'meta'`, ignored by the table).
- Cards markup: `<ul class="plume-post-cards">` › `<li class="plume-post-card[ is-open]">` › `.plume-post-card__row` [ `.plume-post-card__thumb-slot` (thumb columns), `.plume-post-card__text` (title link `.plume-post-title-link`; `.plume-post-card__meta`: `sprintf( /* translators: 1: post status, e.g. "Draft". 2: last-updated date. */ __( '%1$s · %2$s', 'plume' ), statusLabel( post.status ), updated )`, then meta columns), open only: `<a class="plume-action-link" href={ buildEditUrl( id ) } target="_blank" rel="noopener noreferrer">` with "Edit post →" and `<span class="screen-reader-text">` "(opens in a new tab)", then `<button class="button" aria-expanded>` with visible "Open" / "Close" and a `screen-reader-text` span `sprintf( /* translators: %s: post title. */ __( 'Open %s', 'plume' ), toPlainText( post.title.rendered ) )` (and `'Close %s'`); `aria-controls="plume-work-{id}"` only while the work area is mounted ], then (open) `<div id="plume-work-{id}" class="plume-work-row__focus plume-post-card__work" role="region" aria-label={ title } tabIndex={-1}>` with `<WorkArea post onClose onUpdate onDone />`, or (done) `.plume-work-row__done` with the done panel. Empty list: `<p class="plume-post-cards__empty">No posts found.</p>`.
- Internal: `function useRowFocus( { focusKind, expanded, done, onFocused } ): { workRef, doneRef }`, used by `PostRow` and `PostCard` (moved logic, same behaviour).
- `PostStatusBadge.jsx`: `export function statusLabel( status: string ): string`.

CSS (mobile first, tokens only): card row flex with `gap: var(--space-3)`, border `1px solid var(--color-border)`, `border-radius: var(--radius)`; thumb 72 × 44; `.is-open` row and its work area use `border-color: var(--wp-admin-theme-color)` and a light tint `background: rgba(var(--wp-admin-theme-color--rgb), 0.04)` (the pattern `src/editor/editor.css` uses); work area joins underneath with no top radius. Title wraps (`min-width: 0`).

- [ ] **Step 1: Pin the table first.** In `PostListTable.test.jsx` add `it( 'keeps the table markup unchanged', … )` with `expect( container.innerHTML ).toMatchSnapshot()` after load, and a second snapshot with the first row expanded. Run `npm run test:unit-js -- tests/js/PostListTable.test.jsx` on the unchanged code (writes `tests/js/__snapshots__/PostListTable.test.jsx.snap`, PASS). Commit `test(shared): snapshot the post list table markup`.
- [ ] **Step 2: Write the failing card tests** in `PostListTableCards.test.jsx` (same apiFetch mock pattern as `PostListTable.test.jsx`):

```js
it( 'renders a list, not a table', … ) // querySelector('table') null; '.plume-post-cards > li' length 2
it( 'names the post in each Open button for screen readers', … ) // title 'Writer&#8217;s guide' ⇒ '.screen-reader-text' 'Open Writer’s guide'; aria-expanded 'false'; no aria-controls while closed
it( 'opens the work area inside the same li and focuses it', … ) // click ⇒ li.is-open contains #plume-work-1 .stub-work-area; button aria-expanded 'true', aria-controls 'plume-work-1'; Edit post link href buildEditUrl(1), rel 'noopener noreferrer', text includes '(opens in a new tab)', only on the open card
it( 'renders thumb columns in the thumb slot and meta columns after status and date', … ) // columns [{label:'T',slot:'thumb',render:()=> <i className="t"/>},{label:'M',render:()=> <b className="m"/>}]; '.plume-post-card__thumb-slot .t'; '.plume-post-card__meta' text starts 'Published · '
it( 'shows the done panel inside the card after an apply', … )
it( 'opens a deep-linked post under the first tab even when initialTab hides it', … ) // tabs All / To do; initialTab 'todo'; initialPostId 2 (todo false) ⇒ active tab 'All', card 2 open
it( 'says No posts found. for an empty view', … )
```

- [ ] **Step 3: Run** `npm run test:unit-js -- tests/js/PostListTableCards.test.jsx`. Expected: FAIL (table rendered).
- [ ] **Step 4: Implement** the prop, `PostCard`, `useRowFocus`, `statusLabel`, CSS. Update the JSDoc (`@param {'table'|'cards'} [props.layout]`, `slot`).
- [ ] **Step 5: Run** `npm run test:unit-js -- tests/js/PostListTable tests/js/Seo` (snapshot unchanged, SEO green). Expected: PASS.
- [ ] **Step 6: Commit** `feat(shared): add a card layout to the post list`

## Task 6: LookStrip and the Look context

**Files:** Create `src/images/lookContext.js`, `src/images/LookStrip.jsx`, `src/images/looks/{photo,editorial,flat-vector,isometric-3d,watercolour,risograph,line-art,duotone}.svg`, `src/images/looks/index.js`; Modify `src/images/images.css`, `tests/js/designParity.test.js`; Test create `tests/js/LookStrip.test.jsx`.

**Interfaces (Produces):**

```js
// lookContext.js
export const ImageLookContext = createContext( { look: { preset: '', use_palette: true }, presets: [] } );
export function lookLabel( look, presets ): string; // preset label (translated by PHP), or '' for no Look
// looks/index.js
export const LOOK_SWATCHES; // { [slug]: string URL } via `import photo from './photo.svg'` etc.
// LookStrip.jsx
export default function LookStrip( { look, presets, palette, canChange, onChange } ); // onChange( { preset, use_palette } )
```

**Consumes:** `POST ${ restUrl }/images/look` with `{ preset, use_palette }` → `{ preset, use_palette }`; `plumeData.imageLook` shape from Task 3.

Behaviour (pinned): `<section class="plume-look-strip">` card; heading text "Site Look"; current name or "Choose a Look for your site's images"; "Used for every post." when a preset is set. `<fieldset>` with `<legend class="screen-reader-text">Site Look</legend>` and 8 native `<input type="radio" name="plume-look">` inside `<label class="plume-look-swatch">` (swatch `<img alt="">` + label text), `disabled={ ! canChange }`; non-admins see `<p id="plume-look-locked">` "Ask an administrator to change the site Look." and each disabled radio has `aria-describedby="plume-look-locked"`. Palette: `<ul aria-label="Theme colours">` of `<li><span class="plume-look-dot" role="img" aria-label={ name } style={ { background: hex } } /></li>` (the role sits on the span, so the list keeps its list items); none: "Your theme has no colour palette". `<details class="plume-look-advanced"><summary>Advanced Look settings</summary>`: checkbox "Use my theme's colours" (shown only when a palette exists) and, when a preset is set, a "Stop using a Look" button (saves `preset: ''`). Saving is serialised: `onChange( next )` at once (optimistic); at most one POST is in flight; a choice made meanwhile replaces any earlier pending choice (refs hold `inFlight`, `pending` and the last confirmed Look) and is sent when the running request finishes. Only the latest request's response updates state: on success `onChange( saved )`, the confirmed Look updates and the always-mounted polite region reads "Saved"; on failure, if a newer choice is pending, skip the rollback and send it; otherwise `onChange( lastConfirmed )` and `<p class="plume-work-error" role="alert">` "Could not save the site Look. Please try again.". Every visible or announced string goes through `__( …, 'plume' )`; the name line is the chosen preset's translated label alone (the heading already says "Site Look"); no translatable text is joined in JSX. Phone: compact row with a "Change" button (`aria-expanded`, toggles `.is-open` on the list); from 783px the button is hidden and the list always shows. Swatch labels: `min-height: var(--plume-tap-target)` top-level, `min-height: auto` from 783px.

Swatch SVGs: 48 × 48 viewBox, abstract and original (e.g. a lens circle for photo, layered blobs for watercolour, offset dots for risograph), under 1 KB each.

- [ ] **Step 1: Write the failing tests** (`LookStrip.test.jsx`, apiFetch mocked, `PRESETS` = the 8 slug/label pairs):

```js
it( 'invites a choice when no Look is set', … ) // text "Choose a Look for your site's images"; 8 radios; none checked
it( 'names the chosen Look', … ) // look.preset 'watercolour' ⇒ 'Watercolour' and 'Used for every post.'; that radio checked
it( 'saves a choice at once and says Saved', … ) // change radio 'risograph' ⇒ onChange called with {preset:'risograph',use_palette:true} then with server body; apiFetch url ends '/images/look'; status region 'Saved'
it( 'restores the previous Look and shows an error when saving fails', … ) // apiFetch rejects ⇒ last onChange arg { preset:'watercolour', use_palette:true }; role=alert text
it( 'sends two quick choices one after the other, newest last', … ) // choose 'photo', then 'duotone' while the first POST is pending ⇒ 1 call so far; resolve it ⇒ 2nd call data.preset 'duotone'; 2 calls in all; last onChange preset 'duotone'
it( 'keeps only the latest of several pending choices', … ) // photo (in flight), duotone, line-art ⇒ calls photo, line-art
it( 'disables the swatches for people who cannot change the Look', … ) // canChange false ⇒ every radio disabled with aria-describedby 'plume-look-locked'; explanation text; no apiFetch
it( 'shows palette dots with names, or says there is no palette', … ) // li span[role="img"][aria-label="Navy"]; palette [] ⇒ 'Your theme has no colour palette'
it( 'shows no prices', … ) // textContent not /[$€£]|\bprice\b|\bcost\b/i
```
`designParity.test.js`: add `[ 'src/images/images.css', '.plume-look-swatch' ]` to the tap-target `it.each`.

- [ ] **Step 2: Run** `npm run test:unit-js -- tests/js/LookStrip.test.jsx tests/js/designParity.test.js`. Expected: FAIL (module missing).
- [ ] **Step 3: Implement** the files above and the CSS.
- [ ] **Step 4: Run** the same command. Expected: PASS. Then `npm run build` and confirm the swatch imports resolve to URL strings in `assets/images/index.js` (wp-scripts' SVG loader); if the loader yields components instead, import with the `?url` suffix or render the default export as a component, and keep the Jest mock (`tests/js/__mocks__/file.js`) consistent.
- [ ] **Step 5: Commit** `feat(images): add the site Look strip`

## Task 7: ImagesWorkArea reshape

**Files:** Modify `src/images/ImagesWorkArea.jsx`, `src/images/images.css`; Test `tests/js/ImagesWorkArea.test.jsx`.

**Interfaces:** Consumes `useContext( ImageLookContext )` and `lookLabel()`; `window.plumeData.imageSizes` and `window.plumeData.promptMaxLength` read inside the component (not at module load); `ImagePreviews` is wired in Task 8. Props unchanged: `{ post, onClose, onUpdate, onDone }`. Textarea gets `maxLength={ promptMaxLength }` (no literal 4000 in JSX; omitted when the key is absent) and a visible label `__( 'What should the image show?', 'plume' )`.

Order: prompt label + textarea, "Write from post", "Use alt text", Look line `sprintf( /* translators: %s: Look name, e.g. "Editorial illustration". */ __( 'Look: %s', 'plume' ), lookLabel( look, presets ) || __( 'None', 'plume' ) )`, Generate; `<details class="plume-images-advanced">` closed, `<summary>Advanced</summary>` holding the existing aspect-ratio select and count pills unchanged; results grid where each tile has `<span class="plume-image-source">{ __( 'Generated', 'plume' ) }</span>`; alt text; actions Discard and Set as featured image plus the note `__( 'Nothing is added to your media library until you choose an image.', 'plume' )`. All new strings, including "Advanced", go through `__( …, 'plume' )`. The "Edit post →" link leaves the work area (now on the card).

- [ ] **Step 1: Write the failing tests** (render inside `<ImageLookContext.Provider value={ { look: { preset: 'editorial', use_palette: true }, presets: PRESETS } }>`):

```js
it( 'names the Look in use', … ) // text 'Look: Editorial illustration'; without provider value preset '' ⇒ 'Look: None'
it( 'keeps Advanced closed by default and still controls count and ratio', … ) // details.plume-images-advanced open === false; click pill '3', select '1:1' ⇒ 3 generate calls with aspect_ratio '1:1'
it( 'labels each result tile as Generated', … ) // after generate, 2 '.plume-image-source' with 'Generated'
it( 'explains that nothing is saved until an image is chosen', … )
it( 'no longer carries the Edit post link', … ) // no 'Edit post' text
it( 'caps the prompt at plumeData.promptMaxLength', … ) // 4000 ⇒ textarea maxLength 4000
it( 'shows no prices', … )
```

- [ ] **Step 2: Run** `npm run test:unit-js -- tests/js/ImagesWorkArea.test.jsx`. Expected: FAIL.
- [ ] **Step 3: Implement** the reshape and CSS (`details` summary at least 44px on phones).
- [ ] **Step 4: Run** the same command. Expected: PASS (existing draft, apply and discard tests unchanged).
- [ ] **Step 5: Commit** `feat(images): reshape the work area with an Advanced section and the Look line`

## Task 8: ImagePreviews

**Files:** Create `src/images/ImagePreviews.jsx`; Modify `ImagesWorkArea.jsx`, `images.css`; Test create `tests/js/ImagePreviews.test.jsx`, extend `ImagesWorkArea.test.jsx`.

**Interfaces (Produces):** `export default function ImagePreviews( { imageUrl, post, sizes } )`: `imageUrl` string, `post` (`link`, `title.rendered`), `sizes` `[{ name, width, height, position: [ x, y ] }]`. Renders nothing when `imageUrl` is empty. Work area renders it below the grid with the selected draft's `url`.

Markup: `<section class="plume-image-previews" aria-label="Previews">`; social card `<figure class="plume-preview-social">` with a box `aspect-ratio: 1.91 / 1` holding `<img alt="" style object-fit cover, centred>`, then the domain (`new URL( post.link ).hostname`, '' if invalid) and the plain-text title (DOMParser, as `toPlainText`); heading "How your theme crops it" and one `<figure class="plume-preview-crop">` per size with `style={ { aspectRatio: `${ width } / ${ height }` } }`, its `<img>` styled `objectPosition: `${ x } ${ y }``, and a `<figcaption>` of `sprintf( /* translators: 1: image size name, e.g. "thumbnail". 2: width in pixels. 3: height in pixels. */ __( '%1$s · %2$d × %3$d', 'plume' ), name, width, height )`; no sizes ⇒ that heading and list are absent. Labels ("Previews", "Social share card", "How your theme crops it") go through `__( …, 'plume' )`.

- [ ] **Step 1: Write the failing tests:**

```js
it( 'renders nothing without a selected image', … )
it( 'shows the social card at 1.91:1 with the domain and title', … ) // post.link 'https://blog.example.org/p/'; title 'Writer&#8217;s guide' ⇒ 'blog.example.org', 'Writer’s guide'; box style aspect-ratio '1.91 / 1'
it( 'shows each registered crop with its name, size and crop position', … ) // sizes [{post-thumbnail,1200,675,['center','center']},{thumbnail,150,150,['left','top']}] ⇒ captions 'post-thumbnail · 1200 × 675', 'thumbnail · 150 × 150'; aspect-ratio '1200 / 675'; second img object-position 'left top'
it( 'skips the crop section when the site has no cropped sizes', … )
it( 'shows no prices', … )
// ImagesWorkArea.test.jsx
it( 'previews the selected draft', … ) // plumeData.imageSizes set; select tile B ⇒ '.plume-image-previews img' src ends 'B.png'
```

- [ ] **Step 2: Run** `npm run test:unit-js -- tests/js/ImagePreviews.test.jsx tests/js/ImagesWorkArea.test.jsx`. Expected: FAIL.
- [ ] **Step 3: Implement** the component, wiring and CSS (crop figures max 160px wide, wrap in a flex row with `gap: var(--space-3)`).
- [ ] **Step 4: Run** the same command. Expected: PASS.
- [ ] **Step 5: Commit** `feat(images): preview the chosen image as a social card and theme crops`

## Task 9: ImagesApp wiring

**Files:** Modify `src/images/ImagesApp.jsx`, `src/images/ImagesBadge.jsx`, `src/images/images.css`; Test `tests/js/ImagesApp.test.jsx`, `tests/js/PostListTableColumns.test.jsx`.

**Interfaces:** Consumes `plumeData.imageLook`, `LookStrip`, `ImageLookContext`, `PostListTable layout="cards"`. `ImagesApp` holds `const [ look, setLook ] = useState( imageLook?.look ?? { preset: '', use_palette: true } )` and wraps `LookStrip` + list in `<ImageLookContext.Provider value={ { look, presets } }>` (context, not a wrapper component, so an open work area is never remounted when the Look changes).

Pinned: header description "Give every post a featured image in your site's own style."; tabs stay `all`, `no-image`, `has-image` in that order; `initialTab="no-image"`; `layout="cards"`; columns `[ { label: __( 'Image', 'plume' ), slot: 'thumb', render: ( post ) => <ImagesBadge post={ post } /> }, { label: __( 'Alt text', 'plume' ), slot: 'meta', render: ( post ) => post.plume_has_alt_brief && ! post.featured_media ? <Badge variant="partial">{ __( 'Alt text ready', 'plume' ) }</Badge> : null } ]` (`PostListTable` calls `col.render( post )`). `ImagesBadge` renders `<img class="plume-post-card__thumb" alt="">` (prefers `sizes.medium`, then `thumbnail`, then `source_url`) or `<span class="plume-post-card__thumb plume-post-card__thumb--empty">No image</span>` (dashed border token colour). Remove `.plume-post-list__col--featured-image`, `.plume-image-badge-cell` and `.plume-list-thumb` from `images.css`, and the two Images rows from `PostListTableColumns.test.jsx` (none is used any more).

- [ ] **Step 1: Write the failing tests** (`ImagesApp.test.jsx`, PostListTable still mocked):

```js
it( 'uses the new header description', … ) // 'Give every post a featured image in your site's own style.'
it( 'lists cards, opening on No image, tabs in order All · No image · Has image', … ) // mockListProps.layout 'cards'; initialTab 'no-image'; tabs ids ['all','no-image','has-image']
it( 'keeps deep links working', … ) // initialPostId from ?post=12 still passed (existing test stays)
it( 'renders the Look strip from plumeData.imageLook', … ) // '.plume-look-strip' present
it( 'marks posts with alt text ready', … ) // mockListProps.columns[1].render({plume_has_alt_brief:true,featured_media:0}) renders 'Alt text ready'
it( 'shows no prices', … )
```

- [ ] **Step 2: Run** `npm run test:unit-js -- tests/js/ImagesApp.test.jsx tests/js/PostListTableColumns.test.jsx`. Expected: FAIL.
- [ ] **Step 3: Implement** as pinned.
- [ ] **Step 4: Run** `npm run test:unit-js`. Expected: PASS (all suites, SEO included).
- [ ] **Step 5: Commit** `feat(images): switch the Images screen to the studio layout`

## Task 10: Final verification

- [ ] `./vendor/bin/phpcs --standard=phpcs.xml.dist --warning-severity=0`: no errors.
- [ ] `composer run phpstan`: no new errors (do not regenerate the baseline).
- [ ] `npm run lint:js && npm run lint:css`: clean.
- [ ] `npm run build`: succeeds; `assets/images/index.js` contains the 8 swatches.
- [ ] `npm run test:unit-js` and `./vendor/bin/phpunit tests/Unit/ --colors=always`: all green; `git diff main -- src/seo tests/js/Seo*` is empty.
- [ ] Screenshots: `npm run env:start`, `npm run test:e2e:screens` (creates the auth state and the 390px phone shot), then with a sample post open and a Look chosen:
  `npx playwright screenshot --load-storage=.artifacts/screenshots/ci/.auth.json --viewport-size=1280,900 --full-page "http://localhost:8888/wp-admin/admin.php?page=plume-images" .artifacts/screenshots/images-3a-1280.png`
  and the same with `--viewport-size=390,844` to `.artifacts/screenshots/images-3a-390.png`. Check: header identical to SEO's, cards stack at 390px with no horizontal scroll, strip collapses to one row.
- [ ] Grep the diff for em or en dashes, `$`/`price`/`cost` in UI strings, `@since` other than `NEXT_VERSION` on new code, and version strings: none.
- [ ] No commit in this task unless a fix was needed (`fix(images): …`).

---

## Self-review

- **Coverage:** 6.1 layout and tabs (Tasks 5, 9); 6.2 work area order, Advanced, source label, previews, actions note (Tasks 7, 8); 6.3 presets in parts, storage, permissions, palette, composition, stored prompt, prompt writer, REST and localised data, strip UI including phone collapse and rollback (Tasks 1 to 4, 6); 6.4 copy (Task 9); 7 files incl. uninstall (Task 3); 8 seam comments (Task 4); 9 tests and checks (all tasks, Task 10); anti-goals: Look changes nothing existing (composition only at generate time), SEO untouched (snapshot, Task 5 Step 5).
- **Types:** Look object is `{ preset, use_palette }` in the option, REST response, `plumeData.imageLook.look`, context and `LookStrip.onChange`; sizes are `{ name, width, height, position }` in PHP and JS; `promptMaxLength` comes from one PHP constant; Look saves are serialised (one in flight, latest pending wins).
- **Deviations to confirm with the owner:** swatch URLs come from the bundle, not `plumeData` (spec 6.3 says presets carry a swatch URL); prompt `maxLength` 4000 is new (spec says a limit exists, the code has none); "Stop using a Look" is added so a site can return to no Look; `Look: None` wording; uninstall needs no code.
