<?php
/**
 * Keeps a run of the connected check inside a fixed budget of units.
 *
 * Every request of the AI Client, and every wp_remote_post() call, passes WordPress's
 * `pre_http_request` and `http_response` filters. The guard sits on both: it allows only
 * api.anthropic.com, only the models the run names, and only a request whose worst case
 * still fits the budget. The counting is plain PHP, so unit tests prove it without
 * WordPress; only the refusal returned to WordPress is a WP_Error.
 *
 * A unit is one input token. Output counts 5, a five minute store 1.25, a one hour store 2
 * and a stored read 0.1. A request for a dearer one-off model counts that many times over,
 * so the budget holds in money too.
 *
 * @package Plume\Tests\RealTasks
 */

declare( strict_types=1 );

namespace Plume\Tests\RealTasks;

/**
 * @since NEXT_VERSION
 */
final class SpendGuard {

	/**
	 * The only host a request may go to.
	 *
	 * @since NEXT_VERSION
	 */
	public const HOST = 'api.anthropic.com';

	/**
	 * Units a run may use.
	 *
	 * @since NEXT_VERSION
	 */
	public const BUDGET = 500000;

	/**
	 * Refusal codes.
	 *
	 * @since NEXT_VERSION
	 */
	public const REFUSED_HOST    = 'plume_guard_host';
	public const REFUSED_MODEL   = 'plume_guard_model';
	public const REFUSED_BUDGET  = 'plume_guard_budget';
	public const REFUSED_REQUEST = 'plume_guard_request';

	/**
	 * Models a message request may name.
	 *
	 * @var string[]
	 */
	private array $models;

	/**
	 * Units this run may use.
	 *
	 * @var int
	 */
	private int $budget;

	/**
	 * Models a request without tools may also name, with what one of their units counts as.
	 *
	 * @var array<string,int>
	 */
	private array $one_off;

	/**
	 * Units used, a reservation included while its answer is open.
	 *
	 * @var float
	 */
	private float $used = 0.0;

	/**
	 * The open message request, null when none.
	 *
	 * @var array{url:string, model:string, price:int, reserved:float}|null
	 */
	private ?array $pending = null;

	/**
	 * The code every later message request is refused with, '' while the run may go on.
	 *
	 * @var string
	 */
	private string $stopped = '';

	/**
	 * Message requests seen, refused ones included.
	 *
	 * @var int
	 */
	private int $seen = 0;

	/**
	 * Message requests allowed.
	 *
	 * @var int
	 */
	private int $requests = 0;

	/**
	 * Model list requests allowed.
	 *
	 * @var int
	 */
	private int $lists = 0;

	/**
	 * Hosts that were asked for and refused.
	 *
	 * @var string[]
	 */
	private array $hosts_refused = [];

	/**
	 * Models the answers named.
	 *
	 * @var string[]
	 */
	private array $answered = [];

	/**
	 * Whether an answer named another model than the one asked for.
	 *
	 * @var bool
	 */
	private bool $wrong_model = false;

	/**
	 * What Anthropic said about each request it refused: status, type and the start of its message.
	 *
	 * @var string[]
	 */
	private array $errors = [];

	/**
	 * Tokens the answers reported.
	 *
	 * @var array<string,int>
	 */
	private array $tokens = [
		'input'          => 0,
		'output'         => 0,
		'cache_read'     => 0,
		'cache_write_5m' => 0,
		'cache_write_1h' => 0,
	];

	/**
	 * A guard for one run.
	 *
	 * @since NEXT_VERSION
	 * @param string[]          $models  Models a message request may name.
	 * @param int               $budget  Units the run may use.
	 * @param array<string,int> $one_off Models a request without tools may also name, each with
	 *                                   how many times dearer it is than the run's model. A chat
	 *                                   turn always has tools, so it can never use one.
	 */
	public function __construct( array $models, int $budget = self::BUDGET, array $one_off = [] ) {
		$this->models  = $models;
		$this->budget  = $budget;
		$this->one_off = $one_off;
	}

	/**
	 * Put the guard on WordPress's HTTP filters. Safe to call again.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function register(): void {
		add_filter( 'pre_http_request', [ $this, 'on_request' ], 10, 3 );
		add_filter( 'http_response', [ $this, 'on_response' ], 10, 3 );
	}

	/**
	 * Take the guard off again.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function unregister(): void {
		remove_filter( 'pre_http_request', [ $this, 'on_request' ], 10 );
		remove_filter( 'http_response', [ $this, 'on_response' ], 10 );
	}

	/**
	 * The `pre_http_request` filter.
	 *
	 * @since NEXT_VERSION
	 * @param mixed               $pre  False, or an answer another filter gave.
	 * @param array<string,mixed> $args Request arguments.
	 * @param string              $url  Request URL.
	 * @return mixed `$pre` unchanged when allowed, a WP_Error when refused.
	 */
	public function on_request( $pre, $args, $url ) {
		$code = $this->check( (string) ( $args['method'] ?? 'GET' ), (string) $url, $args['body'] ?? '' );
		return '' === $code ? $pre : new \WP_Error( $code, 'The spend guard of the connected check refused this request.' );
	}

