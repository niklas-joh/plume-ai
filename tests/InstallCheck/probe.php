<?php
/**
 * Seeds a WordPress site and checks it, for tests/InstallCheck/run.sh.
 *
 * Run with `wp eval-file probe.php <mode> ...` from the directory run.sh shares with the site.
 * Every mode writes `results.txt` next to this file: one `FAIL` or `NOTE` line per finding
 * (tab separated: type, key, message), then `done`. A missing `done` means it did not finish.
 *
 * Modes: seed, snapshot, compare, schema, arm-uninstall, uninstalled, finding, unused.
 *
 * @package Plume
 */

defined( 'WP_CLI' ) || exit;

const PLUME_IC_TABLES = array( 'conversations', 'messages', 'runs', 'proposals' );
const PLUME_IC_CRONS  = array( 'plume_runs_housekeeping', 'plume_telemetry_send', 'plume_purge_image_drafts' );

/**
 * Keep a line for results.txt.
 *
 * @param string $type    FAIL or NOTE.
 * @param string $key     Short key naming the finding.
 * @param string $message What was found.
 * @return void
 */
function plume_ic_line( string $type, string $key, string $message ): void {
	$GLOBALS['plume_ic_lines'][] = $type . "\t" . $key . "\t" . preg_replace( '/\s+/', ' ', $message );
}

/**
 * A difference that fails unless intentional-changes.php lists its key.
 *
 * @param string $key     The key to list.
 * @param string $message What differs.
 * @return void
 */
function plume_ic_finding( string $key, string $message ): void {
	$listed = require __DIR__ . '/intentional-changes.php';
	if ( ! isset( $listed[ $key ] ) ) {
		plume_ic_line( 'FAIL', $key, $message . ' (if this is intended, list "' . $key . '" in tests/InstallCheck/intentional-changes.php)' );
		return;
	}
	plume_ic_line( 'NOTE', $key, 'listed as intended: ' . $listed[ $key ] );
	file_put_contents( __DIR__ . '/used-keys', $key . "\n", FILE_APPEND );
}

/**
 * Every name and value under a prefix in one of the meta or option tables, read from the database.
 *
 * @param string $sql    Query with one %s for the LIKE pattern, returning `k` and `v`.
 * @param string $prefix Literal name prefix.
 * @return array<string,string[]> Values by name, in insert order.
 */
function plume_ic_values( string $sql, string $prefix ): array {
	global $wpdb;
	$values = array();
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The query text is a literal from this file.
	foreach ( $wpdb->get_results( $wpdb->prepare( $sql, $wpdb->esc_like( $prefix ) . '%' ), ARRAY_A ) as $row ) {
		$values[ $row['k'] ][] = (string) $row['v'];
	}
	return $values;
}

/**
 * The stored options, user meta and post meta that belong to Plume.
 *
 * @return array{option: array<string,string[]>, usermeta: array<string,string[]>, postmeta: array<string,string[]>}
 */
function plume_ic_stored(): array {
	global $wpdb;
	return array(
		'option'   => plume_ic_values( "SELECT option_name AS k, option_value AS v FROM {$wpdb->options} WHERE option_name LIKE %s", 'plume_' ),
		'usermeta' => plume_ic_values( "SELECT CONCAT(meta_key, '#', user_id) AS k, meta_value AS v FROM {$wpdb->usermeta} WHERE meta_key LIKE %s ORDER BY umeta_id", 'plume_' ),
		'postmeta' => plume_ic_values( "SELECT CONCAT(meta_key, '#', post_id) AS k, meta_value AS v FROM {$wpdb->postmeta} WHERE meta_key LIKE %s ORDER BY meta_id", '_plume_' ),
	);
}

/**
 * Short names of the plume_ tables that exist.
 *
 * @return string[]
 */
function plume_ic_tables(): array {
	global $wpdb;
	$prefix = $wpdb->prefix . 'plume_';
	$names  = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );
	return array_map( static fn( string $name ): string => substr( $name, strlen( $prefix ) ), $names );
}

/**
 * Columns of one plume_ table.
 *
 * @param string $table Short name.
 * @return array<int,array<string,string|null>>
 */
function plume_ic_columns( string $table ): array {
	global $wpdb;
	return $wpdb->get_results( $wpdb->prepare( 'SHOW FULL COLUMNS FROM %i', $wpdb->prefix . 'plume_' . $table ), ARRAY_A );
}

