/**
 * Plugin screens an AI request or a next-step click can report, as fixed labels.
 *
 * The single JS source for the `surface` value sent with each AI request, so a
 * rename is one edit rather than seven call sites. Mirrors the PHP allow-list
 * (`Surface::VALUES` in includes/Telemetry/Surface.php) and the Worker's
 * `SURFACES` (plume-proxy/src/metrics.ts); keep all three in step. A value is a
 * fixed screen name, never personal data.
 *
 * The click-only block at the end extends the list for the `next_step_click`
 * event only (`EventSchema::SPEC['next_step_click']['surface']` and
 * plume-proxy/src/event-schema.json).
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

// Click-only surfaces (next_step_click), never sent with an AI request.

/** Plume dashboard, including onboarding and the content summary. */
export const SURFACE_ADMIN_DASHBOARD = 'admin_dashboard';

/** WordPress command palette (Plume commands). */
export const SURFACE_COMMAND_PALETTE = 'command_palette';
