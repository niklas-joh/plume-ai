# Spec: Images studio, part 3a (layout and site Look)

Status: draft for the owner's review. Docs only. Written against `main` @ c046f9b (after #1152).

Mockups: the "Plume Images Studio" design canvas, https://claude.ai/artifact/StYFsPBcb67952UXNRtfqN, direction C (artboards "C · Full-width list, opens below" for desktop and "C · Phone"), chosen by the owner on 2026-11-29. The canvas is private to the owner; section 6 describes everything the build needs from it.

## 1. Intent

The Images screen should feel like a small studio, not a spreadsheet, while still looking like every other Plume screen. A site owner should get on-brand featured images without writing style prompts: they pick a Look once, and every post's image comes out in that style and in the theme's colours. The everyday flow stays as short as today: open a post, write or fetch a prompt, generate, choose, set.

PR 3 is split into three parts. This spec covers **3a** only:

- **3a: studio layout and site Look** (this spec).
- **3b: Find and Reuse.** Openverse search with an AI-written and editable query, every licence shown with licence filters the user can change, attribution written to the attachment, media library search by alt text and caption, D's mosaic for results.
- **3c: Pro.** Low-quality drafts with a "Finalise" step, custom Looks, per-post Look overrides, the layer controls (Subject, Setting, Lighting, Mood, Camera), the style reference image, "Create from this photo" (only for licences that allow changes), and batch: tick posts, then "Create images for selected". The owner still has to decide whether free gets low or medium quality; ask before planning 3c.

## 2. Goals, non-goals, anti-goals

**Goals (3a)**

1. Replace the Images table with direction C: a full-width list of post cards; opening a post shows its work area directly below its card, also full width. It works at phone width (one page, no second screen).
2. A site Look strip at the top: 8 style presets as swatches, the theme's palette shown as colour dots, and the current choice named in words.
3. Every generation uses the site Look: tested preset wording plus the theme palette, composed on the server.
4. The work area shows a social share card and how the theme crops the image, using the chosen draft.
5. Count and aspect ratio move into a collapsed "Advanced" section. The default flow shows: prompt, "Write from post", "Use alt text", Generate, results, previews, alt text, Discard, Set as featured image.

**Non-goals (3a)**

