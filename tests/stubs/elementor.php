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

	class Utils {

		public static function generate_random_string(): string {}
	}

	class Plugin {

		/** @var Plugin */
		public static $instance;

		/** @var Core\Documents_Manager */
		public $documents;

		/** @var Frontend */
		public $frontend;
	}

	class Frontend {

		public function register_styles(): void {}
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

namespace Elementor\Modules\AtomicWidgets\ImportExport\Modifiers {

	class Styles_Ids_Modifier {

		public static function make(): self {}

		/**
		 * @param array<string, mixed> $element
		 * @return array<string, mixed>
		 */
		public function run( array $element ): array {}
	}
}

namespace Elementor\Core\Files\CSS {

	class Post_Preview {

		public function get_post_id(): int {}
	}
}
