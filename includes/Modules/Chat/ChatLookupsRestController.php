<?php
/**
 * REST controller for the lists chat screens look things up in.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Core\RestApi;
use Plume\Providers\ManagedCatalogue;
use Plume\Providers\ModelLabels;
use Plume\Providers\WordPressAi\ModelChoice;
use Plume\Tools\ToolRegistry;

/**
 * REST controller for the provider list and the post search.
 *
 * Routes:
 *   GET /plume/v1/providers    — list available providers
 *   GET /plume/v1/search-posts — search posts
 *
 * All routes require the edit_posts capability.
 *
 * @since NEXT_VERSION
 */
class ChatLookupsRestController {

	use ChatRestAccess;

	/**
	 * Register the lookup REST routes.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function register_routes(): void {
		$can_write = RestApi::require_cap( 'edit_posts' );

		RestApi::register(
			'/providers',
			$can_write,
			[
				'methods'  => \WP_REST_Server::READABLE,
				'callback' => [ $this, 'list_providers' ],
			]
		);

		RestApi::register(
			'/search-posts',
			$can_write,
			[
				'methods'  => \WP_REST_Server::READABLE,
				'callback' => [ $this, 'search_posts' ],
				'args'     => [
					'q' => [
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);
	}

	/**
	 * Return the providers the user can chat with, with their models and availability.
	 *
	 * Managed providers the Worker does not serve are left out, and the models of a
	 * managed provider come from the Worker's allow-list. Providers with the site's own
	 * key and Ollama are always listed with their own models. While chat runs on Claude
	 * connected in WordPress, Claude lists the models that can be chosen for it.
	 *
	 * @since 1.0.0
	 * @since 2.1.0 Filtered by the Worker's managed catalogue.
	 * @since NEXT_VERSION Lists the choosable Claude models on the connected route.
	 * @param \WP_REST_Request $request Incoming REST request (unused).
	 * @return \WP_REST_Response
	 */
	public function list_providers( \WP_REST_Request $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by WP_REST_Server callback signature.
		$factory   = $this->make_provider_factory();
		$tier      = $this->current_tier();
		$connected = $factory->uses_connected_provider();
		$data      = [];
		foreach ( $factory->get_all() as $provider ) {
			$slug       = $provider->get_slug();
			$is_managed = $factory->is_managed_route( $slug, $tier );

			// A provider the managed service does not serve is hidden unless the site
			// has its own key for it (or it is Ollama); the Worker would not answer it.
			if ( $is_managed && ! ManagedCatalogue::is_enabled( $slug, $tier ) ) {
				continue;
			}

			if ( $connected && 'claude' === $slug ) {
				$models = ModelChoice::offered();
			} else {
				// Managed requests may only use the models the Worker allows; own-key
				// requests go straight to the provider and keep its full list.
				$models = $is_managed
					? ManagedCatalogue::labelled_models( $slug, $tier, $provider->get_models() )
					: $this->humanise_model_labels( $provider->get_models() );
			}

			$data[] = [
				'slug'         => $slug,
				'models'       => $models,
				'is_available' => $provider->is_available(),
			];
		}
		return rest_ensure_response( $data );
	}

	/**
	 * Replace labels that are just the raw model id with a readable name.
	 *
	 * Ollama lists each installed model under its own tag, so the dropdown would
	 * otherwise show a value such as "llama3.2:latest".
	 *
	 * @since 2.2.0
	 * @param array<string, string> $models Model id => label.
	 * @return array<string, string>
	 */
	private function humanise_model_labels( array $models ): array {
		foreach ( $models as $id => $label ) {
			if ( (string) $id === $label ) {
				$models[ $id ] = ModelLabels::for_id( (string) $id );
			}
		}
		return $models;
	}

	/**
	 * Search published posts and pages by keyword.
	 *
	 * @since 1.0.0
	 * @param \WP_REST_Request $request Incoming REST request; accepts 'q' parameter.
	 * @return \WP_REST_Response
	 */
	public function search_posts( \WP_REST_Request $request ): \WP_REST_Response {
		$q = trim( (string) $request->get_param( 'q' ) );
		// Only what chat may read, or an attached post could not be opened.
		$post_types = array_values( array_intersect( get_post_types( [ 'public' => true ], 'names' ), ToolRegistry::site_post_types() ) );
		// An empty list would make WP_Query fall back to posts.
		if ( [] === $post_types ) {
			return rest_ensure_response( [] );
		}

		$search = [
			'post_type'      => $post_types,
			's'              => $q,
			'posts_per_page' => 10,
			'orderby'        => 'relevance',
		];
		$posts  = $this->run_post_query( $search + [ 'post_status' => 'publish' ] );
		$found  = array_column( $posts, 'ID' );

		// Then what is not live yet, so a draft page can be picked too: only what this person can edit.
		$whose       = current_user_can( 'edit_others_posts' ) || current_user_can( 'edit_others_pages' ) ? [] : [ 'author' => get_current_user_id() ];
		$unpublished = $this->run_post_query(
			[
				'post_status'    => [ 'draft', 'pending', 'future', 'private' ],
				'perm'           => 'editable',
				// Some found may not be theirs to edit, so more are asked for than are listed.
				'posts_per_page' => 20,
			] + $whose + $search
		);
		$own   = array_filter( $unpublished, static fn( $post ): bool => ! in_array( $post->ID, $found, true ) && current_user_can( 'edit_post', $post->ID ) );
		$posts = array_merge( $posts, array_slice( $own, 0, 5 ) );

		$data = [];
		foreach ( $posts as $post ) {
			$type_obj   = get_post_type_object( $post->post_type );
			$type_label = $type_obj ? $type_obj->labels->singular_name : $post->post_type;
			$status     = in_array( $post->ID, $found, true ) ? null : get_post_status_object( (string) get_post_status( $post ) );
			if ( null !== $status ) {
				/* translators: 1: kind of content, for example Page. 2: its status, for example Draft. */
				$type_label = sprintf( __( '%1$s, %2$s', 'plume' ), $type_label, $status->label );
			}
			$data[] = [
				'id'         => $post->ID,
				// The screen shows it as text, so HTML codes would be read out.
				'title'      => html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES, 'UTF-8' ),
				'type'       => $post->post_type,
				'type_label' => $type_label,
				'edit_link'  => get_edit_post_link( $post->ID, 'raw' ) ?? '',
			];
		}
		return rest_ensure_response( $data );
	}

	/**
	 * Executes a WP_Query and returns the matching posts array.
	 *
	 * Extracted to allow unit tests to stub query results without instantiating
	 * WP_Query, which requires a full WordPress bootstrap.
	 *
	 * @since 1.10.0
	 * @param array $args WP_Query argument array.
	 * @return object[] Array of WP_Post objects (or compatible stubs in tests).
	 */
	protected function run_post_query( array $args ): array {
		return ( new \WP_Query( $args ) )->posts;
	}
}
