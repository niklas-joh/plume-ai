<?php
/**
 * The one rule for whether a page can be made from chat.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\Core\Access;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Offering the tool, running it, showing the card and making the page all ask here.
 *
 * @since NEXT_VERSION
 */
final class PageCreation {

	public const SWITCHED_OFF = 'page_creation_off';

	public const NO_BLOCK_EDITOR = 'page_block_editor_off';

	public const TYPE_NOT_ALLOWED = 'page_type_not_allowed';

	public const NOT_PERMITTED = 'page_not_permitted';

	/**
	 * What follows "a" or "another" up to the word "page". No word that would point at a page that
	 * already exists, or at something other than a page: "a change to my page", "a post about a page".
	 *
	 * @since NEXT_VERSION
	 */
	private const PAGE_WORDS = '(?:a|an|another)\s+(?:(?!(?:to|on|in|of|from|for|with|and|the|my|our|this|that|post|article|change|edit|update)\b)[\p{L}\p{N}\'’-]+\s+){0,3}?page(?=\s*(?:$|[.,!?:;]|(?:for|about|with|that|which|where|so|on|to|called|named|titled|and)\b))';

	/**
	 * Why this person cannot make a page from chat right now, or null when they can.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id The person the page would belong to.
	 * @return string|null One of the codes of this class, or a ToolRegistry reason for a site setting.
	 */
	public static function refusal( int $user_id ): ?string {
		/**
		 * Filters whether pages can be made from chat.
		 *
		 * Return false to switch the feature off.
		 *
		 * @since NEXT_VERSION
		 * @param bool $enabled Default true.
		 */
		if ( ! \apply_filters( 'plume_page_creation_enabled', true ) ) {
			return self::SWITCHED_OFF;
		}
		// The page opens in the block editor, so it has to be there for pages.
		if ( ! \use_block_editor_for_post_type( 'page' ) ) {
			return self::NO_BLOCK_EDITOR;
		}
		if ( ! \in_array( 'page', ToolRegistry::site_post_types(), true ) ) {
			return self::TYPE_NOT_ALLOWED;
		}
		$setting = ToolPermissions::tool_refusal( true, ToolPermissions::CREATE_POST, null );
		if ( null !== $setting ) {
			return $setting;
		}

		// Pages can be written in the background, so the person is asked about here too.
		return Access::allows( $user_id ) && ToolPermissions::may_create( 'page', $user_id ) && \user_can( $user_id, 'edit_pages' )
			? null
			: self::NOT_PERMITTED;
	}

	/**
	 * Whether a message opens by plainly asking for a new page, in English.
	 *
	 * Narrow on purpose. It only saves a person a paid message when this site cannot take the page
	 * anyway; every other wording goes to the model, which is told the same thing by its tools.
	 *
	 * @since NEXT_VERSION
	 * @param string $message What the person typed.
	 * @return bool
	 */
	public static function asks_for_a_page( string $message ): bool {
		$polite = '(?:(?:hi|hello|hey)\b[,!.]?\s+)?(?:please\s+)?';
		$make   = '(?:(?:can|could|would|will)\s+you\s+(?:please\s+)?)?(?:make|create|build|design|set\s+up)\s+(?:(?:me|us)\s+)?';
		$need   = 'i\s+(?:need|want|would\s+like|[\'’]d\s+like)\s+';

		return 1 === \preg_match( '/^\s*' . $polite . '(?:' . $make . '|' . $need . ')' . self::PAGE_WORDS . '/iu', \mb_substr( $message, 0, 200 ) );
	}

	/**
	 * What a person is told when a page cannot be made.
	 *
	 * @since NEXT_VERSION
	 * @param string $code A value refusal() returned.
	 * @return string
	 */
	public static function message( string $code ): string {
		return match ( $code ) {
			self::SWITCHED_OFF => \__( 'Making pages from chat is switched off on this site.', 'plume' ),
			self::NO_BLOCK_EDITOR => \__( 'Plume makes pages for the WordPress block editor, which is switched off for pages on this site. A plugin such as Classic Editor or a page builder may be doing that.', 'plume' ),
			self::TYPE_NOT_ALLOWED => \__( 'Pages are not among the content types Plume may use on this site. An administrator can add them in Plume settings.', 'plume' ),
			ToolRegistry::UNAVAILABLE_WRITE_TOOLS_OFF => \__( 'Changes from chat are switched off in Plume settings.', 'plume' ),
			ToolRegistry::UNAVAILABLE_PERMISSION_NEVER => \__( 'Creating posts and pages from chat is set to Never in Plume settings.', 'plume' ),
			default => \__( 'Your account is not allowed to create pages.', 'plume' ),
		};
	}
}
