<?php
/**
 * Short-lived store for generated images the user has not chosen yet.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Modules\Images;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Providers\GeneratedImage;

/**
 * Keeps generated images out of the media library until one is chosen.
 *
 * Each draft is a file in uploads/plume-drafts/ under a random 32-character name,
 * plus a transient holding its owner, post and prompt. Only promote() puts an
 * image into the media library. Drafts are reachable by URL like any upload; the
 * random name, the missing directory listing and the daily purge keep that
 * exposure no wider than a published media file's.
 *
 * @since 2.4.0
 */
final class ImageDrafts {

	/**
	 * Daily cron hook that deletes drafts older than a day.
	 *
	 * @since 2.4.0
	 */
	public const CRON_HOOK = 'plume_purge_image_drafts';

	/**
	 * Directory under the uploads base directory.
	 *
	 * @since 2.4.0
	 */
	public const DIR = 'plume-drafts';

	/**
	 * Transient name prefix; the draft ID follows.
	 *
	 * @since 2.4.0
	 */
	public const TRANSIENT_PREFIX = 'plume_img_draft_';

	/**
	 * Maximum characters for a generated title or filename before truncation.
	 *
	 * @since 2.4.0
	 */
	public const TITLE_MAX_LENGTH = 60;

	/**
	 * Keep a truncated title at least this long before backing off to a boundary.
	 *
	 * @since 2.4.0
	 */
	public const TITLE_MIN_LENGTH = 20;

