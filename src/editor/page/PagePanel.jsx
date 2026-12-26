import { useEffect, useMemo, useRef } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, ExternalLink } from '@wordpress/components';
import { useViewportMatch } from '@wordpress/compose';
import { useDispatch, useSelect } from '@wordpress/data';
import { PluginPrePublishPanel, PluginSidebar } from '@wordpress/editor';
import openDetails from './openDetails';
import { STORE_NAME } from './storeName';
import './page-panel.css';

const NOTICE_ID = 'plume-page-details';
const SIDEBAR = 'plume-page/plume-page-check';
const PLUME_SIDEBAR = 'plume/plume-sidebar';
const NONE = [];

/**
 * The details still to fill in, as a list.
 *
 * @param {Object} props
 * @param {Array}  props.details `{label, text}` still on the page.
 * @return {ReactElement}
 */
function Details( { details } ) {
	if ( ! details.length ) {
		return <p>{ __( 'Nothing left to fill in.', 'plume' ) }</p>;
	}
	return (
		<ul className="plume-page-check__list">
			{ details.map( ( { label, text } ) => (
				<li key={ text }>
					<strong>{ label }</strong>
					<span>
						{ sprintf(
							/* translators: %s: placeholder words on the page. */
							__( 'Now says: %s', 'plume' ),
							text
						) }
					</span>
				</li>
			) ) }
		</ul>
	);
}

/**
 * The details still on the page, followed as it is edited, with any that a
 * change asked for has brought.
 *
 * @param {Array} details `{label, text}` the page had when the editor opened.
 * @return {Array} Those still to fill in.
 */
function useOpenDetails( details = NONE ) {
	// The store is only there on a page that may be changed by asking.
	const added = useSelect(
		( select ) => select( STORE_NAME )?.getState?.().toCheck ?? NONE,
		[]
	);
	// Reading the content writes out the whole page, so only when there is something to look for.
	const isLooking = details.length > 0 || added.length > 0;
	const content = useSelect(
		( select ) =>
			isLooking ? select( 'core/editor' ).getEditedPostContent() : '',
		[ isLooking ]
	);
	return useMemo( () => {
		const all = new Map(
			[ ...details, ...added ].map( ( detail ) => [
				detail.text,
				detail,
			] )
		);
		return openDetails( [ ...all.values() ], content );
	}, [ details, added, content ] );
}

/**
 * The details to fill in, on a page that was not opened from a Plume card.
 * Nothing shows when there are none.
 *
 * @example
 * <PageDetails details={ window.plumeData.pageCheck.details } />
 *
 * @param {Object} props
 * @param {Array}  props.details `{label, text}` the page has.
 * @return {ReactElement|null}
 */
export function PageDetails( { details } ) {
	const open = useOpenDetails( details );

	if ( ! open.length ) {
		return null;
	}
	return (
		<div className="plume-page-check">
			<h3>{ __( 'Fill in before you publish', 'plume' ) }</h3>
			<Details details={ open } />
		</div>
	);
}

/**
 * The details to fill in, where each link goes, anything that was left out and
 * the way back to chat.
 *
 * @example
 * <PageCheck check={ window.plumeData.pageCheck } />
 *
 * @param {Object} props
 * @param {Object} props.check As PagePanel takes it.
 * @return {ReactElement}
 */
export function PageCheck( { check } ) {
	const { details, links, leftOut, chatUrl, binUrl } = check;
	const open = useOpenDetails( details );

	return (
		<div className="plume-page-check">
			<h3>{ __( 'Fill in before you publish', 'plume' ) }</h3>
			<Details details={ open } />
			{ links.length > 0 && (
				<>
					<h3>{ __( 'Links on this page', 'plume' ) }</h3>
					<ul className="plume-page-check__list">
						{ links.map( ( { words, url, found }, i ) => (
							<li key={ `${ i }-${ url }` }>
								<strong>{ words || url }</strong>
								<ExternalLink href={ url }>
									{ url }
								</ExternalLink>
								{ false === found && (
									<span className="plume-page-check__warning">
										{ __(
											'Not found on this site',
											'plume'
										) }
									</span>
								) }
							</li>
						) ) }
					</ul>
				</>
			) }
			{ leftOut.length > 0 && (
				<>
					<h3>{ __( 'Left out', 'plume' ) }</h3>
					<ul className="plume-page-check__list">
						{ leftOut.map( ( note ) => (
							<li key={ note }>{ note }</li>
						) ) }
					</ul>
				</>
			) }
			<div className="plume-page-check__actions">
				<Button
					__next40pxDefaultSize
					variant="secondary"
					href={ chatUrl }
				>
					{ __( 'Back to chat', 'plume' ) }
				</Button>
				{ binUrl && (
					<Button
						__next40pxDefaultSize
						variant="tertiary"
						isDestructive
						href={ binUrl }
					>
						{ __( 'Move to bin', 'plume' ) }
					</Button>
				) }
			</div>
		</div>
	);
}

