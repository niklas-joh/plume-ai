<?php
/**
 * Wires the extra page layouts into Plume AI.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Pages;

use Plume\Extension\Api;
use Plume\Extension\Hooks;
use Plume\Pro\Skills\PlanMyWeek;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gives pages the extra layouts when they are written, while the licence is paid for.
 *
 * Drawing them does not ask about the licence: a page already made with one has to be drawn
 * the same way, for example when its design is changed.
 *
 * @since NEXT_VERSION
 */
final class PageLayouts {

	/**
	 * Capabilities the layouts need from Plume AI. Never a reason for Plume Pro not to start.
	 *
	 * @since NEXT_VERSION
	 */
	public const REQUIRED_CAPABILITIES = [ 'pages.layouts' ];

	/**
	 * Register the hooks, when this Plume AI offers them.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register(): void {
		if ( ! Api::supports( 'pages.layouts' ) ) {
			return;
		}
		add_filter( Hooks::PAGE_LAYOUT, [ Layouts::class, 'draw' ], 10, 4 );
		add_filter( Hooks::PAGE_LAYOUT_CHOICE, [ self::class, 'choose' ], 10, 2 );
	}

	/**
	 * Choose layouts for a page that has been written.
	 *
	 * @since NEXT_VERSION
	 * @param mixed  $sections The page's sections.
	 * @param string $title    Page title.
	 * @return mixed
	 */
	public static function choose( mixed $sections, string $title ): mixed {
		/**
		 * Turn the extra page layouts off for pages written from now on.
		 *
		 * @since NEXT_VERSION
		 * @param bool $enabled True by default.
		 */
		if ( ! apply_filters( 'plume_pro_page_layouts_enabled', true ) || ! PlanMyWeek::has_licence() ) {
			return $sections;
		}

		return LayoutPicker::choose( $sections, $title );
	}
}
