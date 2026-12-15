import { useMemo } from '@wordpress/element';
import { useContentGaps } from '../../shared/contentGaps';
import AskBox from './AskBox';
import SetupSteps from './SetupSteps';
import NextMoves from './NextMoves';
import Favourites from './Favourites';
import HomeProBox from './HomeProBox';
import HomeCategories from './HomeCategories';
import useHomePrefs from './useHomePrefs';
import { buildMoves, buildSteps, favouriteRows } from './homeMoves';

// Stable fallbacks, so the memoised rules below do not rerun on every render.
const NO_SIGNALS = {};
const NO_ACTIONS = [];

/**
 * The action led body of the home screen.
 *
 * From top to bottom: the ask box, Get set up, ranked Next moves, Jump back in, the
 * static Pro box and the Browse everything directory. Ranking is rules only and reads
 * the server's signals, the content gap counts and the person's own preferences.
 * Opening a home action adds one to its use count, which feeds Jump back in.
 *
 * @param {Object}  props
 * @param {Object}  props.home         `plumeDashboard.home`: `signals` and `prefs`.
 * @param {Object}  props.homeActions  `plumeDashboard.homeActions`: `categories` and `actions`.
 * @param {Object}  props.urls         Dashboard URL map; `chat` is the ask box destination.
 * @param {string}  props.settingsUrl  Settings screen URL, '' when the person cannot open it.
 * @return {ReactElement} The body.
 *
 * @example
 * <ActionLedHome home={ home } homeActions={ homeActions } urls={ urls } settingsUrl={ settingsUrl } />
 */
export default function ActionLedHome( {
	home = {},
	homeActions = {},
	urls = {},
	settingsUrl = '',
} ) {
	const signals = home.signals ?? NO_SIGNALS;
	const actions = homeActions.actions ?? NO_ACTIONS;
	const [ prefs, update ] = useHomePrefs( home.prefs );
	const { status, data: gaps } = useContentGaps();
	const known = status === 'ready' ? gaps : null;

	const moves = useMemo(
		() =>
			buildMoves( {
				signals,
				gaps: known,
				actions,
				prefs,
				settingsUrl,
			} ),
		[ signals, known, actions, prefs, settingsUrl ]
	);
	const steps = useMemo(
		() => buildSteps( { signals, gaps: known, actions } ),
		[ signals, known, actions ]
	);
	const favourites = useMemo(
		() => favouriteRows( { actions, prefs } ),
		[ actions, prefs ]
	);

	const countUse = ( id ) => {
		if ( id ) {
			update( ( current ) => ( {
				...current,
				uses: {
					...current.uses,
					[ id ]: ( current.uses[ id ] ?? 0 ) + 1,
				},
			} ) );
		}
	};

	const togglePin = ( id ) =>
		update( ( current ) => ( {
			...current,
			pinned: current.pinned.includes( id )
				? current.pinned.filter( ( pinnedId ) => pinnedId !== id )
				: [ ...current.pinned, id ],
		} ) );

	return (
		<>
			<AskBox canAsk={ signals.canAsk === true } chatUrl={ urls.chat } />

			<SetupSteps
				steps={ steps }
				hidden={ prefs.setupHidden }
				onHide={ () =>
					update( ( current ) => ( {
						...current,
						setupHidden: true,
					} ) )
				}
				onOpen={ ( step ) => countUse( step.actionId ) }
			/>

			<NextMoves
				moves={ moves }
				settled={ status === 'ready' }
				resetAt={ signals.resetAt ?? '' }
				onOpen={ ( move ) => countUse( move.actionId ) }
				onDismiss={ ( move ) =>
					update( ( current ) => ( {
						...current,
						dismissed: {
							...current.dismissed,
							[ move.id ]: Math.floor( Date.now() / 1000 ),
						},
					} ) )
				}
			/>

			<Favourites
				kind={ favourites.kind }
				rows={ favourites.rows }
				onOpen={ ( action ) => countUse( action.id ) }
			/>

			<HomeProBox
				proBox={ signals.proBox }
				dismissed={ prefs.proDismissed }
				onDismiss={ () =>
					update( ( current ) => ( {
						...current,
						proDismissed: true,
					} ) )
				}
			/>

			<HomeCategories
				categories={ homeActions.categories }
				actions={ actions }
				pinned={ prefs.pinned }
				onTogglePin={ togglePin }
				onOpen={ ( action ) => countUse( action.id ) }
			/>
		</>
	);
}
