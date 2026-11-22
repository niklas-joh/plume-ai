<?php
/**
 * Server-rendered twin of the shared React page header.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prints the shared Plume page header (logo, brand, the screen's one <h1>
 * and an optional description) for screens rendered in PHP.
 *
 * PHP twin of src/shared/PageHeader.jsx (non-compact, no actions) and the
 * colour variant of src/shared/PlumeLogo.jsx, for server-rendered screens
 * such as the Upgrade page. The markup must stay identical so
 * src/shared/page-header.css styles both; drift in the logo paths, gradient
 * stops or class names is caught by tests/js/designParity.test.js.
 *
 * @since NEXT_VERSION
 */
class PageHeader {

	/**
	 * Path of the main feather body; a byte-identical copy of BODY_PATH in
	 * src/shared/plume-logo-paths.js.
	 *
	 * @since NEXT_VERSION
	 */
	public const BODY_PATH = 'M164 798.1C164 789.1 204.2 710.7 224.5 680C227.9 674.8 233.3 666.5 236.5 661.5C242.9 651.4 259.6 628 269.8 614.8C291.5 586.6 296.1 580.7 302.5 572.9C306.3 568.2 313.4 559.4 318.2 553.4C327.6 541.6 343.3 523.1 360 504.2C365.8 497.7 375.1 487 380.7 480.4C386.3 473.9 395.9 462.9 402.1 456C408.2 449.1 418.7 437.2 425.4 429.5C432.1 421.7 442.9 409.1 449.5 401.5C456.2 393.8 462.7 386.1 464 384.4C465.4 382.7 470.8 376.2 476 369.9C496.3 345.7 503.6 336.3 502.8 335.4C501.5 334.2 352.5 490.6 335 511.6C333.1 513.9 324.3 524 315.5 534.1C306.7 544.2 298.1 554 296.5 556C294.9 558.1 290.5 563.2 286.9 567.6C277.4 579 255.1 608.5 240.5 629C235.7 635.9 229.2 645 226.2 649.2C220.2 657.6 217.3 659.3 218.4 653.8C221.6 638.3 222.2 628.4 220.9 614.5C219.1 596.3 219.1 548.6 220.9 536.5C226.1 500.3 233.3 475.8 247 447.2C252.7 435.3 265.4 413.5 269 409.5C269.9 408.4 273.1 403.9 276 399.5C288 381.1 290.2 381.7 284.1 401.6C275.2 430.9 275.2 445.5 284 499.6C284.6 503 285.1 508.6 285.1 512.1C285.7 541.4 291.2 513.8 293 472.5C297.4 375.2 318.4 332.8 393 270C418.9 248.3 423 246.5 416.9 259.8C409.5 276 407.4 282 402.9 299C399.3 313.1 397.9 324.9 397.9 340C398 352.8 399.6 380 400.4 380.8C401.1 381.4 403 376.4 403 374.1C403 370.4 410.3 328.8 413.1 316.8C425.5 262.9 453.3 227 514.5 185.5C596.1 130.2 633.9 94.9 655 54.5C661.6 41.9 662.3 41.1 664.8 43.4C669.5 47.6 684 91.1 688.8 115.5C690.8 125.2 691.6 130.8 694.2 149.5C695.7 160.3 695.7 198.9 694.2 205.7C693.6 208.3 692.6 214.6 692 219.5C684.5 275.5 654 330.3 610.7 365.1C586.3 384.7 565.5 396.4 510.5 421C487.5 431.3 482.7 435 496.2 431.9C557.9 418.2 601.9 397.5 639.1 364.8C652.1 353.4 651.9 356.3 638 384.2C606.9 446.3 569.6 491.7 530.8 514.5C496.9 534.5 475.9 542.3 420 555.5C395.3 561.3 357 575.1 357 578.2C357 578.7 357.8 578.9 358.8 578.6C360.6 578.1 370.8 575.9 380 574.1C385.5 573.1 396.6 572 422.5 570C443.4 568.4 445 568.2 459.3 564.5C480.1 559.2 493.5 554.5 507.8 547.4C527.4 537.7 526.8 539.3 502.1 564.1C470.6 595.7 435 619.4 396 635C371.3 644.9 363.8 647.1 315.5 659C256.3 673.6 251 678 237.5 722.3C234.1 733.2 233.5 734.4 229.2 738.4C226.6 740.8 219.1 747.7 212.5 753.7C205.9 759.8 193.1 772.3 184 781.4C166.2 799.4 164 801.3 164 798.1Z';

