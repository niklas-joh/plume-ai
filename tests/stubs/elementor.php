<?php
/**
 * The few Elementor symbols Plume calls, as signatures for PHPStan only. Never loaded.
 *
 * What they do is tried against real Elementor, not against this file.
 *
 * @package Plume
 */

// phpcs:ignoreFile

namespace Elementor {

	class Plugin {

		/** @var Plugin */
		public static $instance;

		/** @var Core\Documents_Manager */
		public $documents;
	}
}

namespace Elementor\Core {

	class Documents_Manager {

		/** @return Base\Document|false */
		public function get( int $post_id, bool $from_cache = true ) {}
	}
}

namespace Elementor\Core\Base {

	class Document {

		/** @return Document */
		public function get_autosave( int $user_id = 0, bool $create = false ) {}

		/** @param array<string, mixed> $data */
		public function save( array $data ): bool {}

		public function get_post(): \WP_Post {}

		public function get_wp_preview_url(): string {}

		public function is_editable_by_current_user(): bool {}
	}
}

namespace Elementor\Core\Files\CSS {

	class Post_Preview {

		public function get_post_id(): int {}
	}
}
