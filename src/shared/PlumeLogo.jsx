import { MONO_PATH } from './plume-logo-paths';
import './page-header.css';

/**
 * The Plume feather mark as an inline SVG.
 *
 * Decorative: it is hidden from assistive technology because the screen name
 * (the page's h1) already names the product area. Its size comes from the
 * `--plume-logo-size` token in CSS, not from a prop, so every screen matches.
 *
 * Both variants are the same flat silhouette. The colour variant is amber; the
 * `mono` variant takes `currentColor`, for black-and-white contexts.
 *
 * @param {Object}  props
 * @param {boolean} [props.mono]      Fill with `currentColor` instead of amber.
 * @param {string}  [props.className] Extra class names for the <svg>.
 * @return {ReactElement} The logo.
 * @example
 * <PlumeLogo />
 * <PlumeLogo mono className="my-icon" />
 */
export default function PlumeLogo( { mono = false, className = '' } ) {
	const classes = [ 'plume-logo', className ].filter( Boolean ).join( ' ' );

	return (
		<svg
			className={ classes }
			viewBox="0 0 866 866"
			fill={ mono ? 'currentColor' : '#E8704A' }
			aria-hidden="true"
			focusable="false"
		>
			<path fillRule="evenodd" d={ MONO_PATH } />
		</svg>
	);
}
