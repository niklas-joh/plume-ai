<?php
/**
 * What a site is told, and what it can no longer add, while own keys and Ollama are ending.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Core;

use Plume\Admin\LicencePanel;
use Plume\Providers\ProviderFactory;
use Plume\Settings\ProviderSettings;
use Plume\Tiers\TierManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keys saved in Plume and Ollama stop working in a later version. Until then saved ones keep
 * working, the site is told, and no new Claude key or Ollama address is taken where WordPress
 * can connect Claude itself.
 *
 * Reads options only, so nothing leaves the site.
 *
 * @since 2.7.0
 */
final class OwnKeyEnding {

	/**
	 * The version that stops using them. Every text reads it from here.
	 *
	 * @since 2.7.0
	 */
	public const VERSION = '3.0';

	/**
	 * The month that version is planned to go out at the end of, as `YYYY-MM`. The notices read
	 * it from here. Both readme files name the month too and must change with it.
	 *
	 * @since NEXT_VERSION
	 */
	public const PLANNED_MONTH = '2027-01';

	/**
	 * The WordPress version that version needs.
	 *
	 * @since 2.7.0
	 */
	public const MINIMUM_WP = '7.0';

	/**
	 * Option that turns the notice and the refusal off on one site when it holds `off`.
	 *
	 * The rule that asks a site to choose when its key goes (Connection::must_choose()) has no
	 * such switch: without it text could go where nobody chose.
	 *
	 * @since 2.7.0
	 */
	public const OPTION = 'plume_own_key_ending';

	/**
	 * User meta holding the kind of notice an administrator dismissed, with the month it named.
	 *
	 * @since 2.7.0
	 * @since NEXT_VERSION The month is part of the value.
	 */
	public const DISMISSED_META = 'plume_own_key_notice';

	/**
	 * Whether this WordPress is too old for the version that drops own keys.
	 *
	 * @since 2.7.0
	 * @return bool
	 */
	public static function on_old_wordpress(): bool {
		return ! is_wp_version_compatible( self::MINIMUM_WP );
	}

	/**
	 * Whether this site is past the point of adding a Claude key or Ollama: it can connect
	 * Claude through WordPress instead, and nobody has switched the change off.
	 *
	 * @since 2.7.0
	 * @return bool
	 */
	public static function closes_new_keys(): bool {
		return ! self::is_off() && ! self::on_old_wordpress() && self::connectors_available();
	}

	/**
	 * Whether a Claude key or an Ollama address may be saved.
	 *
	 * One that is already there can always be replaced. One that went while the site wrote
	 * with it can be put back while the site waits for a choice.
	 *
	 * @since 2.7.0
	 * @param string $slug 'claude' or 'ollama'.
	 * @return bool
	 */
	public static function accepts( string $slug ): bool {
		if ( ! self::closes_new_keys() ) {
			return true;
		}

		if ( Connection::must_choose() && Connection::own_writer_slug() === $slug ) {
			return true;
		}

		if ( 'ollama' === $slug ) {
			return self::has_ollama();
		}

		return '' !== ( new ProviderSettings() )->key_source( $slug );
	}

	/**
	 * What the links shown when credits run low need: whether the way out is Claude through
	 * WordPress rather than a key of one's own, and the version to name on an old WordPress.
	 *
	 * Booleans and version numbers only, so editors may see it.
	 *
	 * @since 2.7.0
	 * @return array{useConnector: bool, needsUpdate: string} `needsUpdate` is the sentence to
	 *         show on an old WordPress, else ''.
	 */
	public static function for_credit_actions(): array {
		return [
			'useConnector' => self::closes_new_keys(),
			'needsUpdate'  => ! self::is_off() && self::on_old_wordpress()
				? sprintf(
					/* translators: 1: Plume version, e.g. "3.0". 2: WordPress version, e.g. "7.0". 3: month and year, e.g. "January 2027". */
					__( 'Version %1$s, which is still to come and planned for the end of %3$s, will need WordPress %2$s.', 'plume' ),
					self::VERSION,
					self::MINIMUM_WP,
					self::planned_month()
				)
				: '',
		];
	}

