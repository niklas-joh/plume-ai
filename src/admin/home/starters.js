import { __, sprintf } from '@wordpress/i18n';
import { Pencil, TrendingUp, Search } from 'lucide-react';
import { WRITE_POST } from '../components/Chat/starterFromUrl';

/**
 * The three lists of starters on the chat home. A row fills the box and never
 * sends, and holds only things chat can do.
 *
 * `text` is what goes in the box. A row with `needsPost` asks for a post first,
 * unless one is already added; a row with `post` brings its own.
 *
 * @param {?Object} gapsData             useContentGaps() `data`, or null while unknown.
 * @param {Object}  [options]
 * @param {boolean} [options.seoEnabled] Whether SEO details are available on this site.
 * @param {boolean} [options.canDraft]   Whether the person may have a post drafted. Without it the
 *                                       rows that write a whole post are left out.
 * @param {boolean} [options.canMakePage] Whether chat may write a page here; adds that starter.
 * @param {Array}   [options.added]       Rows an add-on offers, `{list, label, text}`, or `url` in place
 *                                        of `text` for a row that opens a screen. Put at the end of their
 *                                        list.
 * @return {Array<{id: string, label: string, icon: Function, rows: Array<Object>}>} Lists in display order.
 *
 * @example
 * const [ write ] = buildStarters( null );
 * write.rows[ 0 ].label; // 'Write a post about a topic'
 */
export function buildStarters(
	gapsData,
	{
		seoEnabled = false,
		canDraft = true,
		canMakePage = false,
		added = [],
	} = {}
) {
	const gap = gapsData?.gaps?.seo_fields;
	const first =
		seoEnabled && gap?.count > 0 && gap.firstPost?.title
			? gap.firstPost
			: null;

	const seoRow = {
		id: 'seo',
		label: first
			? sprintf(
					/* translators: %s: post title. */
					__( 'Write SEO details for “%s”', 'plume' ),
					first.title
				)
			: __( 'Write SEO details for a post', 'plume' ),
		text: __(
			'Write an SEO title and meta description for this post.',
			'plume'
		),
		needsPost: true,
	};
	if ( first ) {
		// Same shape as a post chosen in the context picker.
		seoRow.post = {
			id: first.id,
			title: first.title,
			edit_link: first.editUrl,
			type: first.type,
		};
	}

	const lists = [
		{
			id: 'write',
			label: __( 'Write', 'plume' ),
			icon: Pencil,
			rows: [
				{
					id: 'topic',
					label: __( 'Write a post about a topic', 'plume' ),
					// The space is where the person types on.
					text: `${ __( 'Write a post about', 'plume' ) } `,
					starter: WRITE_POST,
				},
				{
					id: 'outline',
					label: __( 'Draft an outline', 'plume' ),
					text: `${ __( 'Draft an outline for a post about', 'plume' ) } `,
				},
				{
					id: 'notes',
					label: __( 'Turn my notes into a post', 'plume' ),
					text: `${ __( 'Turn these notes into a post:', 'plume' ) }\n`,
					starter: WRITE_POST,
				},
				{
					id: 'page',
					label: __( 'Create a page', 'plume' ),
					text: `${ __( 'Create a page about', 'plume' ) } `,
					page: true,
				},
				{
					id: 'change-page',
					label: __( 'Change a page', 'plume' ),
					text: `${ __( 'Change my page called', 'plume' ) } `,
					page: true,
				},
			].filter(
				( row ) =>
					( canDraft || ! row.starter ) &&
					( canMakePage || ! row.page )
			),
		},
		{
			id: 'improve',
			label: __( 'Improve', 'plume' ),
			icon: TrendingUp,
			rows: [
				{
					id: 'readability',
					label: __( 'Make a post easier to read', 'plume' ),
					text: __( 'Make this post easier to read.', 'plume' ),
					needsPost: true,
				},
				{
					id: 'shorten',
					label: __( 'Shorten a post', 'plume' ),
					text: __( 'Shorten this post.', 'plume' ),
					needsPost: true,
				},
				{
					id: 'refresh',
					label: __( 'Refresh an older post', 'plume' ),
					text: __(
						'Refresh this post. Update anything out of date and keep its voice.',
						'plume'
					),
					needsPost: true,
				},
			],
		},
		{
			id: 'check',
			label: __( 'Check', 'plume' ),
			icon: Search,
			rows: [
				seoRow,
				{
					id: 'clarity',
					label: __( 'Check a post for clarity', 'plume' ),
					text: __( 'Check this post for clarity.', 'plume' ),
					needsPost: true,
				},
				{
					id: 'summarise',
					label: __( 'Summarise a post', 'plume' ),
					text: __(
						'Summarise this post in 2 or 3 sentences.',
						'plume'
					),
					needsPost: true,
				},
			],
		},
	];

	return lists.map( ( list ) => ( {
		...list,
		rows: [
			...list.rows,
			...added
				.filter( ( row ) => row.list === list.id )
				.map( ( { label, text, url }, index ) => ( {
					id: `added-${ list.id }-${ index }`,
					label,
					...( url ? { url } : { text } ),
				} ) ),
		],
	} ) );
}