/**
 * Rows of one plume_ table, by id.
 *
 * @param string $table Short name.
 * @return array<int,array<string,string|null>>
 */
function plume_ic_rows( string $table ): array {
	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', $wpdb->prefix . 'plume_' . $table ), ARRAY_A );
	return array_column( $rows, null, 'id' );
}

/**
 * Insert a row, keeping only the columns this version of the table has. A missing table is skipped.
 *
 * @param string              $table Short name.
 * @param array<string,mixed> $row   Column values.
 * @return int The new id, or 0.
 */
function plume_ic_insert( string $table, array $row ): int {
	global $wpdb;
	if ( ! in_array( $table, plume_ic_tables(), true ) ) {
		plume_ic_line( 'NOTE', 'seed', "no {$table} table in this version, nothing seeded" );
		return 0;
	}
	$row = array_intersect_key( $row, array_flip( array_column( plume_ic_columns( $table ), 'Field' ) ) );
	if ( false === $wpdb->insert( $wpdb->prefix . 'plume_' . $table, $row ) ) {
		plume_ic_line( 'FAIL', 'seed', "could not seed {$table}: {$wpdb->last_error}" );
		return 0;
	}
	return (int) $wpdb->insert_id;
}

/**
 * Put the data a used site holds into the database, with core functions rather than plugin classes.
 *
 * @return void
 */
function plume_ic_seed(): void {
	$secret  = 'install-check-sync-secret';
	$options = array(
		'plume_modules'               => array(
			'chat'         => true,
			'text_rewrite' => true,
			'summaries'    => false,
			'seo'          => true,
			'images'       => true,
			'generator'    => true,
			'usage'        => true,
		),
		'plume_default_provider'      => 'openai',
		'plume_image_provider'        => 'gemini',
		'plume_site_voice'            => array(
			'tone'  => 'friendly',
			'extra' => 'Keep sentences short.',
		),
		'plume_image_look'            => array(
			'preset'      => 'editorial',
			'use_palette' => true,
		),
		'plume_tool_permissions'      => array( 'create_post' => 'allow' ),
		'plume_allowed_post_types'    => array( 'post' ),
		'plume_enable_write_tools'    => 0,
		'plume_onboarding_seen'       => 1,
		'plume_share_usage_stats'     => 0,
		'plume_ollama_url'            => 'http://ollama.invalid:11434',
		'plume_inbox_used'            => '1',
		'plume_site_token'            => 'install-check-site-token',
		'plume_tier_sync_secret'      => $secret,
		'plume_site_tier'             => 'pro_managed',
		'plume_site_tier_sig'         => hash_hmac( 'sha256', 'pro_managed', $secret ),
		'plume_site_used'             => array(
			'month' => gmdate( 'Y_m' ),
			'used'  => 123,
		),
		'plume_pro_link_status'       => 'linked',
		'plume_pro_plan_week_enabled' => '1',
		'plume_pro_plan_week_per_week' => 2,
		'plume_pro_plan_week_user'    => 1,
	);
	foreach ( $options as $name => $value ) {
		update_option( $name, $value );
		if ( false === get_option( $name ) ) {
			plume_ic_line( 'FAIL', 'seed', "option {$name} was not saved" );
		}
	}
	// Stops the plan being read back from the managed service, which this site cannot reach.
	set_transient( 'plume_tier_synced', 1, DAY_IN_SECONDS );
	// A Claude key as an existing site holds it. Written straight to the option, encrypted as the
	// plugin does it, so the seed does not depend on what the settings screen still accepts.
	// Tests\Helpers\SavedKey::store() uses the same pattern; kept separate (not autoloaded here).
	$encrypt = new ReflectionMethod( \Plume\Settings\ProviderSettings::class, 'encrypt' );
	update_option( 'plume_provider_keys', array( 'claude' => $encrypt->invoke( null, 'install-check-not-a-real-key' ) ) );
	// The note that a later version has already dealt with own keys, so that the upgrade does it again.
	delete_option( 'plume_own_key_ended' );

	$user_meta = array(
		'plume_voice'                      => array( 'tone' => 'formal' ),
		'plume_home_prefs'                 => array(
			'pinned'      => array( 'chat' ),
			'setupHidden' => true,
		),
		'plume_tier'                       => 'pro_managed',
		'plume_calendar_pro_box_dismissed' => '1',
		// Plume Pro's prefix, which uninstalling Plume AI must leave alone.
		'plume_pro_install_check'          => '1',
		'plume_credits_' . gmdate( 'Y_m' ) => 42,
	);
	foreach ( $user_meta as $key => $value ) {
		update_user_meta( 1, $key, $value );
	}

	$post_id  = wp_insert_post(
		array(
			'post_title'  => 'Install check post',
			'post_status' => 'draft',
			'post_author' => 1,
		)
	);
	$media_id = wp_insert_attachment(
		array(
			'post_title'     => 'Install check image',
			'post_mime_type' => 'image/png',
			'post_status'    => 'inherit',
		),
		false,
		$post_id
	);
	update_post_meta( $post_id, '_plume_image_alt_brief', 'A lighthouse at dusk' );
	update_post_meta( $media_id, '_plume_prompt', 'A lighthouse at dusk, editorial style' );

	$conversation = plume_ic_insert(
		'conversations',
		array(
			'user_id' => 1,
			'title'   => 'Install check chat',
			'post_id' => $post_id,
		)
	);
	foreach ( array( 'user', 'assistant' ) as $role ) {
		plume_ic_insert(
			'messages',
			array(
				'conversation_id'   => $conversation,
				'role'              => $role,
				'content'           => "Install check {$role} message",
				'model'             => 'assistant' === $role ? 'install-check-model' : null,
				'tokens'            => 7,
				'meta'              => '{"seed":true}',
				'prompt_tokens'     => 5,
				'completion_tokens' => 2,
			)
		);
	}
	// Nothing queued or running: the site must not start work while it is being checked.
	foreach ( array( 'done', 'paused' ) as $status ) {
		$run = plume_ic_insert(
			'runs',
			array(
				'skill'   => 'install-check',
				'user_id' => 1,
				'status'  => $status,
				'budget'  => 10,
				'spent'   => 3,
				'state'   => '{"seed":true}',
				'summary' => "A {$status} run",
			)
		);
		plume_ic_insert(
			'proposals',
			array(
				'run_id'     => $run,
				'tool'       => 'create_post',
				'args'       => '{"title":"Install check"}',
				'summary'    => 'A proposed change',
				'status'     => 'done' === $status ? 'applied' : 'waiting',
				'decided_by' => 'done' === $status ? 1 : 0,
			)
		);
	}

	$drafts = trailingslashit( wp_upload_dir()['basedir'] ) . 'plume-drafts';
	wp_mkdir_p( $drafts );
	if ( false === file_put_contents( $drafts . '/install-check.png', 'draft' ) ) {
		plume_ic_line( 'FAIL', 'seed', 'could not write an image draft' );
	}
}