	/**
	 * Which notice this site gets, or '' for none.
	 *
	 * The value is stored, with the planned month, when an administrator dismisses the
	 * notice, so a site whose situation or date changes is told again.
	 *
	 * @since 2.7.0
	 * @return string
	 */
	public static function notice_kind(): string {
		if ( self::is_off() ) {
			return '';
		}

		$writer = Connection::writes_own_route() ? ProviderFactory::default_slug() : '';
		$writer = in_array( $writer, Connection::OWN_ROUTE_PROVIDERS, true ) ? $writer : '';

		if ( self::on_old_wordpress() ) {
			return '' === $writer ? 'old-wp' : $writer . '-old-wp';
		}

		// A site waiting for a choice writes with nothing, and is already being asked.
		if ( '' === $writer ) {
			return '';
		}

		$kind = $writer;
		if ( 'claude' === $writer && self::connectors_available() && 'env' === ( new ProviderSettings() )->key_source( 'claude' ) ) {
			$kind .= '-server';
		}
		return LicencePanel::pro_is_active() ? $kind . '-pro' : $kind;
	}

	/**
	 * The words of a notice.
	 *
	 * @since 2.7.0
	 * @param string $kind A value of notice_kind().
	 * @return string Translated text, or '' for no notice.
	 */
	public static function notice_text( string $kind ): string {
		switch ( $kind ) {
			case '':
				return '';
			case 'old-wp':
				return sprintf(
					/* translators: 1: Plume version, e.g. "3.0". 2: WordPress version, e.g. "7.0". 3: month and year, e.g. "January 2027". */
					__( 'This version keeps working. Version %1$s, which is still to come and planned for the end of %3$s, will need WordPress %2$s.', 'plume' ),
					self::VERSION,
					self::MINIMUM_WP,
					self::planned_month()
				);
			case 'claude-old-wp':
				return sprintf(
					/* translators: 1: Plume version, e.g. "3.0". 2: WordPress version, e.g. "7.0". 3: month and year, e.g. "January 2027". */
					__( 'Claude keys saved in Plume keep working in this version. Version %1$s, which is still to come and planned for the end of %3$s, stops using them and needs WordPress %2$s. Update WordPress before then to keep getting Plume updates.', 'plume' ),
					self::VERSION,
					self::MINIMUM_WP,
					self::planned_month()
				);
			case 'ollama-old-wp':
				return sprintf(
					/* translators: 1: Plume version, e.g. "3.0". 2: WordPress version, e.g. "7.0". 3: month and year, e.g. "January 2027". */
					__( 'Ollama keeps working in this version. Version %1$s, which is still to come and planned for the end of %3$s, stops connecting to it and needs WordPress %2$s. Update WordPress before then to keep getting Plume updates.', 'plume' ),
					self::VERSION,
					self::MINIMUM_WP,
					self::planned_month()
				);
		}

		$parts = str_starts_with( $kind, 'ollama' )
			? [ self::ending_sentence( 'ollama' ), __( 'Choose a new connection in Settings.', 'plume' ) ]
			: self::claude_parts( str_contains( $kind, '-server' ) );

		if ( str_ends_with( $kind, '-pro' ) ) {
			$parts[] = __( 'If you have not chosen by then, Plan my week pauses until you do.', 'plume' );
		}

		return implode( ' ', $parts );
	}

	/**
	 * Whether a notice leaves something to choose in Settings.
	 *
	 * @since 2.7.0
	 * @param string $kind A value of notice_kind().
	 * @return bool
	 */
	public static function has_choice( string $kind ): bool {
		return '' !== $kind && ! str_ends_with( $kind, 'old-wp' );
	}

	/**
	 * The notice for the current administrator, unless they dismissed this one for this month.
	 *
	 * @since 2.7.0
	 * @return array{kind: string, message: string, choose: bool}|null
	 */
	public static function notice_for_current_user(): ?array {
		if ( ! current_user_can( 'manage_options' ) ) {
			return null;
		}

		$kind = self::notice_kind();
		if ( '' === $kind || get_user_meta( get_current_user_id(), self::DISMISSED_META, true ) === self::dismissal( $kind ) ) {
			return null;
		}

		return [
			'kind'    => $kind,
			'message' => self::notice_text( $kind ),
			'choose'  => self::has_choice( $kind ),
		];
	}

	/**
	 * Remember that the current administrator dismissed a notice.
	 *
	 * @since 2.7.0
	 * @param string $kind The kind that was on screen.
	 * @return void
	 */
	public static function dismiss( string $kind ): void {
		update_user_meta( get_current_user_id(), self::DISMISSED_META, self::dismissal( $kind ) );
	}

