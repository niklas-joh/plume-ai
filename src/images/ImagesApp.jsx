import { useState } from '@wordpress/element';
import { Notice } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import PageHeader from '../shared/PageHeader';
import Badge from '../shared/Badge';
import Screen from '../shared/Screen';
import ProviderPluginPrompt from '../shared/ProviderPluginPrompt';
import PostListTable from '../shared/PostListTable';
import { FLOW_SCREENS, getPostIdFromLocation } from '../shared/flowLinks';
import ImagesBadge from './ImagesBadge';
import attachFeaturedMedia from './attachFeaturedMedia';
import ImagesWorkArea from './ImagesWorkArea';
import LookStrip from './LookStrip';
import { ImageLookContext } from './lookContext';

const IMAGES_TABS = [
	{ id: 'all', label: __( 'All', 'plume' ), filter: () => true },
	{
		id: 'no-image',
		label: __( 'No image', 'plume' ),
		filter: ( p ) => ! p.featured_media,
	},
	{
		id: 'has-image',
		label: __( 'Has image', 'plume' ),
		filter: ( p ) => !! p.featured_media,
	},
];

// Read by the tabs, the thumbnail, the alt text note and the work area.
const IMAGES_FIELDS = [ 'featured_media', 'plume_has_alt_brief' ];

// The thumbnail sits beside the title in a card; the alt text note joins the status line.
const IMAGES_COLUMNS = [
	{
		label: __( 'Image', 'plume' ),
		slot: 'thumb',
		render: ( post ) => <ImagesBadge post={ post } />,
	},
	{
		label: __( 'Alt text', 'plume' ),
		slot: 'meta',
		render: ( post ) =>
			post.plume_has_alt_brief && ! post.featured_media ? (
				<Badge variant="partial">
					{ __( 'Alt text ready', 'plume' ) }
				</Badge>
			) : null,
	},
];

// "Next post that needs this" means a post without a featured image.
const IMAGES_AFTER_APPLY = {
	message: __( 'Featured image set.', 'plume' ),
	needsWork: ( p ) => ! p.featured_media,
	related: {
		screen: FLOW_SCREENS.SEO,
		label: __( 'Write SEO fields', 'plume' ),
	},
};

/**
 * Root page component for the AI Images admin screen.
 *
 * Available to every tier — credit exhaustion is surfaced inline by
 * ImagesWorkArea via OutOfCreditsNotice when a generation request fails,
 * not by gating the whole screen up front.
 *
 * Images are generated with the site's own OpenAI or Gemini key, or with the AI
 * provider connected in WordPress, never through the managed service. When the
 * key is missing the screen says so up front, because a first-time user would
 * otherwise only find out from a failed request. On WordPress 7.0 and later it
 * also points at the Connectors screen, where a provider can be set up instead.
 *
 * The site Look is held here and shared through ImageLookContext, so an open
 * work area names the current Look without being remounted when it changes.
 *
 * @return {ReactElement}
 */
export default function ImagesApp() {
	const {
		imageProvider,
		settingsUrl = '',
		imageLook,
	} = window.plumeData ?? {};
	const [ look, setLook ] = useState(
		imageLook?.look ?? { preset: '', use_palette: true }
	);
	const presets = imageLook?.presets ?? [];
	// Strict comparison: only warn when the server has said the key is missing.
	const keyMissing = imageProvider?.hasKey === false;

	return (
		<Screen
			header={
				<PageHeader
					title={ __( 'Images', 'plume' ) }
					description={ __(
						"Give every post a featured image in your site's own style.",
						'plume'
					) }
				/>
			}
		>
			{ keyMissing && (
				<Notice
					status="warning"
					isDismissible={ false }
					className="plume-images-key-notice"
				>
					{ sprintf(
						/* translators: %s: AI provider name, e.g. "OpenAI". */
						__(
							'AI images use your own API key, and no %s key has been added yet. Adding one is free; you pay the provider directly.',
							'plume'
						),
						imageProvider.label
					) }{ ' ' }
					{ settingsUrl ? (
						<a href={ settingsUrl }>
							{ __( 'Add a key in Settings', 'plume' ) }
						</a>
					) : (
						__(
							'Ask a site administrator to add one in Plume AI → Settings.',
							'plume'
						)
					) }
					{ imageProvider?.providerPrompt?.show && (
						<>
							<br />
							<ProviderPluginPrompt
								connectorsUrl={
									imageProvider.providerPrompt.url
								}
								followUp={ __(
									'Once it is connected, make sure Automatic is chosen as the Image Provider in Settings.',
									'plume'
								) }
							/>
						</>
					) }
				</Notice>
			) }
			<ImageLookContext.Provider value={ { look, presets } }>
				{ imageLook && (
					<LookStrip
						look={ look }
						presets={ presets }
						palette={ imageLook.palette ?? [] }
						canChange={ !! imageLook.canChange }
						onChange={ setLook }
					/>
				) }
				<PostListTable
					tabs={ IMAGES_TABS }
					WorkArea={ ImagesWorkArea }
					columns={ IMAGES_COLUMNS }
					fields={ IMAGES_FIELDS }
					preparePosts={ attachFeaturedMedia }
					layout="cards"
					initialTab="no-image"
					initialPostId={ getPostIdFromLocation() }
					afterApply={ IMAGES_AFTER_APPLY }
				/>
			</ImageLookContext.Provider>
		</Screen>
	);
}