/**
 * Names of the Extension API methods the installed Plume Pro calls, ignoring comments.
 *
 * @return string[]
 */
function plume_ic_api_calls(): array {
	$calls = array();
	$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( WP_PLUGIN_DIR . '/plume-pro', FilesystemIterator::SKIP_DOTS ) );
	foreach ( $files as $file ) {
		$path = str_replace( WP_PLUGIN_DIR . '/plume-pro/', '', $file->getPathname() );
		if ( 'php' !== $file->getExtension() || str_starts_with( $path, 'vendor/' ) ) {
			continue;
		}
		$code = '';
		foreach ( token_get_all( (string) file_get_contents( $file->getPathname() ) ) as $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$code .= is_array( $token ) ? $token[1] : $token;
		}
		preg_match_all( '/\bApi::([A-Za-z_]\w*)\s*\(/', $code, $found );
		$calls = array_merge( $calls, $found[1] );
	}
	return array_values( array_unique( $calls ) );
}

/**
 * Write what the site holds before the upgrade.
 *
 * @param string $file Where to write it.
 * @return void
 */
function plume_ic_snapshot( string $file ): void {
	$snapshot = plume_ic_stored() + array(
		'tables' => array(),
		'api'    => plume_ic_api_calls(),
	);
	foreach ( plume_ic_tables() as $table ) {
		$snapshot['tables'][ $table ] = array(
			'columns' => array_column( plume_ic_columns( $table ), 'Field' ),
			'rows'    => plume_ic_rows( $table ),
		);
	}
	// An empty part would make the comparison pass without comparing anything.
	foreach ( $snapshot as $part => $values ) {
		if ( ! $values ) {
			plume_ic_line( 'FAIL', 'snapshot', "nothing found for {$part}" );
		}
	}
	file_put_contents( $file, wp_json_encode( $snapshot ) );
}

