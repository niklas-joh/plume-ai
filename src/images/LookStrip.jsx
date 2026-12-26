import { useEffect, useRef, useState } from '@wordpress/element';
import {
	Button,
	CheckboxControl,
	Notice,
	RadioControl,
} from '@wordpress/components';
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
 * without `manage_options` see the choices disabled, with the reason.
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
		try {
			const result = await apiFetch( {
				path: '/plume/v1/images/look',
				method: 'POST',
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
	// "No Look" comes first, with an empty square so the names line up.
	const options = [
		{
			value: '',
			label: (
				<>
					<span
						className="plume-look-swatch__image"
						aria-hidden="true"
					/>
					{ __( 'No Look', 'plume' ) }
				</>
			),
		},
		...presets.map( ( preset ) => ( {
			value: preset.slug,
			label: (
				<>
					<img
						src={ LOOK_SWATCHES[ preset.slug ] }
						alt=""
						className="plume-look-swatch__image"
					/>
					{ preset.label }
				</>
			),
		} ) ),
	];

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
				<Button
					variant="secondary"
					size="compact"
					className="plume-look-strip__toggle"
					aria-expanded={ open }
					aria-controls="plume-look-options"
					onClick={ () => setOpen( ( value ) => ! value ) }
				>
					{ __( 'Change', 'plume' ) }
				</Button>
			</div>

			<div
				id="plume-look-options"
				className={ `plume-look-strip__options${ open ? ' is-open' : '' }` }
			>
				<RadioControl
					label={ __( 'Site Look', 'plume' ) }
					hideLabelFromVision
					selected={ look.preset }
					options={ options }
					disabled={ ! canChange }
					aria-describedby={ lockedId }
					onChange={ ( preset ) => choose( { preset } ) }
				/>
			</div>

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

			{ /* Theme colours only reach a picture through a Look. */ }
			{ palette.length > 0 && look.preset && (
				<CheckboxControl
					__nextHasNoMarginBottom
					className="plume-look-use-palette"
					label={ __( "Use my theme's colours", 'plume' ) }
					checked={ look.use_palette }
					disabled={ ! canChange }
					aria-describedby={ lockedId }
					onChange={ ( checked ) =>
						choose( { use_palette: checked } )
					}
				/>
			) }

			{ /* Always mounted and empty at first: a live region inserted together with its text is often not announced. */ }
			<p className="screen-reader-text" role="status" aria-live="polite">
				{ saved ? __( 'Saved', 'plume' ) : '' }
			</p>
			{ failed && (
				<Notice status="error" isDismissible={ false }>
					{ __(
						'Could not save the site Look. Please try again.',
						'plume'
					) }
				</Notice>
			) }
		</section>
	);
}
