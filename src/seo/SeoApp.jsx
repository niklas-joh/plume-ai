import { __ } from '@wordpress/i18n';
import PageHeader from '../shared/PageHeader';
import Screen from '../shared/Screen';
import PostList from '../shared/PostList';
import ProHint from '../shared/ProHint';
import { FLOW_SCREENS, getPostIdFromLocation } from '../shared/flowLinks';
import SeoBadge, { getSeoStatus } from './SeoBadge';
import SeoWorkArea from './SeoWorkArea';

const SEO_TABS = [
	{ id: 'all', label: __( 'All', 'plume' ), filter: () => true },
	{
		id: 'missing',
		label: __( 'Missing', 'plume' ),
		filter: ( p ) => getSeoStatus( p ) === 'missing',
	},
	{
		id: 'partial',
		label: __( 'Partial', 'plume' ),
		filter: ( p ) => getSeoStatus( p ) === 'partial',
	},
	{
		id: 'complete',
		label: __( 'Complete', 'plume' ),
		filter: ( p ) => getSeoStatus( p ) === 'complete',
	},
];

/**
 * Query arg that opens the list on one tab, e.g. `filter=missing` (the
 * "Find posts with no SEO fields" command builds it in CommandPalette::data()).
 */
export const SEO_FILTER_PARAM = 'filter';

/**
 * Tab a link asks the SEO screen to open on.
 *
 * @param {string} [search] Query string; defaults to the current location's.
 * @return {string} A SEO_TABS id; the first tab's when the arg is absent or unknown.
 */
export function getSeoTabFromLocation( search = window.location.search ) {
	const id = new URLSearchParams( search ).get( SEO_FILTER_PARAM );
	return SEO_TABS.some( ( tab ) => tab.id === id ) ? id : SEO_TABS[ 0 ].id;
}

const SEO_COLUMNS = [
	{
		label: __( 'SEO Status', 'plume' ),
		render: ( post ) => <SeoBadge status={ getSeoStatus( post ) } />,
	},
];

// Naming only the needed field keeps the list request lean.
const SEO_FIELDS = [ 'plume_seo_status' ];

// "Next post that needs this" means SEO that is still missing or partial.
const SEO_AFTER_APPLY = {
	message: __( 'SEO fields applied.', 'plume' ),
	needsWork: ( p ) => getSeoStatus( p ) !== 'complete',
	related: {
		screen: FLOW_SCREENS.IMAGES,
		label: __( 'Create featured image', 'plume' ),
	},
};

/**
 * One line about Plume Pro's site check, over the Missing tab while it holds a
 * published page. The server leaves the address out for anyone who is not to
 * see it.
 *
 * @param {Object} list
 * @param {string} list.tab   Id of the filter in view.
 * @param {Array}  list.posts Every post and page listed.
 * @return {?ReactElement} The line, or nothing.
 */
function siteCheckLine( { tab, posts } ) {
	const url = window.plumeData?.siteCheckHint;
	const hasPage =
		tab === 'missing' &&
		posts.some(
			( p ) =>
				p.type === 'page' &&
				p.status === 'publish' &&
				getSeoStatus( p ) === 'missing'
		);

	if ( ! url || ! hasPage ) {
		return null;
	}

	return (
		<ProHint
			url={ url }
			text={ __(
				'Plume Pro looks every month for pages without a search description, and for dead links.',
				'plume'
			) }
			placement="seo_site_check"
			closePath="/plume/v1/seo/site-check-hint"
			screen="seo"
		/>
	);
}

/**
 * Root page component for the AI SEO admin screen.
 *
 * Available to every tier — credit exhaustion is surfaced inline by
 * SeoWorkArea via OutOfCreditsNotice when a generation request fails, not
 * by gating the whole screen up front.
 *
 * @return {ReactElement}
 */
export default function SeoApp() {
	return (
		<Screen header={ <PageHeader title={ __( 'SEO', 'plume' ) } /> }>
			<PostList
				tabs={ SEO_TABS }
				WorkArea={ SeoWorkArea }
				columns={ SEO_COLUMNS }
				fields={ SEO_FIELDS }
				initialPostId={ getPostIdFromLocation() }
				initialTab={ getSeoTabFromLocation() }
				afterApply={ SEO_AFTER_APPLY }
				notice={ siteCheckLine }
			/>
		</Screen>
	);
}
