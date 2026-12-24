<?php
/**
 * Data the SEO and Images screens need to draw their post list.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Core\OwnKeyEnding;
use Plume\Tiers\CreditStatus;

/**
 * The `plumeData` both list screens share.
 *
 * The server says which content types to ask for, because WordPress refuses the
 * whole list of a type the person cannot edit: asking an Author's browser for
 * pages answers with an error, not with an empty list.
 *
 * @since NEXT_VERSION
 */
final class ScreenData {

	/** Content types the list screens cover, in the order they are asked for. */
	private const LIST_TYPES = [ 'post', 'page' ];

	/**
	 * Data for a screen that lists the current user's content.
	 *
	 * `listTypes` is nested so it survives wp_localize_script(), which casts
	 * top-level scalars to strings.
	 *
	 * @since NEXT_VERSION
	 * @return array{adminUrl: string, websiteUrl: string, settingsUrl: string, creditStatus: array<string, mixed>|null, ownKeyEnding: array{useConnector: bool, needsUpdate: string}, flowUrls: array<string, string>, writeUrl: string, listTypes: string[]}
	 */
	public static function for_lists(): array {
		$write_url = ChatPage::write_url();

		return [
			'adminUrl'     => esc_url_raw( admin_url() ),
			'websiteUrl'   => PLUME_WEBSITE_URL,
			'settingsUrl'  => AdminMenu::settings_url(),
			'creditStatus' => CreditStatus::for_user(),
			'ownKeyEnding' => OwnKeyEnding::for_credit_actions(),
			'flowUrls'     => AdminMenu::flow_urls(),
			// Where "Write a post" leads: the chat starter, or a blank post without chat.
			'writeUrl'     => '' !== $write_url ? $write_url : esc_url_raw( admin_url( 'post-new.php' ) ),
			'listTypes'    => self::list_types(),
		];
	}

	/**
	 * REST bases of the content types the current user can edit.
	 *
	 * @return string[] For example `[ 'posts', 'pages' ]`.
	 */
	private static function list_types(): array {
		$types = [];

		foreach ( self::LIST_TYPES as $name ) {
			$type = get_post_type_object( $name );
			if ( null !== $type && current_user_can( $type->cap->edit_posts ) ) {
				$types[] = is_string( $type->rest_base ) && '' !== $type->rest_base ? $type->rest_base : $type->name;
			}
		}

		return $types;
	}
}
