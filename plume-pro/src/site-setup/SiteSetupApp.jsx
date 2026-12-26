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
import { Why } from './parts';

const STEPS = [
	[ 'business', () => __( 'Your business', 'plume-pro' ) ],
	[ 'design', () => __( 'Design', 'plume-pro' ) ],
	[ 'pages', () => __( 'Pages', 'plume-pro' ) ],
	[ 'check', () => __( 'Check', 'plume-pro' ) ],
];

/**
 * What putting everything back changes on this site.
 *
 * @param {Object} record `{ front, menu, sample }`, whether publishing changed each.
 * @return {string} Plain sentences.
 */
const putBack = ( record ) => {
	const said = [ __( 'Your new pages become drafts.', 'plume-pro' ) ];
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
	const { state, busy, error, send, refresh, clearError } = useSetup();
	const writing = useWriting( state, send, refresh );
	const [ override, setOverride ] = useState( '' );
	const [ modal, setModal ] = useState( '' );
	const [ left, setLeft ] = useState( null );
	const [ note, setNote ] = useState( '' );
	// Why publishing went back to the check, until the person does something.
	const [ sentBack, setSentBack ] = useState( '' );
	const root = useRef( null );
	const step = state?.step;
	const view = state ? viewOf( state, override ) : '';
	const shownView = null !== left ? 'live' : view;

	// A change of step on the server is where the person is now.
	useEffect( () => setOverride( '' ), [ step ] );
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
		send( alone ? 'stop' : 'choose', {
			path: '/choices',
			data: alone ? data : { version: state.version, ...data },
		} );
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

	const undo = async () => {
		setModal( '' );
		const got = await send( 'undo', {
			path: '/undo',
			data: state.sentence ? { version: state.version } : {},
			replace: true,
		} );
		if ( ! got?.answer ) {
			return;
		}
		const { left: not, sentence, step: now } = got.answer;
		if ( sentence && 'live' !== now ) {
			// The set-up is still under way, so the person goes on with it.
			setOverride( '' );
			setNote(
				not.length
					? not
							.map( ( item ) =>
								sprintf(
									/* translators: 1: what was not put back, 2: why. */
									__( '%1$s: %2$s', 'plume-pro' ),
									item.title,
									item.reason
								)
							)
							.join( ' ' )
					: ''
			);
		} else {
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
			const kept = got.answer.kept ?? [];
			setNote(
				kept.length
					? sprintf(
							/* translators: %s: page titles. */
							__(
								'These pages were not moved to the bin: %s',
								'plume-pro'
							),
							kept.join( ', ' )
						)
					: ''
			);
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
					const home = answered.pages[ 0 ];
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
					// A page changed since goes back to the check first.
					if (
						[
							'plume_setup_redraw',
							'plume_setup_changed',
						].includes( got?.error?.code )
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
			<header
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
								'live' !== state.step ? (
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
					<Button variant="tertiary" href={ chatUrl }>
						{ 'live' === shownView
							? __( 'Back to chat', 'plume-pro' )
							: __( 'Save and leave', 'plume-pro' ) }
					</Button>
					{ menu.length > 0 && (
						<DropdownMenu
							icon="ellipsis"
							label={ __( 'More', 'plume-pro' ) }
							controls={ menu }
						/>
					) }
				</div>
			</header>
			{ note && (
				<Notice status="info" onRemove={ () => setNote( '' ) }>
					{ note }
				</Notice>
			) }
			<main className="plume-setup__main">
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
								{ 'not_empty' === state.refusal.code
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
			</main>
			{ 'restart' === modal && (
				<StartAgain
					mine={ state.mine }
					onClose={ () => setModal( '' ) }
					onConfirm={ startAgain }
				/>
			) }
			{ 'undo' === modal && (
				<Modal
					className="plume-setup-modal"
					title={ __( 'Put everything back?', 'plume-pro' ) }
					onRequestClose={ () => setModal( '' ) }
				>
					<p>{ putBack( state.record ) }</p>
					<div className="plume-setup__foot">
						<Button
							__next40pxDefaultSize
							variant="primary"
							onClick={ undo }
						>
							{ __( 'Put everything back', 'plume-pro' ) }
						</Button>
						<Button
							__next40pxDefaultSize
							variant="tertiary"
							onClick={ () => setModal( '' ) }
						>
							{ __( 'Cancel', 'plume-pro' ) }
						</Button>
					</div>
				</Modal>
			) }
		</div>
	);
}

function Closed( { children } ) {
	return (
		<section className="plume-setup__panel is-alone">{ children }</section>
	);
}

function StartAgain( { mine, onClose, onConfirm } ) {
	const [ trash, setTrash ] = useState( false );
	return (
		<Modal
			className="plume-setup-modal"
			title={ __( 'Start again?', 'plume-pro' ) }
			onRequestClose={ onClose }
		>
			{ mine ? (
				<CheckboxControl
					__nextHasNoMarginBottom
					label={ __( 'Move the drafts to the bin', 'plume-pro' ) }
					checked={ trash }
					onChange={ setTrash }
				/>
			) : (
				<p>{ __( 'Their drafts stay.', 'plume-pro' ) }</p>
			) }
			<div className="plume-setup__foot">
				<Button
					__next40pxDefaultSize
					variant="primary"
					onClick={ () => onConfirm( trash ) }
				>
					{ __( 'Start again', 'plume-pro' ) }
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