/**
 * What to check before publishing a page: the details to fill in and, when the
 * page was opened from a Plume card, where each link goes and anything that was
 * left out. Nothing here calls a provider or changes the page.
 *
 * @example
 * <PagePanel check={ window.plumeData.pageCheck } />
 *
 * @param {Object}  props
 * @param {boolean} [props.embedded]    Whether the check sits in the Plume sidebar,
 *                                      on a page that may be changed by asking.
 * @param {Object}  props.check         What the server read when the editor opened.
 * @param {boolean} [props.check.opened] False when the page was not opened from a
 *                                      Plume card: nothing opens by itself.
 * @param {Array}  props.check.details `{label, text}` the page was made with.
 * @param {Array}  props.check.links   `{words, url, found}` on the page.
 * @param {Array}  props.check.leftOut Sentences about what was left out.
 * @param {string} props.check.chatUrl The chat that wrote the page.
 * @param {string} props.check.binUrl  Moves the page to the bin, '' if not allowed.
 * @return {ReactElement}
 */
export default function PagePanel( { check, embedded = false } ) {
	const open = useOpenDetails( check.details );
	const count = open.length;
	const opened = false !== check.opened;
	const sidebarName = embedded ? PLUME_SIDEBAR : SIDEBAR;
	// The editor puts its own sidebar up as it loads, so ours waits for that.
	const isEditorSettled = useSelect(
		( select ) =>
			undefined !==
			select( 'core/interface' ).getActiveComplementaryArea( 'core' ),
		[]
	);
	const isWide = useViewportMatch( 'medium' );
	const { createNotice, removeNotice } = useDispatch( 'core/notices' );
	const { openGeneralSidebar } = useDispatch( 'core/edit-post' );
	const hasOpened = useRef( false );

	// Beside the page where there is room. On a phone it would cover the page,
	// so a notice offers it instead.
	useEffect( () => {
		if ( opened && isWide && isEditorSettled && ! hasOpened.current ) {
			hasOpened.current = true;
			openGeneralSidebar( sidebarName );
		}
	}, [ opened, isWide, isEditorSettled, openGeneralSidebar, sidebarName ] );

	useEffect( () => {
		if ( ! opened || isWide || ( ! count && ! embedded ) ) {
			removeNotice( NOTICE_ID );
			return;
		}
		// With nothing left to fill in, the next thing to do is ask for changes.
		if ( ! count ) {
			createNotice(
				'info',
				__( 'All the details are filled in.', 'plume' ),
				{
					id: NOTICE_ID,
					isDismissible: true,
					speak: false,
					actions: [
						{
							label: __(
								'Ask Plume to change this page',
								'plume'
							),
							onClick: () => openGeneralSidebar( sidebarName ),
						},
					],
				}
			);
			return;
		}
		createNotice(
			'warning',
			sprintf(
				/* translators: %d: number of details. */
				_n(
					'%d detail to fill in before you publish.',
					'%d details to fill in before you publish.',
					count,
					'plume'
				),
				count
			),
			{
				id: NOTICE_ID,
				isDismissible: true,
				speak: false,
				actions: [
					{
						label: __( 'Show them', 'plume' ),
						onClick: () => openGeneralSidebar( sidebarName ),
					},
				],
			}
		);
	}, [
		opened,
		isWide,
		count,
		embedded,
		sidebarName,
		createNotice,
		removeNotice,
		openGeneralSidebar,
	] );

	const title = __( 'Page check', 'plume' );

	return (
		<>
			{ ! embedded && (
				<PluginSidebar
					name="plume-page-check"
					title={ title }
					icon="yes-alt"
				>
					<PageCheck check={ check } />
				</PluginSidebar>
			) }
			{ count > 0 && (
				<PluginPrePublishPanel title={ title } initialOpen>
					<Details details={ open } />
				</PluginPrePublishPanel>
			) }
		</>
	);
}
