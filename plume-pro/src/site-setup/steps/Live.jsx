import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import { Row, SiteStage, Slow, Why } from '../parts';

/**
 * The published site, or what was just put back. Without a published page to
 * show there is no preview.
 *
 * @param {Object}   props
 * @param {Object}   props.state   The set-up.
 * @param {Object}   props.busy    Requests running.
 * @param {string}   props.error   Message of the last failed request.
 * @param {?Array}   props.left    What could not be put back, null before trying.
 * @param {boolean}  props.binned  Whether the drafts went to the bin.
 * @param {boolean}  props.made    Whether what was put back had made pages.
 * @param {string}   props.chatUrl The Plume home.
 * @param {Function} props.onUndo  Opens "Put everything back".
 * @return {ReactElement} Both sides.
 */
export default function Live( {
	state,
	busy,
	error,
	left,
	binned,
	made,
	chatUrl,
	onUndo,
} ) {
	const [ shown, setShown ] = useState( '' );
	const { record } = state;
	const pages = ( record?.pages ?? [] )
		.filter( ( page ) => page.live )
		.map( ( page ) => ( {
			name: page.url,
			title: page.title,
			url: page.url,
			openUrl: page.url,
			path: page.url,
			hash: '',
		} ) );

	let heading = __( 'Your site is live', 'plume-pro' );
	if ( ! record ) {
		heading = __( 'Your site is back as it was', 'plume-pro' );
	} else if ( record.undoing ) {
		heading = __( 'Not everything is back yet', 'plume-pro' );
	} else if ( ! record.done ) {
		heading = __( 'Publishing did not finish', 'plume-pro' );
	}
	// On coming back, the server still has what was left and why. Putting back
	// that was cut off has no such list: then it is what is still published.
	let rows = left ?? record?.left ?? [];
	if ( ! left && ! rows.length && record?.undoing ) {
		rows = record.pages
			.filter( ( page ) => page.live )
			.map( ( page ) => ( {
				title: page.title,
				reason: __( 'Still published', 'plume-pro' ),
				url: page.edit_url,
			} ) );
	}
	let drafts = binned
		? __( 'Your new pages are in the bin.', 'plume-pro' )
		: __( 'Your new pages are drafts again.', 'plume-pro' );
	if ( ! record && rows.length ) {
		heading = __( 'Everything else is back as it was', 'plume-pro' );
		drafts = binned
			? __( 'New pages not listed here are in the bin.', 'plume-pro' )
			: __( 'New pages not listed here are drafts again.', 'plume-pro' );
	}

	const body = (
		<>
			<h1 tabIndex={ -1 }>{ heading }</h1>
			{ ! record && made && (
				<p>
					{ drafts }{ ' ' }
					{ ! binned && (
						<a href={ state.drafts_url }>
							{ __( 'See your drafts', 'plume-pro' ) }
						</a>
					) }
				</p>
			) }
			{ rows.length > 0 && (
				<ul className="plume-setup-rows">
					{ rows.map( ( item ) => (
						<Row
							key={ item.title + item.reason }
							title={ item.title }
							note={ item.reason }
						>
							{ item.url && (
								<Button
									variant="link"
									href={ item.url }
									target="_blank"
									aria-label={ sprintf(
										/* translators: %s: page title. */
										__( 'Open: %s', 'plume-pro' ),
										item.title
									) }
								>
									{ __( 'Open', 'plume-pro' ) }
								</Button>
							) }
						</Row>
					) ) }
				</ul>
			) }
			<Why error={ error } />
			<div className="plume-setup__foot">
				<Slow busy={ busy.undo } />
				{ record ? (
					<>
						<Button
							__next40pxDefaultSize
							variant="primary"
							href={ state.view_url }
							target="_blank"
						>
							{ __( 'View my site', 'plume-pro' ) }
						</Button>
						{ state.can.undo && (
							<Button
								__next40pxDefaultSize
								variant="tertiary"
								isBusy={ busy.undo }
								onClick={ onUndo }
							>
								{ __( 'Put everything back', 'plume-pro' ) }
							</Button>
						) }
					</>
				) : (
					<Button
						__next40pxDefaultSize
						variant="primary"
						href={ chatUrl }
					>
						{ __( 'Back to chat', 'plume-pro' ) }
					</Button>
				) }
			</div>
		</>
	);

	if ( ! pages.length ) {
		return (
			<section className="plume-setup__panel is-alone">{ body }</section>
		);
	}

	return (
		<>
			<section className="plume-setup__panel">{ body }</section>
			<SiteStage
				pages={ pages }
				shown={ shown }
				onShow={ setShown }
				sameOrigin={ state.frame_same_origin }
				plain
			/>
		</>
	);
}