/**
 * Compare the upgraded site with the snapshot.
 *
 * @param string $file The snapshot.
 * @return void
 */
function plume_ic_compare( string $file ): void {
	$before = json_decode( (string) file_get_contents( $file ), true );
	if ( ! isset( $before['option'], $before['usermeta'], $before['postmeta'], $before['tables'], $before['api'] ) ) {
		plume_ic_line( 'FAIL', 'snapshot', 'could not read the snapshot, so nothing was compared' );
		return;
	}

	// Only web requests upgrade the tables (this command does not), so this proves that path ran.
	$stored = (string) get_option( 'plume_db_version' );
	$wanted = class_exists( \Plume\DB\Schema::class ) ? (string) \Plume\DB\Schema::DB_VERSION : 'unknown';
	if ( $stored !== $wanted ) {
		plume_ic_line( 'FAIL', 'db-version', "plume_db_version is {$stored} after the upgrade, the new code expects {$wanted}" );
	}

	// An update moves no site off its own key: that takes a choice on the screen.
	if ( class_exists( \Plume\Core\Connection::class ) && method_exists( \Plume\Core\Connection::class, 'unused_key' ) ) {
		if ( '' !== \Plume\Core\Connection::unused_key() ) {
			plume_ic_finding( 'own-key:set-aside', 'a saved key was set aside by the upgrade' );
		}
		if ( '' === ( new \Plume\Settings\ProviderSettings() )->get_api_key( 'claude' ) ) {
			plume_ic_finding( 'own-key:unused', 'the saved Claude key can no longer be used after the upgrade' );
		}
	}

	$now = plume_ic_stored();
	foreach ( array( 'option', 'usermeta', 'postmeta' ) as $kind ) {
		foreach ( $before[ $kind ] as $name => $values ) {
			// The version is checked above, and the other is a count cached for five minutes.
			if ( 'plume_db_version' === $name || 'plume_inbox_waiting' === $name ) {
				continue;
			}
			// Meta names carry the user or post id after a #, which the key leaves out.
			$key = $kind . ':' . explode( '#', $name )[0];
			if ( ! isset( $now[ $kind ][ $name ] ) ) {
				plume_ic_finding( "removed:{$key}", "{$kind} {$name} is gone after the upgrade" );
			} elseif ( $now[ $kind ][ $name ] !== $values ) {
				plume_ic_finding( "changed:{$key}", "{$kind} {$name} was " . substr( implode( ', ', $values ), 0, 80 ) . ' and is now ' . substr( implode( ', ', $now[ $kind ][ $name ] ), 0, 80 ) );
			}
		}
	}

	$tables = plume_ic_tables();
	foreach ( $before['tables'] as $table => $old ) {
		if ( ! in_array( $table, $tables, true ) ) {
			plume_ic_finding( "removed:table:{$table}", "table {$table} is gone after the upgrade" );
			continue;
		}
		foreach ( array_diff( $old['columns'], array_column( plume_ic_columns( $table ), 'Field' ) ) as $column ) {
			plume_ic_finding( "removed:column:{$table}.{$column}", "column {$table}.{$column} is gone after the upgrade" );
		}
		$rows = plume_ic_rows( $table );
		foreach ( $old['rows'] as $id => $row ) {
			if ( ! isset( $rows[ $id ] ) ) {
				plume_ic_finding( "removed:data:{$table}", "row {$id} of {$table} is gone after the upgrade" );
				continue;
			}
			foreach ( $row as $column => $value ) {
				if ( array_key_exists( $column, $rows[ $id ] ) && $rows[ $id ][ $column ] !== $value ) {
					plume_ic_finding( "changed:data:{$table}.{$column}", "row {$id} of {$table} has another {$column} after the upgrade" );
				}
			}
		}
	}

	// An older Plume Pro may still be running against this Plume AI, so what it calls must stay.
	foreach ( $before['api'] as $method ) {
		if ( ! is_callable( array( 'Plume\Extension\Api', $method ) ) ) {
			plume_ic_finding( "removed:api:{$method}", "the previous Plume Pro calls Plume\\Extension\\Api::{$method}(), which this Plume AI does not have" );
		}
	}
}

/**
 * Tables, columns and indexes of the plume_ tables, each as one comparable entry.
 *
 * @return array<string,string>
 */