	/**
	 * The `http_response` filter.
	 *
	 * @since NEXT_VERSION
	 * @param mixed               $response The answer.
	 * @param array<string,mixed> $args     Request arguments.
	 * @param string              $url      Request URL.
	 * @return mixed The answer, unchanged.
	 */
	public function on_response( $response, $args, $url ) {
		if ( is_array( $response ) ) {
			$this->settle( (string) $url, (int) ( $response['response']['code'] ?? 0 ), (string) ( $response['body'] ?? '' ) );
		}
		return $response;
	}

	/**
	 * Decide one request, and reserve its worst case when it is a message request.
	 *
	 * @since NEXT_VERSION
	 * @param string $method HTTP method.
	 * @param string $url    Request URL.
	 * @param mixed  $body   Request body, a string or an array.
	 * @return string '' when allowed, else a refusal code.
	 */
	public function check( string $method, string $url, $body = '' ): string {
		$parts  = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Plain PHP, so unit tests need no WordPress.
		$host   = strtolower( (string) ( $parts['host'] ?? '' ) );
		$path   = (string) ( $parts['path'] ?? '' );
		$method = strtoupper( $method );

		if ( self::HOST !== $host ) {
			if ( ! in_array( $host, $this->hosts_refused, true ) ) {
				$this->hosts_refused[] = $host;
			}
			return self::REFUSED_HOST;
		}
		if ( 'GET' === $method && 1 === preg_match( '#^/v1/models(/|$)#', $path ) ) {
			++$this->lists;
			return '';
		}
		// Anything else on the host could be billed in a way the guard cannot count.
		if ( 'POST' !== $method || '/v1/messages' !== $path ) {
			return self::REFUSED_REQUEST;
		}

		++$this->seen;
		if ( '' !== $this->stopped ) {
			return $this->stopped;
		}

		$body = is_array( $body ) ? (string) json_encode( $body ) : (string) $body; // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Plain PHP, so unit tests need no WordPress.
		$data = json_decode( $body, true );

		$model = is_array( $data ) && is_string( $data['model'] ?? null ) ? $data['model'] : '';
		$price = in_array( $model, $this->models, true ) ? 1 : ( empty( $data['tools'] ) ? ( $this->one_off[ $model ] ?? 0 ) : 0 );
		if ( 0 === $price ) {
			$this->stopped = self::REFUSED_MODEL;
			return $this->stopped;
		}

		// A tool the provider runs itself is billed per use, which the token figures do not show.
		foreach ( (array) ( $data['tools'] ?? [] ) as $tool ) {
			if ( 'custom' !== ( $tool['type'] ?? 'custom' ) ) {
				$this->stopped = self::REFUSED_REQUEST;
				return $this->stopped;
			}
		}

		$max_tokens = $data['max_tokens'] ?? null;
		// Two bytes a token and the store weight make the input figure a generous ceiling.
		$reserve = is_int( $max_tokens ) && $max_tokens > 0 ? $price * ( ceil( strlen( $body ) / 2 * 1.25 ) + 5 * $max_tokens ) : null;
		if ( null === $reserve || $this->used + $reserve > $this->budget ) {
			$this->stopped = self::REFUSED_BUDGET;
			return $this->stopped;
		}

		++$this->requests;
		$this->used   += $reserve;
		$this->pending = [
			'url'      => $url,
			'model'    => $model,
			'price'    => $price,
			'reserved' => (float) $reserve,
		];
		return '';
	}