	/**
	 * The line Settings shows beside a saved Claude key or Ollama address. Empty where there
	 * is none. It cannot be dismissed, and also covers a key that writes nothing.
	 *
	 * @since 2.7.0
	 * @param string $slug 'claude' or 'ollama'.
	 * @return string
	 */
	public static function settings_line( string $slug ): string {
		// The server line names how the key is set, which is for administrators only.
		if ( self::is_off() || ! current_user_can( 'manage_options' ) ) {
			return '';
		}

		$saved = 'ollama' === $slug
			? Connection::has_ollama_address() && self::has_ollama()
			: '' !== ( new ProviderSettings() )->key_source( $slug );
		if ( ! $saved ) {
			return '';
		}

		$kind = self::notice_kind();
		if ( str_starts_with( $kind, $slug ) ) {
			return self::notice_text( $kind );
		}

		return self::ending_sentence( $slug );
	}

	/**
	 * What a dismissal stores: a later date for the same situation is shown again.
	 *
	 * @param string $kind A value of notice_kind().
	 * @return string
	 */
	private static function dismissal( string $kind ): string {
		return sanitize_key( $kind . '_' . self::PLANNED_MONTH );
	}

	/**
	 * The planned month and year in the reader's language.
	 *
	 * @return string
	 */
	private static function planned_month(): string {
		// Mid-month, so that no site time zone moves it into another month.
		/* translators: PHP date format for a month and year, see https://www.php.net/date */
		return (string) wp_date( __( 'F Y', 'plume' ), strtotime( self::PLANNED_MONTH . '-15 UTC' ) );
	}

	/**
	 * The sentence saying that one connection works now and stops in version 3.0.
	 *
	 * @param string $slug 'claude' or 'ollama'.
	 * @return string
	 */
	private static function ending_sentence( string $slug ): string {
		return 'ollama' === $slug
			/* translators: 1: Plume version, e.g. "3.0". 2: month and year, e.g. "January 2027". */
			? sprintf( __( 'Ollama keeps working in this version, and stops only in version %1$s, which is still to come and planned for the end of %2$s.', 'plume' ), self::VERSION, self::planned_month() )
			/* translators: 1: Plume version, e.g. "3.0". 2: month and year, e.g. "January 2027". */
			: sprintf( __( 'Claude keys saved in Plume keep working in this version, and stop only in version %1$s, which is still to come and planned for the end of %2$s.', 'plume' ), self::VERSION, self::planned_month() );
	}

	/**
	 * The sentences for a site that writes with its own Claude key.
	 *
	 * @param bool $on_server Whether the key is set on the server.
	 * @return string[]
	 */
	private static function claude_parts( bool $on_server ): array {
		$parts = [ self::ending_sentence( 'claude' ) ];

		// The Worker refuses this plan on Plume credits, and without Connectors only they are left.
		$credits   = 'pro_byok' !== TierManager::get_user_tier();
		$connector = self::connectors_available();
		if ( $connector && $credits ) {
			$parts[] = __( 'Connect Claude in WordPress (recommended) or use Plume credits.', 'plume' );
		} elseif ( $connector ) {
			$parts[] = __( 'Connect Claude in WordPress.', 'plume' );
		} elseif ( $credits ) {
			$parts[] = __( 'Use Plume credits.', 'plume' );
		}

		if ( $on_server ) {
			$parts[] = sprintf(
				/* translators: %s: Plume version, e.g. "3.0". */
				__( 'To use the same key through WordPress, add it on the server as ANTHROPIC_API_KEY too, and keep CLAUDE_API_KEY until version %s.', 'plume' ),
				self::VERSION
			);
		}

		return $parts;
	}

	/**
	 * Whether the site already has Ollama: an address saved, or Ollama in use or set aside with
	 * its default address, which is never saved.
	 *
	 * @return bool
	 */
	private static function has_ollama(): bool {
		return '' !== (string) get_option( 'plume_ollama_url', '' )
			|| 'ollama' === ProviderFactory::default_slug()
			|| 'ollama' === Connection::unused_key();
	}

	/**
	 * Whether the site has switched the notice and the refusal off.
	 *
	 * @return bool
	 */
	private static function is_off(): bool {
		return 'off' === get_option( self::OPTION, '' );
	}

	/**
	 * Whether this site can connect Claude through WordPress.
	 *
	 * @return bool
	 */
	private static function connectors_available(): bool {
		return ( new ProviderFactory( new ProviderSettings() ) )->ai_client_present() && ! defined( 'PLUME_FORCE_LOCAL_KEY_STORAGE' );
	}
}
