<?php
/**
 * The actions Plume's home screen offers, grouped by category.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Core\ModuleRegistry;

/**
 * Resolves which home screen actions the current user can see.
 *
 * The list is built in, and static, because every action today is a link to a
 * Plume screen. `resolve()` takes the definitions as an argument so a skills
 * catalogue can feed the same records later. An action the user could never
 * use is left out, as the admin menu leaves out a screen the user cannot open.
 * Hiding is not authorisation: each target screen still checks its own capability.
 * The visibility rule is repeated in AdminMenu::register(), AdminMenu::flow_urls()
 * and CommandPalette::data(); HomeActionsTest keeps this copy in step with the menu.
 *
 * @since 2.4.0
 */
final class HomeActions {

	/**
	 * Category ids, in display order.
	 *
	 * @since 2.4.0
	 * @var string[]
	 */
	public const CATEGORY_IDS = [ 'content', 'pages-and-site', 'comments', 'products', 'images', 'insights' ];

	/**
	 * Display text of every category.
	 *
	 * A category with no visible action is never sent, so defining one early costs nothing.
	 *
	 * @since 2.4.0
	 * @return array<string, array{id: string, title: string, description: string}> Category id => record.
	 */
	public static function categories(): array {
		$text = [
			'content'        => [ __( 'Content', 'plume' ), __( 'Write, improve and get found.', 'plume' ) ],
			'pages-and-site' => [ __( 'Pages and site', 'plume' ), __( 'Keep pages and plugins in shape.', 'plume' ) ],
			'comments'       => [ __( 'Comments', 'plume' ), __( 'Keep conversations moving.', 'plume' ) ],
			'products'       => [ __( 'Products', 'plume' ), __( 'Keep your shop listings in shape.', 'plume' ) ],
			'images'         => [ __( 'Images', 'plume' ), __( 'Create pictures for your posts.', 'plume' ) ],
			'insights'       => [ __( 'Insights', 'plume' ), __( 'Know what is working and what is changing.', 'plume' ) ],
		];

		$categories = [];
		foreach ( self::CATEGORY_IDS as $id ) {
			$categories[ $id ] = [
				'id'          => $id,
				'title'       => $text[ $id ][0],
				'description' => $text[ $id ][1],
			];
		}
		return $categories;
	}

	/**
	 * The built in action definitions, before visibility is resolved.
	 *
	 * `path` is relative to the admin URL, `capability` defaults to `edit_posts`
	 * and `module` to none. `step` is the click tracking label, one of the existing
	 * `next_step_click` steps: a new value would be a Worker schema change.
	 *
	 * @since 2.4.0
	 * @return array<int, array<string, string>> Definitions, in display order.
	 */
	public static function definitions(): array {
		return [
			[
				'id'          => 'write-post',
				'category'    => 'content',
				'title'       => __( 'Write a new post', 'plume' ),
				'description' => __( 'Describe it and get a full draft to review.', 'plume' ),
				'path'        => 'admin.php?page=plume-generator',
				'module'      => 'generator',
				'icon'        => 'pen-line',
				'step'        => 'generator',
			],
			[
				'id'          => 'plan-calendar',
				'category'    => 'content',
				'title'       => __( 'Plan posts on the calendar', 'plume' ),
				'description' => __( 'See what is scheduled and place your drafts.', 'plume' ),
				'path'        => 'admin.php?page=plume-calendar',
				'icon'        => 'calendar-days',
				// The event schema has no calendar step, and a new value would be a Worker schema change.
				'step'        => 'generic',
			],
			[
				'id'          => 'rewrite-post',
				'category'    => 'content',
				'title'       => __( 'Rewrite an existing post', 'plume' ),
				'description' => __( 'Open a post in the editor and improve it with the AI sidebar.', 'plume' ),
				'path'        => 'edit.php',
				// The editor sidebar this opens loads only with the chat module.
				'module'      => 'chat',
				'icon'        => 'refresh-cw',
				'step'        => 'open_editor',
			],
			[
				'id'          => 'fill-seo-fields',
				'category'    => 'content',
				'title'       => __( 'Fill in missing SEO fields', 'plume' ),
				'description' => __( 'Write a search title and description for posts that lack one.', 'plume' ),
				'path'        => 'admin.php?page=plume-seo&filter=missing',
				'module'      => 'seo',
				'icon'        => 'search',
				'step'        => 'seo',
			],
			[
				'id'          => 'review-seo',
				'category'    => 'content',
				'title'       => __( 'Review SEO across all posts', 'plume' ),
				'description' => __( 'See every post and how it will look in search.', 'plume' ),
				'path'        => 'admin.php?page=plume-seo',
				'module'      => 'seo',
				'icon'        => 'list-checks',
				'step'        => 'seo_list',
			],
			[
				'id'          => 'create-image',
				'category'    => 'images',
				'title'       => __( 'Create an image', 'plume' ),
				'description' => __( 'Make a featured image from a short prompt.', 'plume' ),
				'path'        => 'admin.php?page=plume-images',
				'module'      => 'images',
				'icon'        => 'image-plus',
				'step'        => 'images',
			],
		];
	}

	/**
	 * The actions the current user can see, in definition order.
	 *
	 * A definition is dropped when it has no id, title or path, names an unknown
	 * category, needs a capability the user lacks, or needs a module that is off.
	 *
	 * @since 2.4.0
	 * @param array<int, array<string, string>>|null $definitions Definitions to resolve; the built in list when null.
	 * @return array<int, array{id: string, category: string, title: string, description: string, url: string, icon: string, step: string}> Records for the screen.
	 */
	public static function resolve( ?array $definitions = null ): array {
		$modules = new ModuleRegistry();
		$actions = [];

		foreach ( $definitions ?? self::definitions() as $definition ) {
			$id    = $definition['id'] ?? '';
			$title = $definition['title'] ?? '';
			$path  = $definition['path'] ?? '';
			if ( '' === $id || '' === $title || '' === $path || ! in_array( $definition['category'] ?? '', self::CATEGORY_IDS, true ) ) {
				continue;
			}
			if ( ! current_user_can( $definition['capability'] ?? 'edit_posts' ) ) {
				continue;
			}
			$module = $definition['module'] ?? '';
			if ( '' !== $module && ! $modules->is_enabled( $module ) ) {
				continue;
			}

			$actions[] = [
				'id'          => $id,
				'category'    => $definition['category'],
				'title'       => $title,
				'description' => $definition['description'] ?? '',
				// esc_url_raw(), not esc_url(): wp_localize_script() decodes only top level strings.
				'url'         => esc_url_raw( admin_url( $path ) ),
				'icon'        => $definition['icon'] ?? '',
				'step'        => $definition['step'] ?? 'generic',
			];
		}

		return $actions;
	}

	/**
	 * Data for the dashboard: visible actions and the categories that have one.
	 *
	 * @since 2.4.0
	 * @param array<int, array<string, string>>|null $definitions Definitions to resolve; the built in list when null.
	 * @return array{categories: array<int, array{id: string, title: string, description: string}>, actions: array<int, array<string, string>>} Localised payload.
	 */
	public static function payload( ?array $definitions = null ): array {
		$actions = self::resolve( $definitions );
		$used    = array_unique( array_column( $actions, 'category' ) );

		$categories = [];
		foreach ( self::categories() as $id => $category ) {
			if ( in_array( $id, $used, true ) ) {
				$categories[] = $category;
			}
		}

		return [
			'categories' => $categories,
			'actions'    => $actions,
		];
	}
}
