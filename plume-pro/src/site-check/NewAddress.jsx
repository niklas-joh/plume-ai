/* A new address for a dead link: one of the site's own pages, or a pasted one. */

import { useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Spinner, TextControl } from '@wordpress/components';

// Long enough not to ask for every letter.
const WAIT_MS = 250;

// The search route gives titles as HTML; parsing runs nothing.
const plain = ( html ) =>
	new window.DOMParser().parseFromString( html, 'text/html' ).body
		.textContent;

const isAddress = ( value ) => /^(https?:\/\/|\/)/i.test( value );

const pathOf = ( url ) => {
	try {
		return new URL( url ).pathname;
	} catch {
		return url;
	}
};

/**
 * The field that finds a new address.
 *
 * @example
 * <NewAddress title="Our cakes" check={ check } onPick={ pick } />
 *
 * @param {Object}   props
 * @param {string}   props.title  Page the link stands on, to name the field.
 * @param {Function} props.check  From useCheck().
 * @param {Function} props.onPick Called with `{ address, title, works }`.
 * @return {ReactElement} The field and what it found.
 */
export default function NewAddress( { title, check, onPick } ) {
	const [ value, setValue ] = useState( '' );
	const [ found, setFound ] = useState( [] );
	const [ asking, setAsking ] = useState( false );
	const [ error, setError ] = useState( '' );
	const list = useRef( null );
	const typed = value.trim();
	const pasted = isAddress( typed );

	useEffect( () => {
		if ( pasted || typed.length < 2 ) {
			setFound( [] );
			return undefined;
		}
		let live = true;
		const timer = window.setTimeout( async () => {
			try {
				const query = new URLSearchParams( {
					search: typed,
					type: 'post',
					per_page: '5',
				} );
				const posts = await apiFetch( {
					path: `/wp/v2/search?${ query }`,
				} );
				if ( live ) {
					setFound( posts );
				}
			} catch {
				if ( live ) {
					setFound( [] );
				}
			}
		}, WAIT_MS );
		return () => {
			live = false;
			window.clearTimeout( timer );
		};
	}, [ typed, pasted ] );

	// The list opens below the field, so it is brought clear of the bar at the bottom.
	useEffect( () => {
		list.current?.scrollIntoView?.( { block: 'nearest' } );
	}, [ found ] );

	const use = async () => {
		setAsking( true );
		setError( '' );
		const answer = await check( typed );
		setAsking( false );
		if ( answer.error ) {
			setError( answer.error );
			return;
		}
		onPick( {
			address: answer.address,
			title: answer.address,
			works: answer.works,
		} );
	};

	return (
		<div className="plume-check-address">
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				className="plume-words-field"
				label={ sprintf(
					/* translators: %s: page title. */
					__( 'New address for the link on %s', 'plume-pro' ),
					title
				) }
				hideLabelFromVision
				placeholder={ __(
					'Search your pages or paste an address',
					'plume-pro'
				) }
				value={ value }
				onChange={ ( next ) => {
					setValue( next );
					setError( '' );
				} }
				onKeyDown={ ( event ) => {
					if ( 'Enter' === event.key && pasted ) {
						event.preventDefault();
						use();
					}
				} }
				// The field opens because it was asked for.
				autoFocus // eslint-disable-line jsx-a11y/no-autofocus
			/>
			{ !! found.length && (
				<ul className="plume-check-found" ref={ list }>
					{ found.map( ( post ) => (
						<li key={ post.id }>
							<Button
								onClick={ () =>
									onPick( {
										address: post.url,
										title: plain( post.title ),
										works: true,
									} )
								}
							>
								<strong>{ plain( post.title ) }</strong>
								<span>{ pathOf( post.url ) }</span>
							</Button>
						</li>
					) ) }
				</ul>
			) }
			{ pasted && (
				<Button variant="secondary" disabled={ asking } onClick={ use }>
					{ asking ? (
						<Spinner />
					) : (
						__( 'Use this address', 'plume-pro' )
					) }
				</Button>
			) }
			{ error && (
				<p className="plume-check-warning" role="alert">
					{ error }
				</p>
			) }
		</div>
	);
}
