import { useCallback, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Notice } from '@wordpress/components';
import ChangeList from '../../../shared/ChangeList';
import { keepAsk } from '../../../shared/askKey';
import { chatFromUrl } from './chatAddress';
import ChangeActions from './ChangeActions';
import DraftDialogs from './DraftDialogs';
import DraftFrame from './DraftFrame';
import { changeKind, eachPart } from './draftDocument';
import useLaptopScale from './useLaptopScale';
import './draft-pane.css';

/**
 * A waiting change to a page made with blocks, beside the chat: the page as the
 * site's theme would draw it, a line round each changed section, and the buttons
 * that decide.
 *
 * A change the theme cannot show is listed only. Apply stays off until the page
 * has been drawn or found undrawable.
 *
 * @example
 * <PageChangePane page={ pageChange } isBusy={ isLoading } isPhone={ false } onDone={ refresh } />
 *
 * @param {Object}   props
 * @param {Object}   props.page    From usePageChanges(), while its change waits.
 * @param {boolean}  props.isBusy  A reply is being written, so nothing may be saved yet.
 * @param {boolean}  props.isPhone Whether the window is the size of a phone's.
 * @param {Function} props.onDone  Called once the change is applied or discarded.
 * @return {ReactElement}
 */
export default function PageChangePane( { page, isBusy, isPhone, onDone } ) {
	const { card } = page;
	const { url, parts } = card.page_view;
	const { changes, addresses } = card.preview;
	const [ drawn, setDrawn ] = useState( '' );
	const [ failed, setFailed ] = useState( '' );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ dialog, setDialog ] = useState( null );
	const viewRef = useRef( null );
	useLaptopScale( viewRef );

	const inTheme = failed !== url;
	const kind = useMemo(
		() => changeKind( __( 'Changed page', 'plume' ), parts ),
		[ parts ]
	);
	const runs = useMemo( () => eachPart( parts ), [ parts ] );
	const fail = useCallback( ( address ) => setFailed( address ), [] );

	// The editor applies the change that is kept here, once, without saving.
	const keep = () =>
		keepAsk(
			card.id,
			card.request,
			{ change: card.change },
			chatFromUrl()
		);

	async function act( action ) {
		setDialog( null );
		setError( '' );
		setIsSaving( true );
		try {
			const answer = await page.call( action, { change: card.change } );
			// First: taking the pane away is what hands the focus to the message box.
			onDone();
			page.done( answer );
		} catch ( err ) {
			setError( err.message );
			setIsSaving( false );
		}
	}

	return (
		<div className="plume-draft-pane">
			<ChangeActions
				isPhone={ isPhone }
				held={ isBusy || isSaving }
				// Nothing is saved before the person has been shown it.
				locked={ isBusy || isSaving || ( inTheme && drawn !== url ) }
				isSaving={ isSaving }
				previewUrl={ inTheme ? url : '' }
				editUrl={ card.edit_url }
				// The new tab takes a copy of what is kept here only with `opener`.
				editProps={ { rel: 'opener', onClick: keep, onAuxClick: keep } }
				applyLabel={ __( 'Apply update', 'plume' ) }
				onDiscard={ () => setDialog( 'discard' ) }
				onApply={ () => act( 'save' ) }
			/>

			{ error && (
				<Notice status="error" onRemove={ () => setError( '' ) }>
					{ error }
				</Notice>
			) }

			{ inTheme && (
				<div
					ref={ viewRef }
					className={
						isPhone
							? 'plume-draft-pane__view'
							: 'plume-draft-pane__view is-laptop'
					}
				>
					<DraftFrame
						src={ url }
						title={ card.title }
						changed={ runs }
						kind={ kind }
						onDrawn={ setDrawn }
						onFail={ fail }
					/>
				</div>
			) }

			<details
				className={ `plume-draft-pane__extras plume-draft-pane__changes plume-page-pane__changes${
					inTheme ? '' : ' is-alone'
				}` }
				open
			>
				<summary>
					{ sprintf(
						/* translators: %d: number of proposed changes */
						_n(
							'%d change',
							'%d changes',
							changes.length,
							'plume'
						),
						changes.length
					) }
				</summary>
				<ChangeList
					changes={ changes }
					addresses={ addresses }
					proposed
				/>
			</details>

			<DraftDialogs
				open={ dialog }
				onClose={ () => setDialog( null ) }
				onDiscard={ () => act( 'discard' ) }
				discard={ {
					title: __( 'Discard this change?', 'plume' ),
					keep: __( 'Keep change', 'plume' ),
				} }
			/>
		</div>
	);
}
