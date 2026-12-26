import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import { SiteStage, Why } from '../parts';

/**
 * The published site, or what was just put back. Without a published page to
 * show there is no preview.
 *
 * @param {Object}   props
 * @param {Object}   props.state   The set-up.
 * @param {Object}   props.busy    Requests running.
 * @param {string}   props.error   Message of the last failed request.
 * @param {?Array}   props.left    What could not be put back, null before trying.
 * @param {string}   props.chatUrl The Plume home.
 * @param {Function} props.onUndo  Opens "Put everything back".
 * @return {ReactElement} Both sides.
 */
export default function Live( { state, busy, error, left, chatUrl, onUndo } ) {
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
	} else if ( ! record.done ) {
		heading = __( 'Not everything is back yet', 'plume-pro' );
	}

	const body = (
		<>
			<h1 tabIndex={ -1 }>{ heading }</h1>
			{ ! record && (
				<p>
					{ __( 'Your new pages are drafts again.', 'plume-pro' ) }{ ' ' }
					<a href={ state.drafts_url }>
						{ __( 'See your drafts', 'plume-pro' ) }
					</a>
				</p>
			) }
			{ left?.length > 0 && (
				<ul className="plume-setup-rows">
					{ left.map( ( item ) => (
						<li key={ item.title + item.reason }>
							<span className="plume-setup-rows__text">
								<b>{ item.title }</b>
								<small>{ item.reason }</small>
							</span>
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
						</li>
					) ) }
				</ul>
			) }
			<Why error={ error } />
			<div className="plume-setup__foot">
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
