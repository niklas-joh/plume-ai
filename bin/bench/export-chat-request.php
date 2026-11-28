<?php
/**
 * Dev-only exporter for the #1135 suggestions cost harness.
 *
 * Writes a JSON fixture holding the system prompt and the Claude-format chat tools
 * exactly as the plugin builds them, so plume-proxy/bench/chat-suggestions/ can replay
 * production request bodies without a WordPress install. Not shipped: bin/ is in
 * .distignore and outside the wp.org build allowlist.
 *
 * Usage (from the repository root):
 *   php bin/bench/export-chat-request.php --out=.artifacts/reports/1135/request-fixture.json
 *
 * @package Plume
 */

declare( strict_types=1 );

// A CLI dev script that runs without WordPress, so WP_Filesystem, wp_json_encode()
// and the HTTP API are not available.
// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$plume_root = dirname( __DIR__, 2 );

// Brings in autoload, Patchwork and the shared WordPress stubs the unit tests use.
require_once $plume_root . '/tests/bootstrap.php';

\Brain\Monkey\setUp();

// Mirrors the tool rule in ChatRestController::send_message() at c046f9b. The copy is
// checked against the controller below, so a reworded rule is reported instead of drifting.
const PLUME_BENCH_TOOL_RULE = 'Tool rule: when the user wants to edit or update a post, call plan_update directly after reading the post — never use chat_response to share your analysis or ask for permission first. Your analysis goes in the plan_update analysis field. When linking to a post, use the exact `permalink` field returned by get_recent_posts/get_post_content verbatim — never construct, guess, or modify a post URL yourself.';

$plume_controller = (string) file_get_contents( $plume_root . '/includes/Modules/Chat/ChatRestController.php' );
if ( ! str_contains( $plume_controller, PLUME_BENCH_TOOL_RULE ) ) {
	fwrite( STDERR, "Warning: the tool rule no longer matches ChatRestController.php; update PLUME_BENCH_TOOL_RULE.\n" );
}

// The loop cap and per-call max_tokens are written into the fixture below; warn if the
// controller has moved on from them, as for the tool rule.
const PLUME_BENCH_MAX_TOOL_ITERATIONS = 5;
const PLUME_BENCH_MAX_TOKENS          = 8192;
if ( ! str_contains( $plume_controller, 'private const MAX_TOOL_ITERATIONS = ' . PLUME_BENCH_MAX_TOOL_ITERATIONS . ';' ) ) {
	fwrite( STDERR, "Warning: MAX_TOOL_ITERATIONS in ChatRestController.php is no longer 5; update PLUME_BENCH_MAX_TOOL_ITERATIONS.\n" );
}
// The named argument is column-aligned in the controller, so any run of spaces is allowed.
if ( 1 !== preg_match( '/max_tokens:\s+' . PLUME_BENCH_MAX_TOKENS . ',/', $plume_controller ) ) {
	fwrite( STDERR, "Warning: the chat max_tokens in ChatRestController.php is no longer 8192; update PLUME_BENCH_MAX_TOKENS.\n" );
}

// Only get_option is stubbed: defaults everywhere, except that the SEO module and the
// write tools are on, so the fixture carries the full chat tool list.
\Brain\Monkey\Functions\when( 'get_option' )->alias(
	static function ( $name, $default_value = false ) {
		if ( 'plume_modules' === $name ) {
			return [ 'seo' => true ];
		}
		if ( 'plume_enable_write_tools' === $name ) {
			return true;
		}
		return $default_value;
	}
);

$plume_options = getopt( '', [ 'out:' ] );
$plume_out     = is_array( $plume_options ) && isset( $plume_options['out'] ) ? (string) $plume_options['out'] : '';
if ( '' === $plume_out ) {
	fwrite( STDERR, "Usage: php bin/bench/export-chat-request.php --out=<path>\n" );
	exit( 1 );
}

$plume_system = ( new \Plume\Voice\VoiceInjector() )->build_system_prompt( PLUME_BENCH_TOOL_RULE, 0 );
$plume_tools  = ( new \Plume\Tools\ToolRegistry() )->get_for_provider( 'claude' );
$plume_sha    = trim( (string) shell_exec( 'git -C ' . escapeshellarg( $plume_root ) . ' rev-parse HEAD' ) );

$plume_fixture = [
	'generated_from'      => $plume_sha,
	'system'              => $plume_system,
	'tools'               => $plume_tools,
	'single_use_tools'    => \Plume\Tools\ToolRegistry::SINGLE_USE_TOOLS,
	'max_tool_iterations' => PLUME_BENCH_MAX_TOOL_ITERATIONS,
	'max_tokens'          => PLUME_BENCH_MAX_TOKENS,
];

$plume_json = json_encode( $plume_fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );

$plume_dir = dirname( $plume_out );
if ( ! is_dir( $plume_dir ) && ! mkdir( $plume_dir, 0777, true ) ) {
	fwrite( STDERR, "Could not create {$plume_dir}\n" );
	exit( 1 );
}
file_put_contents( $plume_out, $plume_json . "\n" );

\Brain\Monkey\tearDown();

fwrite( STDOUT, sprintf( "Wrote %s (%d tools, system prompt %d chars).\n", $plume_out, count( $plume_tools ), mb_strlen( $plume_system ) ) );
