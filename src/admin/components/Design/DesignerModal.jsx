import {
	useCallback,
	useEffect,
	useId,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, CheckboxControl, Modal, Spinner } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { Shuffle, Sparkles } from 'lucide-react';
import { getErrorMessage } from '../../../shared/errors';
import { PHONE_LAYOUT_QUERY, useMediaQuery } from '../../utils/useMediaQuery';
import { freeName, sameSettings, sampleUrl, settingsOf } from './designs';
import AdjustPanel from './AdjustPanel';
import FeelList from './FeelList';
import SampleFrame, { SampleThumbnail } from './SampleFrame';
import './designer.css';

const PATH = '/plume/v1/design-choice';
const SAVED_PATH = '/plume/v1/page-designs';
// The page's own design, made by the AI, and the style that leaves it the choice.
const OWN = 'ai';
const SURPRISE = 'surprise';
// The look that keeps the theme's own style.
const THEME = 'theme';
// Wide enough for the designs, the preview and the adjustments side by side.
const WIDE_QUERY = '(min-width: 1080px)';

/**
 * One design in the list: its picture and its name.
 *
 * @param {Object}   props
 * @param {Object}   props.design   The design from the server.
 * @param {string}   props.group    Name shared by the list's radios.
 * @param {boolean}  props.selected Whether it is the one picked.
 * @param {?string}  props.url      Address of its sample, where there is one.
 * @param {Function} props.onPick   Called with its ID.
 * @param {Function} props.onFail   Called with its ID when its sample cannot be shown.
 * @return {ReactElement}
 */
function DesignItem( { design, group, selected, url, onPick, onFail } ) {
	return (
		// The radio is the control; this only widens its target.
		// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-static-element-interactions
		<div
			className={ `plume-designer__item${ url ? '' : ' is-plain' }${
				selected ? ' is-selected' : ''
			}` }
			onClick={ () => onPick( design.id ) }
		>
			{ url && (
				<SampleThumbnail
					key={ url }
					look={ design.id }
					url={ url }
					onFail={ onFail }
				/>
			) }
			<label
				htmlFor={ group + design.id }
				className="plume-designer__name"
			>
				<input
					id={ group + design.id }
					type="radio"
					name={ group }
					value={ design.id }
					checked={ selected }
					onChange={ () => onPick( design.id ) }
				/>
				<span>{ design.name }</span>
			</label>
		</div>
	);
}

/**
 * Where a design is chosen and adjusted for the pages Plume makes: the site's
 * own designs and Plume's, each by name and picture, and a large preview of the
 * one picked. Which design is used is kept only when the main button is
 * pressed. No AI is called.
 *
 * Given a `page`, it changes the design of that page instead, and leaves the
 * person's own design for new pages as it was.
 *
 * @example
 * <DesignerModal onUsed={ remember } onClose={ close } />
 *
 * @param {Object}   props
 * @param {string}   [props.selected]     Design picked on opening; the person's own when not given.
 * @param {string}   [props.pageId]       Kept page the designer was opened from.
 * @param {boolean}  [props.changesDraft] Whether choosing redraws a saved draft.
 * @param {Object}   [props.previews]     Sample address by look, in place of the server's.
 * @param {Object}   [props.page]         The open page: `apply( designId )` puts it into a design.
 * @param {Object}   [props.ownDesign]    `{ name }` of the design the AI has made for this card's page.
 * @param {Object}   [props.designForMe]  `{ uses_credits, examples, feels, fonts, header, suggested }` when the AI can be asked to design the page.
 * @param {?ReactElement} [props.ownPreview] The page in that design, where the card shows it.
 * @param {Function} [props.onDesign]     Called with the style, `{ colours, fonts, header }`, what stays as the theme has it, and the look.
 * @param {Function} [props.onUsed]       Called once kept with the design and `{ name, swatch }`.
 * @param {Function} [props.onChanged]    Called the same way after the site's designs change, with the person's own design.
 * @param {Function} props.onClose        Called when the dialog is closed.
 * @return {ReactElement}
 */
