<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Admin;

/**
 * Shared "what this month produced" breakdown fixture for the admin render tests.
 *
 * Both TierStatusPageTest and UsageWidgetTest assert on the same cached breakdown
 * (12 drafts, 30 SEO suggestions, 9 hidden images), so the fixture lives here as a
 * single source of truth rather than being copied byte-for-byte into each file.
 */
trait ProducedBreakdownFixture {

	/**
	 * A cached breakdown for $month: 12 drafts, 30 SEO suggestions, 9 images (hidden).
	 *
	 * @param string|null $month Month key; defaults to the current UTC month.
	 * @return array<string, mixed>
	 */
	private function breakdown( ?string $month = null ): array {
		return [
			'months' => [
				[
					'month'    => $month ?? gmdate( 'Y-m' ),
					'recorded' => true,
					'features' => [
						'chat'      => [
							'credits' => 0,
							'actions' => 0,
						],
						'generator' => [
							'credits' => 60,
							'actions' => 12,
						],
						'seo'       => [
							'credits' => 30,
							'actions' => 30,
						],
						'images'    => [
							'credits' => 9,
							'actions' => 9,
						],
					],
					'total'    => [
						'credits' => 99,
						'actions' => 51,
					],
				],
			],
		];
	}
}
