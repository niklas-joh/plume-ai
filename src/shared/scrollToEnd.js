/**
 * Scrolls a scroll container to its last line, and only that container.
 *
 * Used instead of `scrollIntoView()` on a sentinel element: that scrolls every
 * scrollable ancestor, `overflow: hidden` wrappers included, and on iOS Safari
 * the offset it leaves in the Chat shell's wrappers cannot be scrolled back,
 * pushing the conversation up and leaving blank space below it.
 *
 * Smooth unless the user prefers reduced motion. Falls back to setting
 * `scrollTop` where `Element.scrollTo` is missing (older browsers, jsdom).
 *
 * @param {HTMLElement|null} el The scroll container.
 * @return {void}
 *
 * @example
 * useEffect( () => scrollToEnd( listRef.current ), [ messages ] );
 */
export default function scrollToEnd( el ) {
	if ( ! el ) {
		return;
	}
	if ( typeof el.scrollTo !== 'function' ) {
		el.scrollTop = el.scrollHeight;
		return;
	}
	const reduceMotion = window.matchMedia?.(
		'(prefers-reduced-motion: reduce)'
	).matches;
	el.scrollTo( {
		top: el.scrollHeight,
		behavior: reduceMotion ? 'auto' : 'smooth',
	} );
}