function plume_ic_structure(): array {
	global $wpdb;
	$structure = array();
	foreach ( plume_ic_tables() as $table ) {
		$structure[ "table:{$table}" ] = 'present';
		foreach ( plume_ic_columns( $table ) as $column ) {
			$structure[ "column:{$table}.{$column['Field']}" ] = wp_json_encode( array( $column['Type'], $column['Null'], $column['Default'] ) );
		}
		$indexes = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $wpdb->prefix . 'plume_' . $table ), ARRAY_A ) as $part ) {
			$indexes[ $part['Key_name'] ][ (int) $part['Seq_in_index'] ] = array( $part['Column_name'], $part['Sub_part'], $part['Non_unique'] );
		}
		foreach ( $indexes as $name => $parts ) {
			ksort( $parts );
			$structure[ "index:{$table}.{$name}" ] = wp_json_encode( array_values( $parts ) );
		}
	}
	return $structure;
}

/**
 * Save the upgraded site's structure, or compare a fresh install with the saved one.
 *
 * @param string $action save or compare.
 * @param string $file   The saved structure.
 * @return void
 */
function plume_ic_schema( string $action, string $file ): void {
	$structure = plume_ic_structure();
	if ( 'save' === $action ) {
		file_put_contents( $file, wp_json_encode( $structure ) );
		return;
	}
	$upgraded = (array) json_decode( (string) file_get_contents( $file ), true );
	if ( ! $structure ) {
		plume_ic_line( 'FAIL', 'structure', 'the fresh install has no plume_ tables' );
	}
	foreach ( $structure as $key => $definition ) {
		if ( ! isset( $upgraded[ $key ] ) ) {
			plume_ic_finding( "missing:{$key}", "{$key} is on a fresh install and not on the upgraded site" );
		} elseif ( $upgraded[ $key ] !== $definition ) {
			plume_ic_finding( "changed:{$key}", "{$key} is {$upgraded[ $key ]} on the upgraded site and {$definition} on a fresh install" );
		}
	}
	foreach ( array_keys( array_diff_key( $upgraded, $structure ) ) as $key ) {
		plume_ic_line( 'NOTE', "leftover:{$key}", "{$key} is only on the upgraded site" );
	}
}

/**
 * Plume Pro's options and user meta names among what is stored.
 *
 * @param array<string,array<string,string[]>> $stored From plume_ic_stored().
 * @return array{option: string[], usermeta: string[]}
 */
function plume_ic_pro_data( array $stored ): array {
	$names = static fn( array $values ): array => array_values( preg_grep( '/^plume_pro_/', array_keys( $values ) ) );
	return array(
		'option'   => $names( $stored['option'] ),
		'usermeta' => $names( $stored['usermeta'] ),
	);
}

/**
 * Make sure there is something for uninstall to remove, including its scheduled jobs.
 *
 * @return void
 */
function plume_ic_arm_uninstall(): void {
	$stored = plume_ic_stored();
	$there  = array(
		'the four tables'      => ! array_diff( PLUME_IC_TABLES, plume_ic_tables() ),
		'options'              => (bool) $stored['option'],
		'user meta'            => (bool) $stored['usermeta'],
		'a Plume Pro option'   => (bool) preg_grep( '/^plume_pro_/', array_keys( $stored['option'] ) ),
		'Plume Pro user meta'  => (bool) preg_grep( '/^plume_pro_/', array_keys( $stored['usermeta'] ) ),
		'alt text brief meta'  => (bool) preg_grep( '/^_plume_image_alt_brief#/', array_keys( $stored['postmeta'] ) ),
		'image prompt meta'    => (bool) preg_grep( '/^_plume_prompt#/', array_keys( $stored['postmeta'] ) ),
		'the image drafts'     => is_dir( trailingslashit( wp_upload_dir()['basedir'] ) . 'plume-drafts' ),
	);
	foreach ( array_keys( array_filter( $there, static fn( bool $found ): bool => ! $found ) ) as $missing ) {
		plume_ic_line( 'FAIL', 'uninstall-setup', "nothing to uninstall for: {$missing}" );
	}
	// What uninstalling Plume AI has to leave behind, for the uninstalled mode.
	file_put_contents( __DIR__ . '/pro-data.json', wp_json_encode( plume_ic_pro_data( $stored ) ) );
	// Deactivation has already cleared these, so without this their removal would not be tested.
	foreach ( PLUME_IC_CRONS as $hook ) {
		wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', $hook );
		if ( ! wp_next_scheduled( $hook ) ) {
			plume_ic_line( 'FAIL', 'uninstall-setup', "could not schedule {$hook}" );
		}
	}
}

