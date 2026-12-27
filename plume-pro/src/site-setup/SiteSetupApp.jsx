import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import {
	Button,
	CheckboxControl,
	DropdownMenu,
	Modal,
	Notice,
	Spinner,
} from '@wordpress/components';
import { getErrorMessage } from '../../../src/shared/errors';
import { useSetup } from './useSetup';
import { useWriting } from './useWriting';
import { viewOf } from './view';
import Business from './steps/Business';
import Design from './steps/Design';
import Pages from './steps/Pages';
import Check from './steps/Check';
import Publish from './steps/Publish';
import Live from './steps/Live';
import { isVersion, leadOf, Why } from './parts';

const STEPS = [
	[ 'business', () => __( 'Your business', 'plume-pro' ) ],
	[ 'design', () => __( 'Design', 'plume-pro' ) ],
	[ 'pages', () => __( 'Pages', 'plume-pro' ) ],
	[ 'check', () => __( 'Check', 'plume-pro' ) ],
];

/**
 * Whether publishing made pages, which putting back makes drafts.
 *
 * @param {Object} record What was published.
 * @return {boolean} True also for a record that lists no page.
 */
const madePages = ( record ) =>
	! record.pages?.length ||
	record.pages.some( ( page ) => ! isVersion( page ) );

/**
 * What putting everything back changes on this site.
 *
 * @param {Object} record `{ front, menu, sample, pages }`, whether publishing changed each.
 * @return {string} Plain sentences.
 */
const putBack = ( record ) => {
	const said = [];
	if ( record.pages?.some( isVersion ) ) {
		said.push( __( 'Your pages go back to how they were.', 'plume-pro' ) );
	}
	if ( madePages( record ) ) {
		said.push( __( 'Your new pages become drafts.', 'plume-pro' ) );
	}
	if ( record.front && record.menu ) {
		said.push(
			__(
				'Your front page and menu go back to how they were.',
				'plume-pro'
			)
		);
	} else if ( record.front ) {
		said.push(
			__( 'Your front page goes back to how it was.', 'plume-pro' )
		);
	} else if ( record.menu ) {
		said.push( __( 'Your menu goes back to how it was.', 'plume-pro' ) );
	}
	if ( record.sample ) {
		said.push( __( 'Sample Page comes back.', 'plume-pro' ) );
	}
	return said.join( ' ' );
};

/**
 * What is said of drafts that were to go to the bin and did not.
 *
 * @param {string[]} kept Page titles.
 * @return {string} A sentence, '' when none stayed.
 */
const notBinned = ( kept ) =>
	kept.length
		? sprintf(
				/* translators: %s: page titles. */
				__( 'These pages were not moved to the bin: %s', 'plume-pro' ),
				kept.join( ', ' )
			)
		: '';

/**
 * One thing that was not put back, in a sentence.
 *
 * @param {Object} item        What was left.
 * @param {string} item.title  Its name.
 * @param {string} item.reason Why it was left.
 * @return {string} The title and why.
 */
const named = ( { title, reason } ) =>
	sprintf(
		/* translators: 1: page title or what was left. 2: why, a sentence. */
		__( '%1$s: %2$s', 'plume-pro' ),
		title,
		reason
	);

/**
 * The guided set-up of a new site. What it shows comes from the server's state.
 *
 * @example
 * <SiteSetupApp chatUrl={ chatUrl } footerUrl={ footerUrl } />
 *
 * @param {Object} props
 * @param {string} props.chatUrl   The Plume home.
 * @param {string} props.footerUrl WordPress's editor for the footer, '' without the right.
 * @return {ReactElement} The screen.
 */
