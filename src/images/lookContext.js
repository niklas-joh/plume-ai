import { createContext } from '@wordpress/element';

/**
 * The site Look as the Images screen currently holds it.
 *
 * Shared through context so an open work area can name the Look in use without
 * being remounted (and losing its drafts) when the Look changes.
 *
 * `look` is `{ preset, use_palette }`; `presets` is `[ { slug, label } ]`.
 */
export const ImageLookContext = createContext( {
	look: { preset: '', use_palette: true },
	presets: [],
} );

/**
 * Display name of the Look in use.
 *
 * Pure helper — not a React hook; callers need no hook rules and can call it freely.
 *
 * @param {Object} look    The site Look: `{ preset, use_palette }`.
 * @param {Array}  presets Presets: `[ { slug, label } ]`, labels translated by PHP.
 * @return {string} The preset's label, or '' when no Look is set.
 */
export function lookLabel( look, presets ) {
	return presets.find( ( p ) => p.slug === look?.preset )?.label ?? '';
}
