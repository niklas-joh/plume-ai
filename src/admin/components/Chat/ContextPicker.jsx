import { useState, useEffect, useRef } from '@wordpress/element';
import { Search } from 'lucide-react';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

/**
 * Debounced search popover for attaching a post as chat context.
 *
 * Queries /plume/v1/search-posts after 300 ms of inactivity.
 * Closes on Escape and hands focus back to whatever opened it. Minimum 2
 * characters before a search is triggered.
 *
 * @param {Object}   props
 * @param {Function} props.onSelect Called with the selected post object when a result is clicked.
 * @param {Function} props.onClose  Called when the picker should be dismissed without a selection.
 * @param {boolean}  [props.hasNoPosts] The site has no posts yet.
 * @param {Object}   [props.returnFocusRef] Focused on Escape when the opener never had focus.
 * @return {ReactElement}
 */
export default function ContextPicker( {
	onSelect,
	onClose,
	hasNoPosts = false,
	returnFocusRef,
} ) {
	const [ query, setQuery ] = useState( '' );
	const [ results, setResults ] = useState( [] );
	const [ loading, setLoading ] = useState( false );
	const inputRef = useRef( null );
	const timerRef = useRef( null );
	const rootRef = useRef( null );
	const openerRef = useRef( null );

	useEffect( () => {
		openerRef.current = inputRef.current?.ownerDocument.activeElement;
		inputRef.current?.focus();
		return () => clearTimeout( timerRef.current );
	}, [] );

	useEffect( () => {
		clearTimeout( timerRef.current );
		if ( query.length < 2 ) {
			setResults( [] );
			return;
		}
		timerRef.current = setTimeout( async () => {
			setLoading( true );
			try {
				const data = await apiFetch( {
					path: `/plume/v1/search-posts?q=${ encodeURIComponent(
						query
					) }`,
				} );
				setResults( data );
			} catch {
				setResults( [] );
			} finally {
				setLoading( false );
			}
		}, 300 );
	}, [ query ] );

	// On the whole picker, so Escape also closes it from a result.
	useEffect( () => {
		const root = rootRef.current;
		function handleKeyDown( e ) {
			if ( e.key !== 'Escape' ) {
				return;
			}
			const opener = openerRef.current;
			// Safari does not focus a clicked button, which leaves the body.
			const target =
				opener?.isConnected && opener !== root.ownerDocument.body
					? opener
					: returnFocusRef?.current;
			onClose();
			target?.focus();
		}
		root.addEventListener( 'keydown', handleKeyDown );
		return () => root.removeEventListener( 'keydown', handleKeyDown );
	}, [ onClose, returnFocusRef ] );

	return (
		<div
			ref={ rootRef }
			className="plume-context-picker"
			role="search"
			aria-label={ __( 'Search post context', 'plume' ) }
		>
			<div className="plume-context-picker__search">
				<Search
					size={ 12 }
					strokeWidth={ 1.5 }
					className="plume-context-picker__icon"
				/>
				<input
					ref={ inputRef }
					className="plume-context-picker__input"
					placeholder={ __(
						'Search posts, pages, products…',
						'plume'
					) }
					value={ query }
					onChange={ ( e ) => setQuery( e.target.value ) }
				/>
			</div>
			{ hasNoPosts && query.length < 2 && (
				<div className="plume-context-picker__status">
					{ __( 'There are no posts yet.', 'plume' ) }
				</div>
			) }
			{ loading && (
				<div
					className="plume-context-picker__status"
					aria-live="polite"
				>
					{ __( 'Searching…', 'plume' ) }
				</div>
			) }
			{ ! loading && results.length === 0 && query.length >= 2 && (
				<div
					className="plume-context-picker__status"
					aria-live="polite"
				>
					{ __( 'No results', 'plume' ) }
				</div>
			) }
			{ results.length > 0 && (
				<ul className="plume-context-picker__list" aria-live="polite">
					{ results.map( ( post ) => (
						<li key={ post.id }>
							<button
								className="plume-context-picker__item"
								type="button"
								onClick={ () => onSelect( post ) }
							>
								<span className="plume-context-picker__title">
									{ post.title }
								</span>
								<span className="plume-context-picker__badge">
									{ post.type_label }
								</span>
							</button>
						</li>
					) ) }
				</ul>
			) }
		</div>
	);
}
