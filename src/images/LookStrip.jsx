import { useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { lookLabel } from './lookContext';
import { LOOK_SWATCHES } from './looks';

/**
 * The site Look card: pick one house style for every generated image.
 *
 * Choosing saves at once (optimistic). Saves are serialised: one request is in
 * flight at a time and only the newest choice made meanwhile is sent next, so
 * the server always ends on the last choice. A failed save puts back the last
 * Look the server confirmed, unless a newer choice is already waiting. People
 * without `manage_options` see the swatches disabled, with the reason.
 *
 * @param {Object}   props
 * @param {Object}   props.look      The site Look: `{ preset, use_palette }`.
 * @param {Array}    props.presets   Presets: `[ { slug, label } ]`.
 * @param {Array}    props.palette   Theme colours: `[ { name, hex } ]`.
 * @param {boolean}  props.canChange Whether the current user may change the Look.
 * @param {Function} props.onChange  Called with `{ preset, use_palette }` for the optimistic choice, then with the saved Look (or the restored one).
 * @return {ReactElement}
 *
 * @example
 * <LookStrip look={ look } presets={ presets } palette={ palette } canChange onChange={ setLook } />
 */
export default function LookStrip( {
	look,
	presets,
	palette,
	canChange,
	onChange,
} ) {
	const [ open, setOpen ] = useState( false );
	const [ saved, setSaved ] = useState( false );
	const [ failed, setFailed ] = useState( false );

	// Save bookkeeping lives in refs: the request loop must see the latest values
	// without waiting for a render.
	const latest = useRef( look );
	const confirmed = useRef( look );
	const pending = useRef( null );
	const inFlight = useRef( false );
	const mounted = useRef( true );

	useEffect( () => {
		latest.current = look;
		// Props change only after a save or a restore, both already reflected in `latest`.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ look.preset, look.use_palette ] );

	useEffect( () => {
		mounted.current = true;
		return () => {
			mounted.current = false;
		};
	}, [] );

	const send = async () => {
		const next = pending.current;
		pending.current = null;
		inFlight.current = true;
		const { nonce, restUrl } = window.plumeData ?? {};
		try {
			const result = await apiFetch( {
				url: `${ restUrl }/images/look`,
				method: 'POST',
				headers: { 'X-WP-Nonce': nonce },
				data: next,
			} );
			confirmed.current = result;
			// A newer choice waiting means this response is already out of date.
			if ( ! pending.current && mounted.current ) {
				latest.current = result;
				onChange( result );
				setSaved( true );
			}
		} catch {
			if ( ! pending.current && mounted.current ) {
				latest.current = confirmed.current;
				onChange( confirmed.current );
				setFailed( true );
			}
		}
		inFlight.current = false;
		if ( pending.current ) {
			send();
		}
	};

	const choose = ( changes ) => {
		const next = { ...latest.current, ...changes };
		latest.current = next;
		pending.current = next;
		setSaved( false );
		setFailed( false );
		onChange( next );
		if ( ! inFlight.current ) {
			send();
		}
	};

	const name = lookLabel( look, presets );
	const lockedId = canChange ? undefined : 'plume-look-locked';

	return (
		<section
			className="plume-look-strip"
			aria-labelledby="plume-look-strip-title"
		>
			<div className="plume-look-strip__head">
				<div className="plume-look-strip__summary">
					<h2
						id="plume-look-strip-title"
						className="plume-look-strip__title"
					>
						{ __( 'Site Look', 'plume' ) }
					</h2>
					<p className="plume-look-strip__current">
						{ name ||
							__(
								"Choose a Look for your site's images",
								'plume'
							) }
					</p>
					{ name && (
						<p className="plume-look-strip__note">
							{ __( 'Used for every post.', 'plume' ) }
						</p>
					) }
				</div>
				<button
					type="button"
					className="button plume-look-strip__toggle"
					aria-expanded={ open }
					aria-controls="plume-look-options"
					onClick={ () => setOpen( ( value ) => ! value ) }
				>
					{ __( 'Change', 'plume' ) }
				</button>
			</div>

			<fieldset
				id="plume-look-options"
				className={ `plume-look-strip__options${
					open ? ' is-open' : ''
				}` }
			>
				<legend className="screen-reader-text">
					{ __( 'Site Look', 'plume' ) }
				</legend>
				{ presets.map( ( preset ) => (
					<label
						key={ preset.slug }
						htmlFor={ `plume-look-${ preset.slug }` }
						className="plume-look-swatch"
					>
						<input
							id={ `plume-look-${ preset.slug }` }
							type="radio"
							name="plume-look"
							value={ preset.slug }
							checked={ look.preset === preset.slug }
							disabled={ ! canChange }
							aria-describedby={ lockedId }
							onChange={ () => choose( { preset: preset.slug } ) }
						/>
						<img
							src={ LOOK_SWATCHES[ preset.slug ] }
							alt=""
							className="plume-look-swatch__image"
						/>
						<span className="plume-look-swatch__label">
							{ preset.label }
						</span>
					</label>
				) ) }
			</fieldset>

			{ ! canChange && (
				<p id="plume-look-locked" className="plume-look-strip__note">
					{ __(
						'Ask an administrator to change the site Look.',
						'plume'
					) }
				</p>
			) }

			{ palette.length > 0 ? (
				<ul
					className="plume-look-palette"
					aria-label={ __( 'Theme colours', 'plume' ) }
				>
					{ palette.map( ( colour ) => (
						<li key={ colour.hex }>
							<span
								className="plume-look-dot"
								role="img"
								aria-label={ colour.name }
								style={ { background: colour.hex } }
							/>
						</li>
					) ) }
				</ul>
			) : (
				<p className="plume-look-strip__note">
					{ __( 'Your theme has no colour palette', 'plume' ) }
				</p>
			) }

			<details className="plume-look-advanced">
				<summary>{ __( 'Advanced Look settings', 'plume' ) }</summary>
				{ palette.length > 0 && (
					<label
						htmlFor="plume-look-use-palette"
						className="plume-look-advanced__option"
					>
						<input
							id="plume-look-use-palette"
							type="checkbox"
							checked={ look.use_palette }
							disabled={ ! canChange }
							aria-describedby={ lockedId }
							onChange={ ( e ) =>
								choose( { use_palette: e.target.checked } )
							}
						/>
						{ __( "Use my theme's colours", 'plume' ) }
					</label>
				) }
				{ look.preset && (
					<button
						type="button"
						className="button"
						disabled={ ! canChange }
						aria-describedby={ lockedId }
						onClick={ () => choose( { preset: '' } ) }
					>
						{ __( 'Stop using a Look', 'plume' ) }
					</button>
				) }
			</details>

			{ /* Always mounted and empty at first: a live region inserted together with its text is often not announced. */ }
			<p className="screen-reader-text" role="status" aria-live="polite">
				{ saved ? __( 'Saved', 'plume' ) : '' }
			</p>
			{ failed && (
				<p className="plume-work-error" role="alert">
					{ __(
						'Could not save the site Look. Please try again.',
						'plume'
					) }
				</p>
			) }
		</section>
	);
}