export default function DesignerModal( {
	selected: initial,
	pageId,
	changesDraft = false,
	previews: givenPreviews,
	page,
	ownDesign,
	designForMe,
	ownPreview,
	onDesign,
	onUsed,
	onChanged = () => {},
	onClose,
} ) {
	const isPhone = useMediaQuery( PHONE_LAYOUT_QUERY );
	const isWide = useMediaQuery( WIDE_QUERY );
	const group = useId();
	const [ choice, setChoice ] = useState( null );
	const [ selected, setSelected ] = useState( initial );
	const [ loadError, setLoadError ] = useState( '' );
	const [ saveError, setSaveError ] = useState( '' );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ saved, setSaved ] = useState( '' );
	// Adjustments not yet saved and names as typed, each by design.
	const [ drafts, setDrafts ] = useState( {} );
	const [ names, setNames ] = useState( {} );
	// Where there is no room for the adjustments beside the designs, they take
	// the designs' place.
	const [ isAdjusting, setIsAdjusting ] = useState( false );
	// The person's own ticks of what the AI leaves as the theme has it; what is
	// not ticked or unticked by hand follows the look.
	const [ ticks, setTicks ] = useState( {} );
	const [ isCustomising, setIsCustomising ] = useState( false );
	// Whether the preview shows what the AI's design in this style looks like.
	const [ showExample, setShowExample ] = useState( false );
	const [ feel, setFeel ] = useState( THEME );
	const adjustButtonRef = useRef( null );
	const backButtonRef = useRef( null );
	const movedFocus = useRef( false );
	// Designs whose sample could not be shown, small or large.
	const [ noThumbnail, setNoThumbnail ] = useState( [] );
	const [ noPreview, setNoPreview ] = useState( [] );
	// Stable, so that a load timeout is not restarted by a render.
	const hideThumbnail = useCallback(
		( look ) => setNoThumbnail( ( before ) => [ ...before, look ] ),
		[]
	);
	const hidePreview = useCallback(
		( look ) => setNoPreview( ( before ) => [ ...before, look ] ),
		[]
	);

	const load = useCallback( () => {
		setLoadError( '' );
		apiFetch( { path: PATH } )
			.then( ( answer ) => {
				setChoice( answer );
				// A page can name a design that has since been deleted.
				setSelected( ( before ) =>
					[ OWN, SURPRISE ].includes( before ) ||
					answer.designs.some( ( design ) => design.id === before )
						? before
						: answer.design
				);
			} )
			.catch( ( e ) =>
				setLoadError(
					getErrorMessage(
						e,
						__( 'The designs could not be loaded.', 'plume' )
					)
				)
			);
	}, [] );
	useEffect( () => {
		load();
	}, [ load ] );

	useEffect( () => {
		if ( movedFocus.current ) {
			( isAdjusting ? backButtonRef : adjustButtonRef ).current?.focus();
		}
		movedFocus.current = true;
	}, [ isAdjusting ] );

	const previews = givenPreviews ?? choice?.previews ?? {};
	const hasPreviews = Object.keys( previews ).length > 0;
	const all = choice?.designs ?? [];
	const design = all.find( ( { id } ) => id === selected );
	const settings = design && ( drafts[ selected ] ?? settingsOf( design ) );
	const canSave = Boolean( choice?.canSave );
	const isChanged = Boolean(
		design && ! sameSettings( settings, settingsOf( design ) )
	);
	const name =
		design &&
		( names[ selected ] ??
			( design.saved
				? design.name
				: freeName(
						sprintf(
							/* translators: %s: name of a page design, such as Mosaic. */
							__( 'My %s', 'plume' ),
							design.name
						),
						all
					) ) );
	const beside = isWide && hasPreviews;
	// A style the AI can design in: one of Plume's own, or its own choice.
	const canDesign = Boolean(
		designForMe &&
		( selected === SURPRISE || ( design && ! design.saved && ! isChanged ) )
	);

	const example = canDesign ? designForMe.examples?.[ selected ] : undefined;
	const showsExample = Boolean( example && showExample );
	// The looks are only the AI's, so they are offered where its design is
	// what is being looked at, or is all there is to see.
	const showsFeels = Boolean(
		canDesign &&
		designForMe.feels?.length &&
		( showsExample || SURPRISE === selected || ! hasPreviews )
	);

	// A look counts only while the looks are in view, so that what is asked for
	// is what is on the screen.
	const shownFeel = showsFeels ? feel : THEME;
	const hasOwnLook = THEME !== shownFeel;
	// A look of its own brings its colours and fonts, and either can be kept again.
	const kept = {
		colours: ! hasOwnLook,
		fonts: ! hasOwnLook || ! designForMe?.fonts,
		header: true,
		...ticks,
	};
	// Where there is nothing ready-made to use, the design is the main action.
	const isOnlyDesigned = SURPRISE === selected || hasOwnLook;

	function designIt() {
		onDesign( selected, kept, shownFeel );
		onClose();
	}

	function pickFeel( id ) {
		setFeel( id );
		setTicks( ( { header } ) =>
			undefined === header ? {} : { header }
		);
	}

	function pick( id ) {
		setSelected( id );
		setSaveError( '' );
		setSaved( '' );
	}

	function adjust( key, value ) {
		setSaved( '' );
		setDrafts( ( before ) => ( {
			...before,
			[ selected ]: { ...settings, [ key ]: value },
		} ) );
	}

	function fail( e, fallback ) {
		setSaveError( getErrorMessage( e, fallback ) );
		setIsSaving( false );
	}

	const forget = ( record, id ) => {
		const rest = { ...record };
		delete rest[ id ];
		return rest;
	};

	// Takes in the designs as they are after a change, and tells the opener what
	// its own design is now called.
	function take( answer, from ) {
		setChoice( ( before ) => ( { ...before, designs: answer.designs } ) );
		setDrafts( ( before ) => forget( before, from ) );
		setNames( ( before ) => forget( before, from ) );
		const own =
			answer.designs.find( ( { id } ) => id === choice.design ) ??
			answer.designs.find( ( { id } ) => 'clear' === id );
		onChanged( own.id, { name: own.name, swatch: own.swatch } );
	}

	/**
	 * Saves the design picked as adjusted.
	 *
	 * @param {boolean} asNew Whether to keep the one picked as it was.
	 * @return {Promise<?string>} The saved design's ID, null when it failed.
	 */
	async function keep( asNew ) {
		setIsSaving( true );
		setSaveError( '' );
		setSaved( '' );
		const update = design.saved && ! asNew;
		// A copy cannot share its original's name.
		const wanted = asNew ? freeName( name, all ) : name;
		try {
			const answer = await apiFetch( {
				path: update ? `${ SAVED_PATH }/${ selected }` : SAVED_PATH,
				method: 'POST',
				data: { name: wanted, ...settings },
			} );
			take( answer, selected );
			setSelected( answer.id );
			setSaved(
				sprintf(
					/* translators: %s: name of a saved page design. */
					__( 'Saved “%s” in your designs.', 'plume' ),
					answer.designs.find( ( { id } ) => id === answer.id )
						?.name ?? wanted
				)
			);
			setIsSaving( false );
			return answer.id;
		} catch ( e ) {
			fail(
				e,
				__(
					'The design could not be saved. Please try again.',
					'plume'
				)
			);
			return null;
		}
	}

	async function remove() {
		setIsSaving( true );
		setSaveError( '' );
		setSaved( '' );
		try {
			const answer = await apiFetch( {
				path: `${ SAVED_PATH }/${ selected }`,
				method: 'DELETE',
			} );
			take( answer, selected );
			setSelected( design.style );
			setSaved( __( 'Design deleted.', 'plume' ) );
			setIsSaving( false );
		} catch ( e ) {
			fail(
				e,
				__(
					'The design could not be deleted. Please try again.',
					'plume'
				)
			);
		}
	}

	async function apply() {
		// Adjustments not yet saved are saved first, as a page is drawn from a
		// design that is kept.
		const id = isChanged ? await keep( false ) : selected;
		if ( ! id ) {
			return;
		}
		setIsSaving( true );
		setSaveError( '' );
		try {
			if ( page ) {
				await page.apply( id );
			} else {
				const answer = await apiFetch( {
					path: PATH,
					method: 'POST',
					data: { design: id, ...( pageId && { page: pageId } ) },
				} );
				onUsed( id, { name: answer.name, swatch: answer.swatch } );
			}
			onClose();
		} catch ( e ) {
			fail(
				e,
				page
					? __(
							'The design could not be changed. Please try again.',
							'plume'
						)
					: __(
							'Your choice could not be saved. Please try again.',
							'plume'
						)
			);
		}
	}

	const extra = ( id, label ) => (
		<DesignItem
			key={ id }
			design={ { id, name: label } }
			group={ group }
			selected={ selected === id }
			url={ null }
			onPick={ pick }
		/>
	);

	let action = __( 'Use this design', 'plume' );
	if ( page && design ) {
		action = isChanged
			? __( 'Save and change the page', 'plume' )
			: sprintf(
					/* translators: %s: name of a page design, such as Mosaic. */
					__( 'Change to %s', 'plume' ),
					design.name
				);
	} else if ( isChanged ) {
		action = design.saved
			? __( 'Save changes and use', 'plume' )
			: __( 'Save and use', 'plume' );
	} else if ( isPhone && design ) {
		action = sprintf(
			/* translators: %s: name of a page design, such as Mosaic. */
			__( 'Use %s', 'plume' ),
			design.name
		);
	}

	const item = ( one ) => (
		<DesignItem
			key={ one.id }
			design={ one }
			group={ group }
			selected={ selected === one.id }
			url={
				noThumbnail.includes( one.id )
					? null
					: sampleUrl( previews, settingsOf( one ) )
			}
			onPick={ pick }
			onFail={ hideThumbnail }
		/>
	);

	const list = choice && (
		<fieldset className="plume-designer__list">
			<legend
				className={
					showsFeels
						? 'plume-designer__heading'
						: 'screen-reader-text'
				}
			>
				{ showsFeels
					? __( 'Layout', 'plume' )
					: __( 'Designs', 'plume' ) }
			</legend>
			{ ownDesign && extra( OWN, ownDesign.name ) }
			{ all.some( ( one ) => one.saved ) && (
				<>
					<p className="plume-designer__heading">
						{ __( 'Your designs', 'plume' ) }
					</p>
					{ all.filter( ( one ) => one.saved ).map( item ) }
					<p className="plume-designer__heading">
						{ __( 'Plume designs', 'plume' ) }
					</p>
				</>
			) }
			{ designForMe && extra( SURPRISE, __( 'Surprise me', 'plume' ) ) }
			{ all.filter( ( one ) => ! one.saved ).map( item ) }
		</fieldset>
	);

	const feels = showsFeels && (
		<FeelList
			feels={ designForMe.feels }
			selected={ feel }
			suggested={ designForMe.suggested }
			onPick={ pickFeel }
		/>
	);

	const panel = canSave && design && (
		<div className="plume-designer__adjust">
			{ ! beside && (
				<Button
					__next40pxDefaultSize
					ref={ backButtonRef }
					className="plume-designer__back"
					variant="tertiary"
					onClick={ () => setIsAdjusting( false ) }
				>
					{ __( 'Back to designs', 'plume' ) }
				</Button>
			) }
			<AdjustPanel
				// A half made deletion does not follow to another design.
				key={ selected }
				design={ design }
				settings={ settings }
				defaults={ choice.styles[ settings.style ] }
				own={ choice.own }
				colours={ choice.colours }
				name={ name }
				isBusy={ isSaving }
				onChange={ adjust }
				onName={ ( value ) =>
					setNames( ( before ) => ( {
						...before,
						[ selected ]: value,
					} ) )
				}
				onSave={ () => keep( false ) }
				onCopy={ () => keep( true ) }
				onDelete={ remove }
			/>
		</div>
	);

	const previewUrl = settings && sampleUrl( previews, settings );
	// What stands in the preview's place for a design there is no sample of: the
	// page itself where the card shows it in its own design, or a mark.
	const Mark = { [ SURPRISE ]: Shuffle, [ OWN ]: Sparkles }[ selected ];
	const unseen =
		( OWN === selected && ownPreview ) ||
		( Mark && (
			<Mark
				className="plume-designer__unseen"
				size={ 56 }
				aria-hidden="true"
			/>
		) );

	// Only one choice here costs anything, so where it is offered it is the one named.
	function creditNote() {
		if ( designForMe?.uses_credits ) {
			return __( 'Design it for me uses about 10 credits.', 'plume' );
		}
		return canSave
			? __( 'Choosing and adjusting use no credits.', 'plume' )
			: __( 'Choosing a design uses no credits.', 'plume' );
	}

	// A look is shown live, on the sample page in the layout picked.
	function feelExample() {
		const url = previews[ design.style ];
		const id = `${ selected }:${ feel }`;
		if ( ! hasOwnLook || ! url || noPreview.includes( id ) ) {
			return null;
		}
		return (
			<SampleFrame
				key={ id }
				look={ id }
				url={ `${ url }&plume_feel=${ feel }${
					kept.colours ? '&plume_own_colours=1' : ''
				}${ kept.fonts ? '&plume_own_fonts=1' : '' }` }
				name={ design.name }
				showName={ false }
				isPhone={ isPhone }
				onFail={ hidePreview }
			/>
		);
	}

	function preview() {
		if ( showsExample ) {
			return (
				feelExample() ?? (
					<div
						className="plume-designer__example"
						// Scrolled with the keyboard too.
						// eslint-disable-next-line jsx-a11y/no-noninteractive-tabindex
						tabIndex={ 0 }
					>
						<img
							src={ example }
							alt={ sprintf(
								/* translators: %s: name of a page design style, such as Mosaic. */
								__(
									'An example page designed in the %s style',
									'plume'
								),
								design.name
							) }
						/>
					</div>
				)
			);
		}
		if ( unseen ) {
			return unseen;
		}
		if ( previewUrl && ! noPreview.includes( selected ) ) {
			return (
				<SampleFrame
					key={ selected }
					look={ selected }
					url={ previewUrl }
					name={ design.name }
					showName={ false }
					isPhone={ isPhone }
					onFail={ hidePreview }
				/>
			);
		}
		return (
			<p role="status">
				{ __( 'This design could not be previewed.', 'plume' ) }
				{ ! changesDraft &&
					' ' +
						__(
							'You will see it on your page before you save it.',
							'plume'
						) }
			</p>
		);
	}

	return (
		<Modal
			title={ __( 'Choose a design', 'plume' ) }
			className="plume-designer"
			size={
				loadError || ( choice && ! hasPreviews ) ? 'medium' : 'fill'
			}
			isFullScreen={ isPhone }
			// Closing half way through a save would leave the choice in doubt.
			onRequestClose={ () => ! isSaving && onClose() }
		>
			{ loadError && (
				<div className="plume-designer__problem" role="alert">
					<p>{ loadError }</p>
					<Button variant="secondary" onClick={ load }>
						{ __( 'Try again', 'plume' ) }
					</Button>
				</div>
			) }
			{ ! choice && ! loadError && (
				<div className="plume-designer__loading">
					<Spinner />
				</div>
			) }
			{ choice && (
				<div
					className={ `plume-designer__body${
						hasPreviews ? '' : ' plume-designer__body--names'
					}${
						beside && ( panel || feels )
							? ' plume-designer__body--beside'
							: ''
					}${ feels ? ' plume-designer__body--feels' : '' }` }
				>
					{ beside || ! isAdjusting || ! panel ? list : panel }
					{ hasPreviews ? (
						<div className="plume-designer__preview">
							{ example && (
								<div
									className="plume-designer__views"
									role="group"
									aria-label={ __( 'Preview', 'plume' ) }
								>
									{ [
										[ false, __( 'Ready-made', 'plume' ) ],
										[
											true,
											__(
												'Designed for you: example',
												'plume'
											),
										],
									].map( ( [ value, label ] ) => (
										<Button
											key={ label }
											size="compact"
											isPressed={ showExample === value }
											onClick={ () =>
												setShowExample( value )
											}
										>
											{ label }
										</Button>
									) ) }
								</div>
							) }
							{ preview() }
						</div>
					) : (
						<p className="plume-designer__none">
							{ __(
								'Previews are not available on this site.',
								'plume'
							) }
							{ ! changesDraft &&
								' ' +
									__(
										'You will see the design on your page before you save it.',
										'plume'
									) }
						</p>
					) }
					{ beside && ( feels || panel ) }
					{ ! beside && ! ( isAdjusting && panel ) && feels }
				</div>
			) }
			<p className="plume-designer__saved" role="status">
				{ saved }
			</p>
			{ saveError && (
				<p className="plume-designer__error" role="alert">
					{ saveError }
				</p>
			) }
			{ canDesign && (
				<div className="plume-designer__keep">
					<Button
						variant="link"
						aria-expanded={ isCustomising }
						onClick={ () => setIsCustomising( ! isCustomising ) }
					>
						{ __( 'Customise', 'plume' ) }
					</Button>
					{ isCustomising && (
						<fieldset>
							<legend>
								{ __( 'Keep from my theme', 'plume' ) }
							</legend>
							{ [
								[ 'colours', __( 'Colours', 'plume' ) ],
								[ 'fonts', __( 'Fonts', 'plume' ) ],
								[
									'header',
									__( 'Header and footer', 'plume' ),
								],
							].map(
								( [ part, label ] ) =>
									// Colours can always be left to the design.
									( 'colours' === part ||
										designForMe[ part ] ) && (
										<CheckboxControl
											key={ part }
											__nextHasNoMarginBottom
											label={ label }
											checked={ kept[ part ] }
											onChange={ ( checked ) =>
												setTicks( {
													...ticks,
													[ part ]: checked,
												} )
											}
										/>
									)
							) }
						</fieldset>
					) }
				</div>
			) }
			<div className="plume-designer__footer">
				<p className="plume-designer__note">
					{ creditNote() }
					{ changesDraft &&
						' ' +
							__(
								'Choosing a design changes the saved draft.',
								'plume'
							) }
				</p>
				{ ! beside && ! isAdjusting && panel && ! showsExample && (
					<Button
						__next40pxDefaultSize
						ref={ adjustButtonRef }
						className="plume-designer__open-adjust"
						variant="secondary"
						onClick={ () => setIsAdjusting( true ) }
					>
						{ __( 'Adjust colour, corners and more', 'plume' ) }
					</Button>
				) }
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ onClose }
					disabled={ isSaving }
				>
					{ __( 'Cancel', 'plume' ) }
				</Button>
				{ canDesign && (
					<Button
						__next40pxDefaultSize
						variant={ isOnlyDesigned ? 'primary' : 'secondary' }
						onClick={ designIt }
						disabled={ isSaving }
					>
						{ __( 'Design it for me', 'plume' ) }
					</Button>
				) }
				{ ! isOnlyDesigned && (
					<Button
						__next40pxDefaultSize
						variant="primary"
						onClick={ apply }
						isBusy={ isSaving }
						disabled={
							( ! design && selected !== OWN ) ||
							isSaving ||
							( isChanged && ! name.trim() )
						}
						accessibleWhenDisabled
					>
						{ action }
					</Button>
				) }
			</div>
		</Modal>
	);
}
