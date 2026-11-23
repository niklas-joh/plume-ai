/**
 * Plugin screens an AI request can report, as fixed labels.
 *
 * The single JS source for the `surface` value sent with each AI request, so a
 * rename is one edit rather than seven call sites. Mirrors the PHP allow-list
 * (`Surface::VALUES` in includes/Telemetry/Surface.php) and the Worker's
 * `SURFACES` (plume-proxy/src/metrics.ts); keep all three in step. A value is a
 * fixed screen name, never personal data.
 */

/** Admin chat screen. */
export const SURFACE_ADMIN_CHAT = 'admin_chat';

/** Admin content generator wizard. */
export const SURFACE_ADMIN_GENERATOR = 'admin_generator';

/** Admin SEO work area. */
export const SURFACE_ADMIN_SEO = 'admin_seo';

/** Admin images work area. */
export const SURFACE_ADMIN_IMAGES = 'admin_images';

/** Block editor mini chat. */
export const SURFACE_EDITOR_CHAT = 'editor_chat';

/** Block editor block actions. */
export const SURFACE_EDITOR_BLOCK = 'editor_block';
