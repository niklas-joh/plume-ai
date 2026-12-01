<?php
/**
 * Router script for `php -S`: a slow streaming server for StreamingHttpTest.
 *
 * Default: 5 SSE frames, flushed 300 ms apart. `?hang=1` stalls 10 s after frame 3.
 * `/api/chat`: an Ollama-style NDJSON chat stream. Every request appends one line to
 * the hit log named in PLUME_SSE_HITS, so tests can prove a request was not re-sent.
 *
 * @package Plume\Tests\Integration
 */

$plume_hits = getenv( 'PLUME_SSE_HITS' );
if ( is_string( $plume_hits ) && '' !== $plume_hits ) {
	file_put_contents( $plume_hits, $_SERVER['REQUEST_METHOD'] . ' ' . $_SERVER['REQUEST_URI'] . "\n", FILE_APPEND ); // phpcs:ignore
}
while ( ob_get_level() ) {
	ob_end_flush();
}

if ( str_starts_with( (string) $_SERVER['REQUEST_URI'], '/api/chat' ) ) {
	header( 'Content-Type: application/x-ndjson' );
	foreach ( [ 'The', ' sky', ' is', ' blue.' ] as $plume_word ) {
		echo json_encode( [ 'model' => 'llama3.2', 'message' => [ 'role' => 'assistant', 'content' => $plume_word ], 'done' => false ] ) . "\n"; // phpcs:ignore
		flush();
		usleep( 300000 );
	}
	echo json_encode( [ 'model' => 'llama3.2', 'message' => [ 'role' => 'assistant', 'content' => '' ], 'done' => true, 'prompt_eval_count' => 26, 'eval_count' => 4 ] ) . "\n"; // phpcs:ignore
	return;
}

header( 'Content-Type: text/event-stream' );
$plume_hang = '1' === ( $_GET['hang'] ?? '' ); // phpcs:ignore
for ( $plume_i = 1; $plume_i <= 5; $plume_i++ ) {
	echo "event: tick\ndata: {\"n\":{$plume_i}}\n\n"; // phpcs:ignore
	flush();
	if ( $plume_hang && 3 === $plume_i ) {
		sleep( 10 );
	}
	usleep( 300000 );
}
