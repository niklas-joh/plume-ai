<?php
/**
 * One request that is answered with the sections of a page.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\PageEdit\PageModelCall;
use Plume\PageKit\SectionList;
use Plume\Providers\ProviderFactory;
use Plume\Settings\ProviderSettings;
use Plume\Telemetry\Telemetry;
use Plume\Tiers\TierManager;
use Plume\Tools\ToolCall;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The model is offered one tool, which writes nothing: by default one that takes a list of
 * sections. It is asked through the provider chat would use.
 *
 * @since NEXT_VERSION
 */
final class PageRequest {

	/**
	 * Seconds to wait for a whole page to be written.
	 *
	 * @since NEXT_VERSION
	 */
	private const TIMEOUT = 120;

	/**
	 * Ask, and take the answer as the arguments of one tool.
	 *
	 * @since NEXT_VERSION
	 * @param string                    $system     Instructions.
	 * @param string                    $message    The one message.
	 * @param callable                  $check      As for PageModelCall::run(). Takes what the model sent.
	 * @param int                       $max_tokens Longest answer.
	 * @param array<string, mixed>      $metadata   Added to the usage record.
	 * @param array<string, mixed>|null $tool  The tool to answer with: `name`, `description` and `parameters`.
	 *                                         Null for the sections of a page.
	 * @param bool                      $default_model Whether to use the usual model, not the one chat is set to.
	 * @return array{result: mixed, credits: int}|array{text: string, credits: int}|\WP_Error
	 *         What PageModelCall::run() returns. An error with no `credits` in its data came before
	 *         the model was asked.
	 */
	public static function send( string $system, string $message, callable $check, int $max_tokens, array $metadata = [], ?array $tool = null, bool $default_model = false ): array|\WP_Error {
		$choice = PageModelCall::choose( new ProviderFactory( new ProviderSettings() ), TierManager::get_user_tier(), $default_model );
		if ( \is_wp_error( $choice ) ) {
			return $choice;
		}

		$tool ??= self::tool();

		return PageModelCall::run(
			$choice,
			[
				'system'     => $system,
				'message'    => $message,
				'tools'      => [ $tool ],
				'answer'     => $tool['name'],
				'max_tokens' => $max_tokens,
				'timeout'    => self::TIMEOUT,
				'metadata'   => $metadata + [
					'feature' => 'chat',
					'turn_id' => Telemetry::new_turn_id(),
					'surface' => ToolCall::surface(),
				],
			],
			$check
		);
	}

	/**
	 * The tool that takes a page.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $extra Further properties a caller asks for, none of them required.
	 * @return array<string, mixed>
	 */
	public static function tool( array $extra = [] ): array {
		$string = [ 'type' => 'string' ];

		return [
			'name'        => 'plan_page',
			'description' => 'Give the sections of the page.',
			'parameters'  => [
				'type'                 => 'object',
				'properties'           => [
					// `title` takes this tool out of strict mode: a section's schema is too complex for it.
					'sections' => SectionList::schema()['properties']['sections'] + [ 'title' => 'Sections' ],
					'to_check' => [
						'type'        => 'array',
						'description' => 'Up to 8 details the person still has to fill in.',
						'items'       => PageTools::check_item_schema(),
					],
				] + $extra,
				'required'             => [ 'sections' ],
				'additionalProperties' => false,
			],
		];
	}
}