export default function SiteSetupApp( { chatUrl, footerUrl } ) {
	const { state, busy, error, send, tick, saving, refresh, clearError } =
		useSetup();
	const writing = useWriting( state, send, refresh );
	const [ override, setOverride ] = useState( '' );
	const [ modal, setModal ] = useState( '' );
	const [ left, setLeft ] = useState( null );
	const [ note, setNote ] = useState( '' );
	// Whether putting back moved every draft to the bin.
	const [ binned, setBinned ] = useState( false );
	// Whether what was put back had made pages of its own.
	const [ made, setMade ] = useState( true );
	// Why publishing went back to the check, until the person does something.
	const [ sentBack, setSentBack ] = useState( '' );
	const root = useRef( null );
	const step = state?.step;
	const view = state ? viewOf( state, override ) : '';
	const shownView = null !== left ? 'live' : view;

	// A change of step or of set-up on the server is where the person is now.
	useEffect( () => setOverride( '' ), [ step, state?.id ] );
	useEffect( () => clearError(), [ shownView, clearError ] );
	useEffect( () => {
		if ( 'check' !== shownView ) {
			setSentBack( '' );
		}
	}, [ shownView ] );

	// Focus goes to each new heading, a step's or a question's, but not on arriving.
	const heading = useRef( '' );
	useEffect( () => {
		const title = root.current?.querySelector( '.plume-setup__panel h1' );
		if ( ! title ) {
			return;
		}
		if ( heading.current && title.textContent !== heading.current ) {
			title.focus();
		}
		heading.current = title.textContent;
	} );

	// Each page that arrives is said aloud.
	const written = useRef( null );
	useEffect( () => {
		if ( ! state?.pages ) {
			return;
		}
		const now = state.pages.filter( ( page ) => 'written' === page.state );
		now.filter(
			( page ) => written.current && ! written.current.has( page.name )
		).forEach( ( page ) =>
			speak(
				sprintf(
					/* translators: %s: page title. */
					__( '%s is ready.', 'plume-pro' ),
					page.title
				)
			)
		);
		written.current = new Set( now.map( ( page ) => page.name ) );
	}, [ state?.pages ] );

	// The screen fills what is left of the window below the admin bar and any
	// notices, which come and go.
	const shownState = !! state;
	useEffect( () => {
		const element = root.current;
		if ( ! shownState || ! element ) {
			return undefined;
		}
		const fit = () => {
			const top = element.getBoundingClientRect().top + window.scrollY;
			element.style.setProperty(
				'--plume-setup-top',
				`${ Math.round( top ) }px`
			);
		};
		fit();
		window.addEventListener( 'resize', fit );
		const around = element.closest( '#wpbody-content' ) ?? document.body;
		const sizes = window.ResizeObserver
			? new window.ResizeObserver( fit )
			: null;
		sizes?.observe( around );
		const notices = new window.MutationObserver( fit );
		notices.observe( around, { childList: true, subtree: true } );
		return () => {
			window.removeEventListener( 'resize', fit );
			sizes?.disconnect();
			notices.disconnect();
		};
	}, [ shownState ] );

	const choose = ( data, alone = false ) =>
		data.pages
			? tick( data.pages )
			: send( alone ? 'stop' : 'choose', {
					path: '/choices',
					data: alone ? data : { version: state.version, ...data },
				} );
	const leave = async ( event ) => {
		const ticks = saving();
		if ( ticks ) {
			event.preventDefault();
			if ( await ticks ) {
				window.location.assign( chatUrl );
			}
		}
	};
	const draw = () =>
		send( 'drafts', { path: '/drafts', data: { version: state.version } } );
	const check = async () => {
		const got = await draw();
		if ( got?.answer ) {
			setOverride( '' );
		}
	};

	// Drafts behind the choices are drawn on entering the check. A drawing that
	// is refused leaves them behind, and only the person tries that again.
	const tried = useRef( false );
	useEffect( () => {
		if ( 'check' !== view || ! state.drafts_stale ) {
			tried.current = false;
		} else if ( ! tried.current && ! busy.drafts ) {
			tried.current = true;
			draw();
		}
	} );

	// Once the pages asked for are written, on to the check.
	const wasWriting = useRef( false );
	useEffect( () => {
		if ( ! state || 'pages' !== view ) {
			wasWriting.current = false;
			return;
		}
		if ( writing.queue.length ) {
			wasWriting.current = true;
		} else if (
			wasWriting.current &&
			! writing.current &&
			state.asked.length &&
			state.pages.every(
				( page ) => ! page.wanted || 'written' === page.state
			)
		) {
			wasWriting.current = false;
			check();
		}
	} );

	if ( ! state ) {
		return (
			<div className="plume-setup is-loading">
				{ error ? <Why error={ error } /> : <Spinner /> }
			</div>
		);
	}

	const undo = async ( trash ) => {
		setModal( '' );
		setMade( madePages( state.record ) );
		const got = await send( 'undo', {
			path: '/undo',
			data: {
				...( state.sentence ? { version: state.version } : {} ),
				...( trash ? { trash } : {} ),
			},
			replace: true,
		} );
		if ( ! got?.answer ) {
			return;
		}
		const {
			left: not,
			kept = [],
			trashed = [],
			sentence,
			step: now,
			record,
		} = got.answer;
		// With nothing left to put back, a set-up under way is gone on with.
		const stays = ! sentence || 'live' === now || record;
		// The set-up's own screens have no list, so what was left is said on top.
		setNote(
			[ ...( stays ? [] : not.map( named ) ), notBinned( kept ) ]
				.filter( Boolean )
				.join( ' ' )
		);
		setBinned( trashed.length > 0 && ! kept.length );
		setOverride( '' );
		if ( stays ) {
			setLeft( not );
		}
	};
	const startAgain = async ( trash ) => {
		setModal( '' );
		const got = await send( 'restart', {
			method: 'DELETE',
			path: `?version=${ state.version }${ trash ? '&trash=true' : '' }`,
			replace: true,
		} );
		if ( got?.answer ) {
			setNote( notBinned( got.answer.kept ?? [] ) );
			setOverride( '' );
			setLeft( null );
			writing.resume();
		}
	};

	const shared = { state, busy, error };
	const screens = {
		business: () => (
			<Business
				{ ...shared }
				send={ send }
				onLost={ writing.recover }
				onDone={ ( answered ) => {
					const home = leadOf( answered );
					if ( home && 'planned' === home.state ) {
						writing.write( home.name );
					}
				} }
			/>
		),
		design: () => (
			<Design
				{ ...shared }
				writing={ writing }
				onUse={ async ( design ) => {
					const got = await choose( { design } );
					if ( got?.answer ) {
						setOverride( 'design' === override ? '' : override );
					}
				} }
			/>
		),
		pages: () => (
			<Pages
				{ ...shared }
				writing={ writing }
				choose={ choose }
				onBack={ () => setOverride( 'design' ) }
				onCheck={ check }
			/>
		),
		check: () => (
			<Check
				{ ...shared }
				error={ error || ( state.refusal ? '' : sentBack ) }
				footerUrl={ footerUrl }
				onNext={ () => setOverride( 'publish' ) }
				onDesign={ () => setOverride( 'design' ) }
				onRedraw={ () => {
					setSentBack( '' );
					draw();
				} }
				writing={ writing }
				choose={ choose }
				send={ send }
				onPages={ () => setOverride( 'pages' ) }
			/>
		),
		publish: () => (
			<Publish
				{ ...shared }
				onBack={ () => setOverride( '' ) }
				onUndo={ () => setModal( 'undo' ) }
				onPublish={ async ( data ) => {
					const got = await send( 'publish', {
						path: '/publish',
						data: { version: state.version, ...data },
					} );
					// A page changed since goes back to the check first, and so
					// does a new version that misses a detail or that can no
					// longer be written over: the way on is there.
					const code = got?.error?.code;
					const unfilled =
						'plume_setup_gaps' === code &&
						state.pages.some(
							( page ) =>
								isVersion( page ) &&
								got.error.data?.names?.includes( page.title )
						);
					const stuck = got?.answer?.pages?.some(
						( page ) =>
							isVersion( page ) && page.wanted && page.problem
					);
					if ( stuck ) {
						setOverride( '' );
					} else if (
						unfilled ||
						[
							'plume_setup_redraw',
							'plume_setup_changed',
						].includes( code )
					) {
						setSentBack( getErrorMessage( got.error ) );
						setOverride( '' );
					}
				} }
			/>
		),
		live: () => (
			<Live
				{ ...shared }
				left={ left }
				binned={ binned }
				made={ made }
				chatUrl={ chatUrl }
				onUndo={ () => setModal( 'undo' ) }
			/>
		),
	};

	const at = STEPS.findIndex(
		( [ id ] ) => id === ( 'publish' === shownView ? 'check' : shownView )
	);
	const reached = STEPS.findIndex( ( [ id ] ) => id === state.step );
	const menu = [];
	// Also beside a publishing that stopped halfway: there must be a way on.
	if (
		state.mine &&
		state.sentence &&
		state.can.restart &&
		! state.publishing &&
		! state.record?.done
	) {
		menu.push( {
			title: __( 'Start again', 'plume-pro' ),
			onClick: () => setModal( 'restart' ),
		} );
	}
	if ( 'live' === shownView && state.record?.done && state.can.undo ) {
		menu.push( {
			title: __( 'Hide this from chat', 'plume-pro' ),
			onClick: async () => {
				const got = await send( 'hide', { path: '/hide' } );
				if ( got?.answer ) {
					window.location.assign( chatUrl );
				}
			},
		} );
	}

	return (
		<div className="plume-setup" ref={ root }>
			{ /* WordPress's page has its own banner and main already. */ }
			<div
				className={ `plume-setup__header${
					at >= 0 ? ' has-step' : ''
				}` }
			>
				<strong>{ __( 'Set up my site', 'plume-pro' ) }</strong>
				{ at >= 0 && (
					<ol>
						{ STEPS.map( ( [ id, label ], index ) => (
							<li
								key={ id }
								aria-current={
									index === at ? 'step' : undefined
								}
							>
								{ index > 0 &&
								index < reached &&
								index !== at &&
								'live' !== state.step &&
								! state.record?.current ? (
									<Button
										variant="link"
										onClick={ () =>
											setOverride(
												id === state.step ? '' : id
											)
										}
									>
										{ label() }
									</Button>
								) : (
									label()
								) }
							</li>
						) ) }
					</ol>
				) }
				<div className="plume-setup__header-end">
					{ /* After putting back, the screen's own button is the way. */ }
					{ ( 'live' !== shownView || state.record ) && (
						<Button
							variant="tertiary"
							href={ chatUrl }
							onClick={ leave }
						>
							{ 'live' === shownView
								? __( 'Back to chat', 'plume-pro' )
								: __( 'Save and leave', 'plume-pro' ) }
						</Button>
					) }
					{ menu.length > 0 && (
						<DropdownMenu
							icon="ellipsis"
							label={ __( 'More', 'plume-pro' ) }
							controls={ menu }
						/>
					) }
				</div>
			</div>
			{ note && (
				<Notice status="info" onRemove={ () => setNote( '' ) }>
					{ note }
				</Notice>
			) }
			{ /* Keyed, so that nothing typed for one set-up shows in the next. */ }
			<div className="plume-setup__main" key={ state.id }>
				{ screens[ shownView ]?.() }
				{ 'closed' === shownView && (
					<Closed>
						<h1 tabIndex={ -1 }>{ state.refusal.message }</h1>
						{ state.refusal.url && (
							<Button
								__next40pxDefaultSize
								variant="primary"
								href={ state.refusal.url }
							>
								{ [ 'not_empty', 'none' ].includes(
									state.refusal.code
								)
									? __( 'Open chat', 'plume-pro' )
									: __( 'Put it right', 'plume-pro' ) }
							</Button>
						) }
					</Closed>
				) }
				{ 'other' === shownView && (
					<Closed>
						<h1 tabIndex={ -1 }>
							{ sprintf(
								/* translators: %s: a person's name. */
								__(
									'%s is setting up this site.',
									'plume-pro'
								),
								state.owner_name
							) }
						</h1>
						<Why error={ error } />
						{ state.can.restart && (
							<Button
								__next40pxDefaultSize
								variant="primary"
								onClick={ () => setModal( 'restart' ) }
							>
								{ __( 'Start again', 'plume-pro' ) }
							</Button>
						) }
						{ state.can.undo && state.record && (
							<Button
								__next40pxDefaultSize
								variant="tertiary"
								onClick={ () => setModal( 'undo' ) }
							>
								{ __( 'Put everything back', 'plume-pro' ) }
							</Button>
						) }
					</Closed>
				) }
			</div>
			{ 'restart' === modal && (
				<StartAgain
					mine={ state.mine }
					onClose={ () => setModal( '' ) }
					onConfirm={ startAgain }
				/>
			) }
			{ 'undo' === modal && (
				<PutBack
					record={ state.record }
					onClose={ () => setModal( '' ) }
					onConfirm={ undo }
				/>
			) }
		</div>
	);
}