	/**
	 * Create a draft from a generated image.
	 *
	 * @since 2.4.0
	 * @param GeneratedImage $image   The generated image.
	 * @param int            $user_id User who generated it; only they can use or discard it.
	 * @param int            $post_id Post it was generated for (0 when none).
	 * @param string         $prompt  Prompt used to generate it.
	 * @return array{draft_id: string, url: string}
	 * @throws \RuntimeException When the draft file cannot be written.
	 */
	public static function create( GeneratedImage $image, int $user_id, int $post_id, string $prompt ): array {
		$dir = self::ensure_dir();
		$id  = strtolower( \wp_generate_password( 32, false ) );
		$ext = $image->extension();

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writing a generated image into the plugin's own uploads subdirectory; WP_Filesystem may need credentials here.
		if ( '' === $dir['path'] || false === file_put_contents( $dir['path'] . "/{$id}.{$ext}", $image->bytes ) ) {
			throw new \RuntimeException( \__( 'The generated image could not be stored on the server.', 'plume' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		\set_transient(
			self::TRANSIENT_PREFIX . $id,
			[
				'file'    => "{$id}.{$ext}",
				'mime'    => $image->mime,
				'user_id' => $user_id,
				'post_id' => $post_id,
				'prompt'  => $prompt,
			],
			DAY_IN_SECONDS
		);

		if ( ! \wp_next_scheduled( self::CRON_HOOK ) ) {
			\wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::CRON_HOOK );
		}

		return [
			'draft_id' => $id,
			'url'      => $dir['url'] . "/{$id}.{$ext}",
		];
	}

	/**
	 * Whether a draft could be stored now, for a picture that costs something to make.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function can_store(): bool {
		$path = self::ensure_dir()['path'];
		return '' !== $path && \wp_is_writable( $path );
	}

	/**
	 * Look up a draft owned by a user.
	 *
	 * @since 2.4.0
	 * @param string $draft_id Draft ID.
	 * @param int    $user_id  User who must own the draft.
	 * @return array{draft_id: string, path: string, ext: string, post_id: int, prompt: string}|null
	 *         The draft, or null when the ID is malformed, expired, someone else's or its file is gone.
	 */
	public static function get( string $draft_id, int $user_id ): ?array {
		if ( ! self::is_valid_id( $draft_id ) ) {
			return null;
		}
		$data = \get_transient( self::TRANSIENT_PREFIX . $draft_id );
		if ( ! is_array( $data ) || (int) ( $data['user_id'] ?? 0 ) !== $user_id || 0 === $user_id ) {
			return null;
		}
		$ext = GeneratedImage::EXTENSIONS[ (string) ( $data['mime'] ?? '' ) ] ?? '';
		// The path is rebuilt from the ID and the known extension; nothing from the
		// transient reaches the filesystem.
		$path = self::dir()['path'] . "/{$draft_id}.{$ext}";
		if ( '' === $ext || ! file_exists( $path ) ) {
			return null;
		}
		return [
			'draft_id' => $draft_id,
			'path'     => $path,
			'ext'      => $ext,
			'post_id'  => (int) ( $data['post_id'] ?? 0 ),
			'prompt'   => (string) ( $data['prompt'] ?? '' ),
		];
	}

	/**
	 * Delete drafts owned by a user.
	 *
	 * @since 2.4.0
	 * @param array $draft_ids Draft IDs; malformed, non-string or foreign ones are skipped.
	 * @param int   $user_id   User who must own the drafts.
	 * @return int Number of drafts deleted.
	 */
	public static function discard( array $draft_ids, int $user_id ): int {
		$deleted = 0;
		foreach ( $draft_ids as $draft_id ) {
			$draft = is_string( $draft_id ) ? self::get( $draft_id, $user_id ) : null;
			if ( null === $draft ) {
				continue;
			}
			self::delete( $draft );
			++$deleted;
		}
		return $deleted;
	}

	/**
	 * Move a draft into the media library, attached to a post.
	 *
	 * @since 2.4.0
	 * @param array  $draft       A draft from get().
	 * @param int    $post_id     Post the attachment belongs to.
	 * @param string $filename    Filename without extension.
	 * @param string $title       Attachment title.
	 * @param string $alt_text    Alt text.
	 * @param string $description Attachment description.
	 * @return int|\WP_Error Attachment ID, or the sideload error.
	 */
	public static function promote( array $draft, int $post_id, string $filename, string $title, string $alt_text, string $description ): int|\WP_Error {
		$attachment_id = self::add_to_library(
			\sanitize_file_name( $filename . '.' . $draft['ext'] ),
			// The file is moved into the library, so it gets a copy and the draft stays intact if saving fails.
			static fn( string $tmp ): bool => copy( $draft['path'], $tmp ),
			$post_id,
			$title,
			[ 'post_content' => $description ],
			$alt_text
		);
		if ( \is_wp_error( $attachment_id ) ) {
			return $attachment_id;
		}

		\update_post_meta( $attachment_id, '_plume_prompt', \wp_slash( \sanitize_textarea_field( $draft['prompt'] ) ) );
		self::delete( $draft );
		return $attachment_id;
	}

	/**
	 * Save a new picture to the media library.
	 *
	 * @since NEXT_VERSION
	 * @param string                 $name      Sanitised filename with its extension.
	 * @param callable(string): bool $write     Writes the picture to the temporary path it is given.
	 * @param int                    $post_id   Post the attachment belongs to, 0 for none.
	 * @param string                 $title     Attachment title.
	 * @param array<string, string>  $post_data Further fields, such as `post_content`; unslashed.
	 * @param string                 $alt_text  Alt text.
	 * @return int|\WP_Error Attachment ID, or the error.
	 */
	public static function add_to_library( string $name, callable $write, int $post_id, string $title, array $post_data, string $alt_text ): int|\WP_Error {
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp = \wp_tempnam( $name );
		if ( ! $tmp ) {
			return new \WP_Error( 'media_save_failed', \__( 'Could not create a temporary file for the image.', 'plume' ) );
		}

		try {
			if ( ! $write( $tmp ) ) {
				return new \WP_Error( 'media_save_failed', \__( 'Could not copy the image for saving.', 'plume' ) );
			}
			$attachment_id = \media_handle_sideload(
				[
					'name'     => $name,
					'tmp_name' => $tmp,
				],
				$post_id,
				// Core unslashes both, and the file array above must stay as it is.
				\wp_slash( $title ),
				\wp_slash( $post_data )
			);
		} finally {
			if ( file_exists( $tmp ) ) {
				\wp_delete_file( $tmp );
			}
		}

		if ( \is_wp_error( $attachment_id ) ) {
			return $attachment_id;
		}

		\update_post_meta( $attachment_id, '_wp_attachment_image_alt', \wp_slash( $alt_text ) );
		return (int) $attachment_id;
	}

	/**
	 * Filename (without extension) for a saved image.
	 *
	 * Built from the alt text so the file name describes the picture, which helps
	 * image search; falls back to the post title, then a fixed name.
	 *
	 * @since 2.4.0
	 * @param string $alt_text   Alt text of the image.
	 * @param string $post_title Title of the post it belongs to.
	 * @return string
	 */
	public static function filename_for( string $alt_text, string $post_title ): string {
		foreach ( [ $alt_text, $post_title ] as $source ) {
			$slug = trim( self::truncate_on_boundary( \sanitize_title( $source ), '-' ), '-' );
			if ( '' !== $slug ) {
				return $slug;
			}
		}
		return 'featured-image';
	}

	/**
	 * Truncate a title-like string to {@see TITLE_MAX_LENGTH} characters, backing
	 * off to the last $boundary character when that falls past {@see TITLE_MIN_LENGTH}
	 * so the result is not cropped too hard. Multibyte-safe.
	 *
	 * @since 2.4.0
	 * @param string $text     Text to truncate.
	 * @param string $boundary Character to back off to (e.g. '-' for a slug, ' ' for a title).
	 * @return string
	 */
	public static function truncate_on_boundary( string $text, string $boundary ): string {
		if ( mb_strlen( $text ) <= self::TITLE_MAX_LENGTH ) {
			return $text;
		}
		$cut = mb_substr( $text, 0, self::TITLE_MAX_LENGTH );
		$pos = mb_strrpos( $cut, $boundary );
		return false !== $pos && $pos > self::TITLE_MIN_LENGTH ? mb_substr( $cut, 0, $pos ) : $cut;
	}

	/**
	 * Delete draft files older than a day (daily cron).
	 *
	 * Their transients expire on their own after the same time.
	 *
	 * @since 2.4.0
	 * @return void
	 */
	public static function purge_expired(): void {
		$path = self::dir()['path'];
		if ( '' === $path || ! is_dir( $path ) ) {
			return;
		}
		$cutoff = time() - DAY_IN_SECONDS;
		// No GLOB_BRACE: it is missing on musl-based PHP builds.
		foreach ( (array) glob( $path . '/*' ) as $file ) {
			if ( is_string( $file ) && 1 === preg_match( '/\/[a-z0-9]{32}\.(?:png|jpg|webp)$/', $file ) && filemtime( $file ) < $cutoff ) {
				\wp_delete_file( $file );
			}
		}
	}

	/**
	 * Whether a string has the shape of a draft ID.
	 *
	 * @since 2.4.0
	 * @param string $draft_id Candidate ID.
	 * @return bool
	 */
	public static function is_valid_id( string $draft_id ): bool {
		return 1 === preg_match( '/^[a-z0-9]{32}$/', $draft_id );
	}

	/**
	 * Delete a draft's file and transient.
	 *
	 * @param array $draft A draft from get().
	 * @return void
	 */
	private static function delete( array $draft ): void {
		\wp_delete_file( $draft['path'] );
		\delete_transient( self::TRANSIENT_PREFIX . $draft['draft_id'] );
	}

	/**
	 * Path and URL of the drafts directory (not created).
	 *
	 * @return array{path: string, url: string} Empty strings when uploads are unavailable.
	 */
	private static function dir(): array {
		$uploads = \wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) ) {
			return [
				'path' => '',
				'url'  => '',
			];
		}
		return [
			'path' => \untrailingslashit( $uploads['basedir'] ) . '/' . self::DIR,
			'url'  => \untrailingslashit( $uploads['baseurl'] ) . '/' . self::DIR,
		];
	}

	/**
	 * Create the drafts directory with an index.php that blocks directory listing.
	 *
	 * @return array{path: string, url: string} Empty strings when it cannot be created.
	 */
	private static function ensure_dir(): array {
		$dir = self::dir();
		if ( '' === $dir['path'] || ! \wp_mkdir_p( $dir['path'] ) ) {
			return [
				'path' => '',
				'url'  => '',
			];
		}
		$index = $dir['path'] . '/index.php';
		if ( ! file_exists( $index ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- One-line silence file in the plugin's own uploads subdirectory.
			file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}
		return $dir;
	}
}