	/**
	 * Replace the open reservation with what the answer says was used.
	 *
	 * An answer without usage keeps the reservation, and so does a request that never gets
	 * here because it failed.
	 *
	 * @since NEXT_VERSION
	 * @param string $url    Request URL.
	 * @param int    $status HTTP status.
	 * @param string $body   Answer body.
	 * @return void
	 */
	public function settle( string $url, int $status, string $body ): void {
		if ( null === $this->pending || $url !== $this->pending['url'] ) {
			return;
		}
		$pending       = $this->pending;
		$this->pending = null;

		$data = json_decode( $body, true );
		if ( 200 !== $status ) {
			$this->errors[] = self::describe_error( $status, is_array( $data ) ? $data : [] );
		}
		if ( ! is_array( $data ) ) {
			return;
		}

		$model = $data['model'] ?? null;
		if ( is_string( $model ) && '' !== $model ) {
			if ( ! in_array( $model, $this->answered, true ) ) {
				$this->answered[] = $model;
			}
			if ( 1 !== preg_match( '/^' . preg_quote( $pending['model'], '/' ) . '(-\d{8})?$/', $model ) ) {
				$this->wrong_model = true;
				$this->stopped     = self::REFUSED_MODEL;
			}
		}

		$usage = $data['usage'] ?? null;
		if ( 200 !== $status || ! is_array( $usage ) ) {
			return;
		}
		// A missing field would count as nothing, so the reservation stays instead.
		if ( ! isset( $usage['input_tokens'], $usage['output_tokens'], $usage['cache_read_input_tokens'], $usage['cache_creation_input_tokens'] ) ) {
			return;
		}

		$count  = static fn( $value ): int => max( 0, (int) $value );
		$stored = $count( $usage['cache_creation_input_tokens'] ?? 0 );
		$short  = $count( $usage['cache_creation']['ephemeral_5m_input_tokens'] ?? 0 );
		$long   = $count( $usage['cache_creation']['ephemeral_1h_input_tokens'] ?? 0 );
		// Stored tokens the split does not account for count at the higher weight.
		$long += max( 0, $stored - $short - $long );

		$input  = $count( $usage['input_tokens'] );
		$output = $count( $usage['output_tokens'] );
		$read   = $count( $usage['cache_read_input_tokens'] ?? 0 );

		$this->tokens['input']          += $input;
		$this->tokens['output']         += $output;
		$this->tokens['cache_read']     += $read;
		$this->tokens['cache_write_5m'] += $short;
		$this->tokens['cache_write_1h'] += $long;

		$this->used += $pending['price'] * ( $input + 5 * $output + 1.25 * $short + 2 * $long + 0.1 * $read ) - $pending['reserved'];
	}

	/**
	 * One refused request in a line, so a failed run says why without being paid for again.
	 *
	 * @param int                 $status HTTP status.
	 * @param array<string,mixed> $data   Decoded answer.
	 * @return string
	 */
	private static function describe_error( int $status, array $data ): string {
		$error = is_array( $data['error'] ?? null ) ? $data['error'] : [];
		$text  = ( is_string( $error['type'] ?? null ) ? $error['type'] : 'unknown' ) . ': ' . ( is_string( $error['message'] ?? null ) ? $error['message'] : '' );
		// The log is public, so nothing shaped like a key and no control characters.
		$text = (string) preg_replace( [ '/sk-[A-Za-z0-9_-]+/', '/[^\x20-\x7E]+/' ], [ '[key]', ' ' ], $text );
		return $status . ' ' . substr( $text, 0, 200 );
	}

	/**
	 * Message requests seen so far, refused ones included.
	 *
	 * @since NEXT_VERSION
	 * @return int
	 */
	public function seen(): int {
		return $this->seen;
	}

	/**
	 * What the run spent, in one line for the public log.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public function line(): string {
		$state = $this->state();
		return sprintf(
			'model %s | %d message requests, %d model list requests | tokens input %d, output %d, stored read %d, stored 5 min %d, stored 1 h %d | budget used %d%% (%d of %d units) | hosts refused %s | requests Anthropic refused %s',
			[] === $state['models'] ? 'none' : implode( ', ', array_map( static fn( string $m ): string => (string) preg_replace( '/[^a-z0-9.-]/', '', $m ), $state['models'] ) ),
			$state['requests'],
			$state['lists'],
			$state['tokens']['input'],
			$state['tokens']['output'],
			$state['tokens']['cache_read'],
			$state['tokens']['cache_write_5m'],
			$state['tokens']['cache_write_1h'],
			(int) ceil( 100 * $state['used'] / $state['budget'] ),
			(int) ceil( $state['used'] ),
			$state['budget'],
			[] === $state['hosts_refused'] ? 'none' : implode( ', ', $state['hosts_refused'] ),
			[] === $state['errors'] ? 'none' : implode( ' / ', array_unique( $state['errors'] ) )
		);
	}

	/**
	 * What the run has done, for the stop, the verdict and the log.
	 *
	 * @since NEXT_VERSION
	 * @return array{stopped:string, hosts_refused:string[], models:string[], wrong_model:bool, requests:int, lists:int, errors:string[], tokens:array<string,int>, used:float, budget:int}
	 */
	public function state(): array {
		return [
			'stopped'       => $this->stopped,
			'hosts_refused' => $this->hosts_refused,
			'models'        => $this->answered,
			'wrong_model'   => $this->wrong_model,
			'requests'      => $this->requests,
			'lists'         => $this->lists,
			'errors'        => $this->errors,
			'tokens'        => $this->tokens,
			'used'          => $this->used,
			'budget'        => $this->budget,
		];
	}
}
