import {
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const TABS = [ 'chat', 'draft' ];

/**
 * Element ids that tie each tab to its panel.
 */
export const TAB_IDS = {
	chat: { tab: 'plume-tab-chat', panel: 'plume-panel-chat' },
	draft: { tab: 'plume-tab-draft', panel: 'plume-panel-draft' },
};

/**
 * Which of chat and draft a phone shows.
 *
 * The first draft of a chat opens on its tab. A later version leaves the person
 * where they are and marks the Draft tab until they look.
 *
 * @param {?string} planId  Plan of the draft beside the chat, null without one.
 * @param {boolean} isPhone Whether the tabs are on screen.
 * @return {{tab: string, unseen: boolean, select: Function}} `tab` is 'chat' or 'draft'.
 */
export function useDraftTabs( planId, isPhone ) {
	const [ tab, setTab ] = useState( 'chat' );
	const [ unseen, setUnseen ] = useState( false );
	const before = useRef( null );
	const focusDraft = useRef( false );

	useLayoutEffect( () => {
		const previous = before.current;
		before.current = planId;
		if ( ! planId ) {
			setTab( 'chat' );
			setUnseen( false );
		} else if ( ! previous ) {
			setTab( 'draft' );
			focusDraft.current = true;
		} else if ( previous !== planId && tab === 'chat' ) {
			setUnseen( true );
		}
	}, [ planId ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// On a phone the draft covers the message box, so focus goes with it.
	useEffect( () => {
		if ( focusDraft.current && tab === 'draft' ) {
			focusDraft.current = false;
			if ( isPhone ) {
				window.document.getElementById( TAB_IDS.draft.tab )?.focus();
			}
		}
	}, [ tab, isPhone ] );

	function select( name ) {
		setTab( name );
		if ( name === 'draft' ) {
			setUnseen( false );
		}
	}

	return { tab, unseen, select };
}

/**
 * The Chat and Draft tabs of a phone. Core's TabPanel cannot keep both panels in
 * the page or be switched from outside, so this follows the same pattern itself.
 *
 * @example
 * <DraftTabs tab="chat" unseen={ true } onSelect={ select } />
 *
 * @param {Object}   props
 * @param {string}   props.tab      The tab shown.
 * @param {boolean}  props.unseen   Whether a version of the draft has not been looked at.
 * @param {Function} props.onSelect Called with 'chat' or 'draft'.
 * @param {string}   [props.label]  Name of the second tab, where it shows something else.
 * @return {ReactElement}
 */
export default function DraftTabs( { tab, unseen, onSelect, label } ) {
	const labels = {
		chat: __( 'Chat', 'plume' ),
		draft: label ?? __( 'Draft', 'plume' ),
	};

	function handleKeyDown( event ) {
		const other = tab === 'chat' ? 'draft' : 'chat';
		const next = {
			ArrowLeft: other,
			ArrowRight: other,
			Home: TABS[ 0 ],
			End: TABS[ 1 ],
		}[ event.key ];
		if ( ! next ) {
			return;
		}
		event.preventDefault();
		onSelect( next );
		event.currentTarget.ownerDocument
			.getElementById( TAB_IDS[ next ].tab )
			?.focus();
	}

	return (
		<div className="plume-draft-tabs" role="tablist">
			{ TABS.map( ( name ) => (
				<button
					key={ name }
					type="button"
					role="tab"
					id={ TAB_IDS[ name ].tab }
					aria-controls={ TAB_IDS[ name ].panel }
					aria-selected={ tab === name }
					tabIndex={ tab === name ? 0 : -1 }
					onClick={ () => onSelect( name ) }
					onKeyDown={ handleKeyDown }
				>
					{ labels[ name ] }
					{ name === 'draft' && unseen && (
						<>
							<span
								className="plume-draft-tabs__dot"
								aria-hidden="true"
							/>
							<span className="screen-reader-text">
								{ __( ', new version', 'plume' ) }
							</span>
						</>
					) }
				</button>
			) ) }
		</div>
	);
}