/**
 * What must be gone after uninstall. Written out here, never read from uninstall.php.
 *
 * @return void
 */
function plume_ic_uninstalled(): void {
	foreach ( array_intersect( PLUME_IC_TABLES, plume_ic_tables() ) as $table ) {
		plume_ic_finding( "left:table:{$table}", "table {$table} is still there after uninstall" );
	}
	$stored = plume_ic_stored();
	foreach ( array( 'option', 'usermeta' ) as $kind ) {
		foreach ( array_keys( $stored[ $kind ] ) as $name ) {
			$name = explode( '#', $name )[0];
			// Plume Pro's data is judged by the known behaviour below, whichever way it goes.
			if ( str_starts_with( $name, 'plume_pro_' ) ) {
				continue;
			}
			plume_ic_finding( "left:{$kind}:{$name}", "{$kind} {$name} is still there after uninstall" );
		}
	}
	if ( preg_grep( '/^_plume_image_alt_brief#/', array_keys( $stored['postmeta'] ) ) ) {
		plume_ic_finding( 'left:postmeta:_plume_image_alt_brief', 'post meta _plume_image_alt_brief is still there after uninstall' );
	}
	foreach ( PLUME_IC_CRONS as $hook ) {
		if ( wp_next_scheduled( $hook ) ) {
			plume_ic_finding( "left:cron:{$hook}", "the {$hook} event is still scheduled after uninstall" );
		}
	}
	if ( is_dir( trailingslashit( wp_upload_dir()['basedir'] ) . 'plume-drafts' ) ) {
		plume_ic_finding( 'left:uploads:plume-drafts', 'the plume-drafts upload folder is still there after uninstall' );
	}
	// Every one of Plume Pro's own options and user meta must still be there.
	$before = json_decode( (string) file_get_contents( __DIR__ . '/pro-data.json' ), true );
	if ( ! isset( $before['option'], $before['usermeta'] ) ) {
		plume_ic_line( 'FAIL', 'uninstall-setup', 'could not read what Plume Pro had before the uninstall' );
		return;
	}
	$after = plume_ic_pro_data( $stored );
	foreach ( $before as $kind => $names ) {
		foreach ( array_diff( $names, $after[ $kind ] ) as $name ) {
			$key = explode( '#', $name )[0];
			plume_ic_finding( "lost:{$kind}:{$key}", "uninstalling Plume AI also removed the {$kind} {$name}, which belongs to Plume Pro" );
		}
	}
	if ( preg_grep( '/^_plume_prompt#/', array_keys( $stored['postmeta'] ) ) ) {
		plume_ic_finding( 'known:uninstall-keeps-prompt-meta', 'post meta _plume_prompt is still there after uninstall' );
	}
}

/**
 * Point out list entries that nothing matched.
 *
 * @return void
 */
function plume_ic_unused(): void {
	$listed = require __DIR__ . '/intentional-changes.php';
	$used   = is_file( __DIR__ . '/used-keys' ) ? (array) file( __DIR__ . '/used-keys', FILE_IGNORE_NEW_LINES ) : array();
	foreach ( array_diff( array_keys( $listed ), $used ) as $key ) {
		plume_ic_line( 'NOTE', $key, 'unused, remove it from tests/InstallCheck/intentional-changes.php' );
	}
}

$GLOBALS['plume_ic_lines'] = array();

switch ( $args[0] ?? '' ) {
	case 'seed':
		plume_ic_seed();
		break;
	case 'snapshot':
		plume_ic_snapshot( __DIR__ . '/' . $args[1] );
		break;
	case 'compare':
		plume_ic_compare( __DIR__ . '/' . $args[1] );
		break;
	case 'schema':
		plume_ic_schema( $args[1], __DIR__ . '/' . $args[2] );
		break;
	case 'arm-uninstall':
		plume_ic_arm_uninstall();
		break;
	case 'uninstalled':
		plume_ic_uninstalled();
		break;
	case 'finding':
		plume_ic_finding( $args[1], $args[2] );
		break;
	case 'unused':
		plume_ic_unused();
		break;
	default:
		WP_CLI::error( 'Unknown mode.' );
}

file_put_contents( __DIR__ . '/results.txt', implode( "\n", array_merge( $GLOBALS['plume_ic_lines'], array( 'done' ) ) ) . "\n" );