- Openverse, media library search, the results source tabs, licence filters (3b).
- Any Pro feature: quality tiers, Finalise, custom or per-post Looks, layers, style reference, batch and the tick boxes (3c).
- WordPress AI client support (another session; see section 8 for the seam).
- SEO alt text from the image itself (#1155, another session).
- Prices or cost badges anywhere (owner: "Don't include the price in the preview, nor in the final result").
- A blog card mock-up (owner: the theme's own card layout cannot be shown reliably).

**Anti-goals (a failure even if it works)**

- The page stops feeling like Plume: a different header, new colours, new type, or a new button style.
- The default flow gains steps or decisions compared with today.
- Choosing a Look changes or regenerates images that posts already have.
- The SEO screen, which shares the post list, changes in any way.

## 3. Constraints

- Images only through the site's own OpenAI or Gemini key (as today). No new paid third-party services.
- Block-first mandate, WordPress PHP coding standards, `Plume\` namespace, text domain `plume`, British English, `@since NEXT_VERSION`, no version bumps.
- Reuse `PageHeader`, `Screen` and `tokens.css`; follow the shared header exactly (owner: "keep the same heading look and feel as the other Plume pages").
- Plume is GPL-2.0-or-later. Fooocus's style templates are GPL-3.0, and the licence of the twri set it draws on could not be confirmed, so **no third-party style wording is copied**. Presets are written for Plume, following the same pattern (a fixed style description wrapped around the user's prompt).
- Research findings that shape the wording: both providers do best with plain sentences in the order scene, subject, details, constraints, and with the style named explicitly ("watercolour illustration") rather than keyword lists (OpenAI image prompting guide; Google's Nano Banana prompting guide).

## 4. Approaches considered (owner picked 1)

1. **Card layout in the shared `PostListTable` (chosen).** Add a `layout` prop (`'table'` default, `'cards'`). Cards reuse the list's loading, tabs, search, pagination, "open below the row" and the after-apply "next post" panel. SEO stays on the table. Trade-off: it touches a file SEO depends on, so SEO's tests must stay green and the table output must not change.
2. CSS-only restyle of the table on the Images screen. Smallest, but a table makes the phone layout and later tick boxes awkward, and assistive technology still announces a table.
3. A separate Images-only list. Total freedom, but it duplicates the fetch, search and next-post logic, which then drift apart.

Screen layout options shown to the owner: A (queue left, stage right), B (filmstrip), C (full-width list, opens below), D (compact list, Openverse mosaic first). C was chosen, borrowing D's mosaic, Openverse search and photo edits for 3b and 3c.

## 5. Decisions made with the owner

- Style wording is Plume's own (no third-party text, no licence change); presets are stored in parts so other kinds of model can use them later.
- The owner tests the preset wording later on the companion blog; 3a ships first-draft wording.
- Image generation moves towards the WordPress AI Client in a separate piece of work (#1166).

- Layout C. Phone: the same page; the open post's work area sits under its card.
- No prices. No blog card preview; social share card plus theme crops instead.
- Batch is "tick posts, then create for selected", not one button for every post (3c).
- WordPress AI: prepare a seam, do not build.
- 3b: show all licences, with filters the user can edit. The Openverse query is AI-written from the post and always editable or typeable.
- Order: 3a, then 3b, then 3c.

## 6. Design

### 6.1 Screen structure

```
PageHeader (unchanged component): Plume / Images / "Give every post a featured image in your site's own style."
LookStrip (card)
PostListTable layout="cards"
  filter tabs (No image · Has image · All) + search
  PostCard (thumb or "No image", title, status and date, "Alt text ready" badge, Open/Close)
    └ ImagesWorkArea (when open), full width under the card
```

- `PostListTable` with `layout="cards"` renders a list (`<ul>`/`<li>`), not a table. Each card is a row with the post thumbnail (or a dashed "No image" box), the title, status and date, the column renderers passed in (`ImagesBadge` becomes the thumbnail slot), and an Open/Close button with `aria-expanded`. The open card's work area follows it inside the same `<li>`; focus moves to it as today.
- Card layout, left to right (as in mockup C): thumbnail (72 × 44, or a dashed "No image" box); a text block with the title on the first line and "status · date" plus any badges on the second; then, on the open card only, "Edit post →"; then the Open/Close button at the far end. The open card has the admin-blue border and a light blue background, and its work area joins it underneath with the same border.
- The "Alt text ready" badge means `plume_has_alt_brief` is true: SEO wrote alt text for a post that has no image yet (the same flag that shows "Use alt text").
- Tabs stay in the order "All · No image · Has image", and Images opens on "No image" through the existing `initialTab` prop, so posts without an image come first. "All" stays first because `PostListTable`'s deep links (`initialPostId`) look in the first tab, and other screens link to Images for posts that may already have an image.
- Phone (below 783px): cards stack; tap targets are at least 44px; form fields use `--plume-touch-font-size`.

### 6.2 Work area (ImagesWorkArea, reshaped)

Top to bottom, matching mockup C:

1. Prompt textarea with "What should the image show?", "Write from post", "Use alt text" (as today), a line naming the Look in use ("Look: Editorial illustration"), and Generate.
2. "Advanced" disclosure (closed by default): count (1 to 3, default 2) and aspect ratio (default 16:9). The current pills and select move here unchanged.
3. Results grid: drafts as today (parallel requests, pending tiles, selection). Each tile carries a "Generated" source label, so 3b can add "Openverse" and "Your library" tiles to the same grid. No source tabs yet.
4. Previews of the selected draft:
   - Social share card at 1.91:1: the image cropped to the centre, the site's domain and the post title.
   - "How your theme crops it": the image at up to three registered image sizes with `crop = true`, e.g. `post-thumbnail` if the theme registers it, `thumbnail`, and the largest other cropped size, each labelled with its name and pixel size. Sizes come from `wp_get_registered_image_subsizes()` and are passed to the screen in `plumeData`. Crops are CSS (`object-fit: cover`, centred), as WordPress crops to the centre by default.
5. Alt text field (as today).
6. Actions: Discard, Set as featured image (as today), with "Nothing is added to your media library until you choose an image."

### 6.3 Site Look

**Presets.** Eight presets, each a stable slug, a translated label, a swatch (a small static SVG in `src/images/looks/`, bundled; no generated images), and one English style passage:

| Slug | Label |
|---|---|
| `photo` | Photo |
| `editorial` | Editorial illustration |
| `flat-vector` | Flat vector |
| `isometric-3d` | Isometric 3D |
| `watercolour` | Watercolour |
| `risograph` | Risograph |
| `line-art` | Line art |
| `duotone` | Duotone |

Each preset is stored in parts, not as one fixed sentence: `medium` (the style named explicitly, e.g. "watercolour illustration"), `look` (how light, texture, line and detail should look) and `avoid` (what that style must not do, e.g. photo: no illustrated look; line art: no shading). `ImageLook` writes the parts out as 2 or 3 plain sentences for OpenAI and Gemini. Keeping the parts separate means a later image source that prefers keywords and a separate "avoid" list (open models such as SDXL or FLUX, through the WordPress AI Client) can reuse the presets without rewriting them (#1166). The wording is written for Plume, using open-source style lists only as inspiration, never copied. It is English because the image models follow English best, whatever the site's language. 3a ships first-draft wording; the owner tests it later on the companion blog, and a follow-up PR changes only the wording (section 9).

**Storage.** One site option, `plume_image_look`: `{ preset: string|'' , use_palette: bool }`. The default is `preset: ''` (no Look), so existing sites keep today's output until someone picks a Look. The strip then reads "Choose a Look for your site's images". `use_palette` defaults to true. *(Builder's call recorded below: no-Look default.)*

**Who can change it.** Anyone who can use Images (`upload_files`) sees the strip and gets the Look. Changing it needs `manage_options`; others see the swatches disabled with "Ask an administrator to change the site Look."

**Theme palette.** Read on the server with `wp_get_global_settings( [ 'color', 'palette' ] )`, taking the `theme` origin, falling back to `custom`, then none. Use up to 5 colours, skipping exact duplicates. The strip shows them as dots with their names as accessible labels. When there is no palette (classic themes), the strip says "Your theme has no colour palette" and composition skips the palette sentence. In the strip's "Advanced Look settings", a single checkbox: "Use my theme's colours" (`use_palette`).

**Prompt composition.** A new `Plume\Modules\Images\ImageLook` class composes the final prompt on the server, in `handle_generate()`, before the provider call:

```
<user prompt>

Style: <preset passage>
Colours: Use a palette led by <name> (#hex), <name> (#hex) … .   (only when use_palette and a palette exists; for `photo`: "Lean the colour grading towards …")
No text, letters, logos or watermarks.
```

- With no Look set, the prompt is sent as today, plus nothing.
- The draft's stored prompt (and so the attachment description) stays the user's own prompt, not the composed one.
- "Write from post" keeps asking for a scene only; its instructions say not to mention style, so the Look is not doubled.
- The composed prompt never exceeds the providers' limits: the user prompt is already limited by the REST arg; preset passages are short and fixed.

**REST.**

- The current Look, presets (slug, label, swatch URL), palette and whether the user can change it are passed in `plumeData.imageLook`, so the screen needs no extra request.
- `POST /plume/v1/images/look` with `{ preset, use_palette }`: `manage_options`, `preset` validated against the preset slugs plus `''`, returns the saved Look.

**Strip UI.** A card under the header: "Site Look" label, the chosen preset's name, "Used for every post.", the 8 swatches as a radio group (keyboard: arrow keys move, as a native radio group does), the palette dots, and "Advanced Look settings" (the colours checkbox only in 3a). Choosing a swatch saves at once, with a short "Saved" message in a polite live region; a failure restores the previous choice and shows an error notice. On a phone the strip collapses to one row (swatch, name, "Change"), which opens the swatch list in place.

### 6.4 Copy

The header description becomes "Give every post a featured image in your site's own style." All new strings are translatable, in British English, and avoid jargon ("Look", "style", "colours").

## 7. Files expected to change

- `src/shared/PostListTable.jsx` (+ CSS): `layout` prop, card rendering. Table output unchanged.
- `src/images/ImagesApp.jsx`, `ImagesWorkArea.jsx`, `ImagesBadge.jsx`, `images.css`; new `LookStrip.jsx`, `ImagePreviews.jsx`.
- `includes/Modules/Images/ImagesModule.php`: localised `imageLook` and image sizes, `/images/look` route, composition call in `handle_generate()`, prompt-writer instruction.
- New `includes/Modules/Images/ImageLook.php` (presets, option, palette, composition) and swatch SVGs under `src/images/looks/`, imported by the bundle (the build cleans `assets/`, so static files cannot live there).
- `uninstall.php`: delete `plume_image_look`.
- Tests: `tests/Unit/Modules/Images/ImageLookTest.php`, `ImagesRoutesTest.php` additions, `tests/js/PostListTable*.test.jsx`, `ImagesWorkArea.test.jsx`, new `LookStrip.test.jsx`, `ImagePreviews.test.jsx`. SEO tests unchanged and green.

## 8. Seam for WordPress AI (prepare, do not build)

Look composition lives in `ImageLook`, outside the provider classes, and runs before `generate_image()`. Any future image source (the WordPress AI client, or another provider) receives the finished prompt and gets the Look without changes. No hook or setting is added for it in 3a; the other session decides its own integration point. The direction is recorded in #1166: generate through the WordPress AI Client where it is available, keep Plume's own OpenAI and Gemini code as the fallback. `ImageLook` and the provider image methods carry a short comment pointing to #1166, so nobody adds provider-specific style code in the meantime.

## 9. Testing

- **PHP (TDD):** preset list and validation; option defaults; palette reading (theme, custom, none, duplicates, more than 5); composition with and without a Look, with and without a palette, `photo` wording; `/images/look` permissions (`manage_options`), validation and saving; `handle_generate()` sends the composed prompt but stores the user's prompt on the draft; localised data; uninstall cleanup.
- **JS (TDD):** `PostListTable` cards render a list with `aria-expanded` buttons and the work area under the open card; table layout snapshot unchanged; `LookStrip` selection saves, rolls back on failure, disabled for non-admins; "Advanced" closed by default and still controls count and ratio; previews show the selected draft at the registered sizes; no prices anywhere.
- **Preset wording (manual, owner, after merge):** the owner generates images per preset and provider for sample posts on the companion blog, at their own pace and on their own key. Wording changes go in a small follow-up PR. 3a does not wait for this test. The build only checks that each preset composes to the expected text.
- **Checks:** phpcs, phpstan, lint-js, build, Jest, PHPUnit; Playwright screenshots at 1280px and 390px for the reviewer.

## 10. Builder's calls (marked for the owner to check)

- No Look by default (keeps existing output); the strip invites a choice.
- Changing the site Look needs `manage_options`.
- Preset passages are English only.
- Palette: up to 5 theme colours; photo uses them only as a colour-grading lean.
- Theme crops: up to 3 cropped registered sizes, centre crop.
- Look choices save immediately, without a Save button.

## 11. Left to the builder

First-draft preset wording, swatch artwork, component splits inside `src/images/`, and CSS details within the existing tokens.