function Closed( { children } ) {
	return (
		<section className="plume-setup__panel is-alone">{ children }</section>
	);
}

/**
 * The choice about the drafts, the same when starting again and when putting
 * back. Pages changed by hand stay either way.
 *
 * @param {Object}   props
 * @param {boolean}  props.checked  Whether they go to the bin.
 * @param {Function} props.onChange Called with a choice.
 * @return {ReactElement} The tick.
 */
function DraftsChoice( { checked, onChange } ) {
	return (
		<CheckboxControl
			__nextHasNoMarginBottom
			label={ __( 'Move the drafts to the bin', 'plume-pro' ) }
			checked={ checked }
			onChange={ onChange }
		/>
	);
}

function PutBack( { record, onClose, onConfirm } ) {
	const [ trash, setTrash ] = useState( false );
	return (
		<Confirm
			title={ __( 'Put everything back?', 'plume-pro' ) }
			action={ __( 'Put everything back', 'plume-pro' ) }
			onClose={ onClose }
			onConfirm={ () => onConfirm( trash ) }
		>
			<p>{ putBack( record ) }</p>
			{ madePages( record ) && (
				<DraftsChoice checked={ trash } onChange={ setTrash } />
			) }
		</Confirm>
	);
}

function StartAgain( { mine, onClose, onConfirm } ) {
	const [ trash, setTrash ] = useState( false );
	return (
		<Confirm
			title={ __( 'Start again?', 'plume-pro' ) }
			action={ __( 'Start again', 'plume-pro' ) }
			onClose={ onClose }
			onConfirm={ () => onConfirm( trash ) }
		>
			{ mine ? (
				<DraftsChoice checked={ trash } onChange={ setTrash } />
			) : (
				<p>{ __( 'Their drafts stay.', 'plume-pro' ) }</p>
			) }
		</Confirm>
	);
}

function Confirm( { title, action, onClose, onConfirm, children } ) {
	return (
		<Modal
			className="plume-setup-modal"
			title={ title }
			onRequestClose={ onClose }
		>
			{ children }
			<div className="plume-setup__foot">
				<Button
					__next40pxDefaultSize
					variant="primary"
					onClick={ onConfirm }
				>
					{ action }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ onClose }
				>
					{ __( 'Cancel', 'plume-pro' ) }
				</Button>
			</div>
		</Modal>
	);
}
