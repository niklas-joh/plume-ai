import { useState } from '@wordpress/element';
import { Notice } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import PageHeader from '../shared/PageHeader';
import Badge from '../shared/Badge';
import Screen from '../shared/Screen';
import ProviderPluginPrompt from '../shared/ProviderPluginPrompt';
import PostList from '../shared/PostList';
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

// Naming only the needed fields keeps the list request lean.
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
 * Why pictures cannot be made yet.
 *
 * @param {Object} ai `plumeData.imageProvider`.
 * @return {string} The sentence for the notice.
 */
function notReadyText( ai ) {
	if ( ai.off ) {
		return ai.off;
	}

	if ( ai.plumeOffered ) {
		return __(
			'No AI is chosen for pictures yet. Choose Plume credits or Google Gemini.',
			'plume'
		);
	}

	if ( ! ai.label ) {
		return __(
			'No AI is chosen for pictures yet. We recommend Google Gemini.',
			'plume'
		);
	}

	if ( ai.viaWordPress ) {
		return sprintf(
			/* translators: %s: AI provider name, e.g. "OpenAI". */
			__(
				'%s cannot make pictures through WordPress right now. Check its connection, or choose another AI.',
				'plume'
			),
			ai.label
		);
	}

	return sprintf(
		/* translators: %s: AI provider name, e.g. "OpenAI". */
		__(
			'%s is not set up for pictures yet. You pay the provider directly, and no Plume credits are used.',
			'plume'
		),
		ai.label
	);
}

/**
 * Root page component for the AI Images admin screen.
 *
 * Available to every tier — credit exhaustion is surfaced inline by
 * ImagesWorkArea via OutOfCreditsNotice when a generation request fails,
 * not by gating the whole screen up front.
 *
 * Images are made by the AI chosen in Settings, with the site's own key, through
 * WordPress or with Plume credits. When no AI is chosen, or the chosen
 * one is not set up, the screen says so up front, because a first-time user would
 * otherwise only find out from a failed request. On WordPress 7.0 and later it
 * also points at the Connectors screen, where a provider can be set up. A choice
 * other than Google Gemini or Plume credits is warned about.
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
	// Strict comparison: only warn when the server has said it is not ready.
	const notReady = imageProvider?.ready === false;

	return (
		<Screen header={ <PageHeader title={ __( 'Images', 'plume' ) } /> }>
			{ notReady && (
				<Notice
					status="warning"
					isDismissible={ false }
					className="plume-images-key-notice"
				>
					{ notReadyText( imageProvider ) }{ ' ' }
					{ imageProvider.others?.length > 0 &&
						sprintf(
							/* translators: %s: comma separated AI provider names. */
							__(
								'Connected in WordPress and able to make pictures: %s.',
								'plume'
							),
							imageProvider.others.join( ', ' )
						) + ' ' }
					{ settingsUrl ? (
						<a href={ settingsUrl }>
							{ __( 'Open Settings', 'plume' ) }
						</a>
					) : (
						__(
							'Ask a site administrator to set it up in Plume AI → Settings.',
							'plume'
						)
					) }
					{ imageProvider.providerPrompt?.show && (
						<>
							<br />
							<ProviderPluginPrompt
								connectorsUrl={
									imageProvider.providerPrompt.url
								}
								followUp={ __(
									'Once it is connected, make sure it is chosen as the Image Provider in Settings.',
									'plume'
								) }
							/>
						</>
					) }
				</Notice>
			) }
			{ imageProvider?.ready && ! imageProvider.recommended && (
				<Notice status="info" isDismissible={ false }>
					{ sprintf(
						/* translators: %s: AI provider name, e.g. "OpenAI". */
						__(
							'Pictures are made with %s. Other AIs may not give you the style or picture shape you choose. We recommend Google Gemini.',
							'plume'
						),
						imageProvider.label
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
				<PostList
					tabs={ IMAGES_TABS }
					WorkArea={ ImagesWorkArea }
					columns={ IMAGES_COLUMNS }
					fields={ IMAGES_FIELDS }
					preparePosts={ attachFeaturedMedia }
					initialTab="no-image"
					initialPostId={ getPostIdFromLocation() }
					afterApply={ IMAGES_AFTER_APPLY }
				/>
			</ImageLookContext.Provider>
		</Screen>
	);
}
