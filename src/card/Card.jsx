import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import PlanChanges from '../admin/components/Chat/PlanChanges';
import InlineDiff from '../shared/diff/InlineDiff';
import { setOutsideAddress } from '../shared/diff/siteAddress';
import { statusLabel } from '../shared/PostStatusBadge';
import { callTool, request } from './bridge';

const FOLDED = {
	replaced: __( 'Replaced', 'plume' ),
	discarded: __( 'Discarded', 'plume' ),
	closed: __( 'No longer waiting', 'plume' ),
};

// Told to the AI, so that it knows the press was the person's own.
const PRESSED = {
	approve: 'approved it',
	discard: 'discarded it',
};

const open = ( url ) => request( 'ui/open-link', { url } ).catch( () => {} );

/**
 * One suggestion, as it stands now, with the buttons the person may press.
 *
 * @param {Object} props
 * @param {number} props.suggestion Its number.
 * @param {string} props.version    The version this card was made for.
 * @param {string} [props.title]    Its title when it was made.
 * @param {string} [props.reviewUrl] Where to review it in Plume.
 * @return {Element|null} The card.
 * @example
 * <Card suggestion={ 12 } version="a1b2" title="Our story" />
 */
export default function Card( { suggestion, version, title, reviewUrl } ) {
	const [ view, setView ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ failed, setFailed ] = useState( '' );
	const card = useRef();
	const status = useRef();
	status.current = view?.status;
	const switchedOff = useRef();
	switchedOff.current = view?.approve_in;
	const which = { suggestion, version };

	const show = async () => {
		try {
			const next = await callTool( 'plume-card-show', which );
			setOutsideAddress( next.home );
			setView( next );
		} catch {
			// A card that already shows something keeps it, and looks again later.
			setView( ( old ) => old ?? { status: 'review' } );
		}
	};

	// Another version, or Plume itself, may have dealt with it while it was out of
	// sight. It is asked then, never on a timer.
	const check = async () => {
		if ( ! [ 'waiting', 'review' ].includes( status.current ) ) {
			return;
		}
		// Approving may have been turned on since.
		if ( switchedOff.current ) {
			await show();
			return;
		}
		const now = await callTool( 'plume-check-suggestion', which ).catch(
			() => null
		);
		const next = {
			replaced: 'replaced',
			approved: 'approved',
			not_waiting: 'closed',
		}[ now?.status ];
		if ( next ) {
			setView( ( old ) => ( { ...old, ...now, status: next } ) );
		}
	};

	useEffect( () => {
		show();
		let hidden = false;
		const look = ( visible ) => {
			if ( visible && hidden ) {
				check();
			}
			hidden = ! visible;
		};
		const change = () => look( document.visibilityState === 'visible' );
		document.addEventListener( 'visibilitychange', change );
		const observer = window.IntersectionObserver
			? new window.IntersectionObserver( ( [ entry ] ) =>
					look( entry.isIntersecting )
				)
			: null;
		observer?.observe( card.current );
		return () => {
			observer?.disconnect();
			document.removeEventListener( 'visibilitychange', change );
		};
		// A card stands for one version for as long as it lives.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	const press = async ( decision ) => {
		setBusy( true );
		setFailed( '' );
		const result = await callTool( 'plume-card-decide', {
			...which,
			code: view.code,
			decision,
		} ).catch( () => ( { status: 'refused' } ) );
		if ( result.status === 'refused' ) {
			await show();
			setFailed(
				result.message ||
					__( 'That did not work. Press the button again.', 'plume' )
			);
		} else {
			setView( ( old ) => ( { ...old, ...result } ) );
			request( 'ui/update-model-context', {
				content: [
					{
						type: 'text',
						text: `The person pressed the button on Plume's card for suggestion ${ suggestion } and ${ PRESSED[ decision ] }.`,
					},
				],
			} ).catch( () => {} );
		}
		setBusy( false );
	};

	const heading = view?.title ?? title;
	const folded = FOLDED[ view?.status ];
	const approved = view?.status === 'approved';
	const waiting = view?.status === 'waiting';
	// Also what can only be approved in Plume, which comes with its text and no approval code.
	const readable =
		waiting || ( view?.status === 'review' && view.after !== undefined );
	const postStatus = view?.post_status ?? 'draft';
	const isLive = postStatus === 'publish';

	return (
		<section
			ref={ card }
			className={ `plume-card${ view?.is_new ? ' plume-card--new' : '' }` }
			aria-label="Plume"
		>
			{ view && (
				<header className="plume-card__header">
					<strong dir="auto">{ heading }</strong>
					{ folded ? (
						<span className="plume-card__folded">{ folded }</span>
					) : (
						<span
							className={ `plume-card__pill${
								isLive ? ' plume-card__pill--live' : ''
							}` }
						>
							{ isLive
								? __( 'Live', 'plume' )
								: statusLabel( postStatus ) }
						</span>
					) }
					{ ! folded && (
						<span className="plume-card__site" dir="auto">
							{ view.site }
						</span>
					) }
				</header>
			) }

			{ readable && (
				// Links are there to be read. The handler also sees a link opened by key.
				<div
					className="plume-card__body"
					tabIndex={ 0 }
					onClickCapture={ ( event ) => {
						if ( event.target.closest( 'a, area' ) ) {
							event.preventDefault();
						}
					} }
				>
					<PlanChanges
						heading={ __( 'Changes', 'plume' ) }
						changes={ view.changes }
						skipped={ view.skipped }
						showCurrent={ ! view.is_new }
					/>
					<InlineDiff
						key={ view.code }
						before={ view.before }
						after={ view.after }
						changedOnly={ ! view.is_new }
					/>
				</div>
			) }

			{ view && ! folded && (
				<footer className="plume-card__footer">
					<p
						className={ `plume-card__status${
							approved ? ' plume-card__status--done' : ''
						}${
							view.approve_in ? ' plume-card__status--hint' : ''
						}` }
						role="status"
					>
						{ approved &&
							( isLive
								? __( 'Published', 'plume' )
								: __( 'Draft saved', 'plume' ) ) }
						{ waiting && failed }
						{ view.status === 'review' && view.message }
						{ view.status === 'review' &&
							view.approve_in &&
							sprintf(
								/* translators: %s: name of the AI app. */
								__(
									'Turn on “Approve in %s” under Plume AI, Settings, Features.',
									'plume'
								),
								view.approve_in
							) }
					</p>
					{ waiting && (
						<>
							<button
								type="button"
								className="plume-card__quiet"
								disabled={ busy }
								onClick={ () => press( 'discard' ) }
							>
								{ __( 'Discard', 'plume' ) }
							</button>
							<button
								type="button"
								className="plume-card__main"
								disabled={ busy }
								onClick={ () => press( 'approve' ) }
							>
								{ view.saves_as === 'publish'
									? __( 'Publish', 'plume' )
									: __( 'Save draft', 'plume' ) }
							</button>
						</>
					) }
					{ approved && (
						<>
							<button
								type="button"
								className="plume-card__quiet"
								onClick={ () =>
									open( view.review_url ?? reviewUrl )
								}
							>
								{ __( 'See what changed', 'plume' ) }
							</button>
							<button
								type="button"
								onClick={ () => open( view.url ) }
							>
								{ isLive
									? __( 'View post', 'plume' )
									: __( 'Open draft', 'plume' ) }
							</button>
						</>
					) }
					{ view.status === 'review' && (
						<button
							type="button"
							className="plume-card__main"
							onClick={ () =>
								open( view.review_url ?? reviewUrl )
							}
						>
							{ __( 'Review in Plume', 'plume' ) }
						</button>
					) }
				</footer>
			) }
		</section>
	);
}
