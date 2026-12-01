/**
 * Swatch artwork for the site Look presets, keyed by preset slug.
 *
 * Bundled with the screen rather than sent from PHP, so the slugs here must
 * match ImageLook::slugs(). wp-scripts' SVG loader makes each default import a
 * URL string usable in an `<img src>`.
 */
import photo from './photo.svg';
import editorial from './editorial.svg';
import flatVector from './flat-vector.svg';
import isometric3d from './isometric-3d.svg';
import watercolour from './watercolour.svg';
import risograph from './risograph.svg';
import lineArt from './line-art.svg';
import duotone from './duotone.svg';

export const LOOK_SWATCHES = {
	photo,
	editorial,
	'flat-vector': flatVector,
	'isometric-3d': isometric3d,
	watercolour,
	risograph,
	'line-art': lineArt,
	duotone,
};