	/**
	 * Path of the highlight facet; a byte-identical copy of FACET_PATH in
	 * src/shared/plume-logo-paths.js.
	 *
	 * @since NEXT_VERSION
	 */
	public const FACET_PATH = 'M332.7 600.3C332.3 600 332 599.1 332 598.4C332 595.9 359.4 539.4 363.5 533.5C389 496.4 540.8 288.6 562.9 260.5C590.3 225.6 590.3 225.6 615.5 172.5C640.7 119.5 640.7 119.5 650.5 82C660.6 43 661.5 40.4 664.8 43.4C669.5 47.6 684 91.1 688.8 115.5C690.8 125.2 691.6 130.8 694.2 149.5C695.7 160.3 695.7 198.9 694.2 205.7C693.6 208.3 692.6 214.6 692 219.5C684.5 275.5 654 330.3 610.7 365.1C586.3 384.7 565.5 396.4 510.5 421C487.5 431.3 482.7 435 496.2 431.9C557.9 418.2 601.9 397.5 639.1 364.8C652.1 353.4 651.9 356.3 638 384.2C606.9 446.3 569.6 491.7 530.8 514.5C496.9 534.5 475.9 542.3 420 555.5C395.3 561.3 357 575.1 357 578.2C357 578.7 357.8 578.9 358.8 578.6C360.6 578.1 370.8 575.9 380 574.1C385.5 573.1 396.6 572 422.5 570C443.4 568.4 445 568.2 459.3 564.5C479.8 559.3 493.4 554.5 507 547.7C513.9 544.3 519.8 541.4 520.2 541.2C530.2 536.6 492.8 575.2 472.1 590.9L458.8 601L396.1 601C361.6 601 333 600.7 332.7 600.3Z';

	/**
	 * Per-request counter for the gradient ids, so two headers on one page
	 * never reference each other's gradients (the React logo uses useId()
	 * for the same reason).
	 *
	 * @var int
	 */
	private static int $instance = 0;

	/**
	 * Print the page header.
	 *
	 * Core admin notices are printed before the page callback runs, so they
	 * appear above this header, as on the React screens.
	 *
	 * @since NEXT_VERSION
	 * @param string $title       Screen name, already translated. The screen's only <h1>.
	 * @param string $description Optional one-line description, already translated.
	 * @return void
	 */
	public static function render( string $title, string $description = '' ): void {
		++self::$instance;
		$body_id  = 'plume-logo-a-php-' . self::$instance;
		$facet_id = 'plume-logo-b-php-' . self::$instance;
		?>
		<header class="plume-page-header">
			<svg class="plume-logo" viewBox="0 0 866 866" fill="none" aria-hidden="true" focusable="false">
				<defs>
					<linearGradient id="<?php echo esc_attr( $body_id ); ?>" gradientUnits="userSpaceOnUse" x1="190" y1="780" x2="640" y2="90">
						<stop offset="0" stop-color="#0c3f67" />
						<stop offset=".45" stop-color="#14608a" />
						<stop offset="1" stop-color="#2796ad" />
					</linearGradient>
					<linearGradient id="<?php echo esc_attr( $facet_id ); ?>" gradientUnits="userSpaceOnUse" x1="650" y1="90" x2="420" y2="560">
						<stop offset="0" stop-color="#2dd4de" />
						<stop offset=".5" stop-color="#29a3b9" />
						<stop offset=".85" stop-color="#1f86a6" stop-opacity=".55" />
						<stop offset="1" stop-color="#1b6e92" stop-opacity="0" />
					</linearGradient>
				</defs>
				<path fill="url(#<?php echo esc_attr( $body_id ); ?>)" fill-rule="evenodd" d="<?php echo esc_attr( self::BODY_PATH ); ?>" />
				<path fill="url(#<?php echo esc_attr( $facet_id ); ?>)" d="<?php echo esc_attr( self::FACET_PATH ); ?>" />
			</svg>
			<div class="plume-page-header__text">
				<?php // Product name, deliberately not translated; outside the h1. ?>
				<span class="plume-page-header__brand">Plume</span>
				<h1 class="plume-page-header__title"><?php echo esc_html( $title ); ?></h1>
				<?php if ( '' !== $description ) : ?>
					<p class="plume-page-header__description"><?php echo esc_html( $description ); ?></p>
				<?php endif; ?>
			</div>
		</header>
		<?php
	}
}
