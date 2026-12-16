// playwright.config.visual.js
// PR screenshot capture (review aid, not a pass/fail check). Kept apart from
// playwright.config.js so the normal suite, its globalSetup, retries and
// report folder are untouched. Run with: npm run test:e2e:screens
const { defineConfig, devices } = require( '@playwright/test' );

const OUT = '.artifacts/screenshots/ci';

module.exports = defineConfig( {
	testDir: './tests/E2E/playwright/visual',
	testMatch: 'screens.spec.js',
	timeout: 45_000,
	// A retry would hide flakiness, and a missing shot is reported, not fatal.
	retries: 0,
	// Both the PR capture and baseline jobs use this config, each on its own
	// runner, so three workers fit. If shots start failing for time, go back to 2.
	workers: process.env.CI ? 3 : undefined,
	fullyParallel: true,
	forbidOnly: !! process.env.CI,
	globalSetup:
		require.resolve( './tests/E2E/playwright/visual/visual-setup.js' ),
	outputDir: `${ OUT }/.test-results`,
	reporter: [
		[ 'list' ],
		[ 'json', { outputFile: `${ OUT }/results.json` } ],
	],
	use: {
		baseURL: process.env.WP_BASE_URL || 'http://localhost:8888',
		headless: true,
		launchOptions: {
			// Two switches that remove rendering differences between runs:
			// - disable-skia-runtime-opts: Chromium's software drawing can pick a
			//   faster code path by processor model, which may move edge pixels of
			//   text by a few levels between runners (one pixel on a heading, #1534).
			// - disable-lcd-text: Chromium draws text with coloured edges (LCD
			//   smoothing) on some layers and plain grey smoothing on others. The
			//   editor's Preview and Schedule buttons came out grey in the baseline
			//   and coloured on #1541, which that PR cannot cause.
			// Both make every run draw the same way. If lone pixels still show up,
			// the env note in the PR comment says whether the processor differed.
			args: [ '--disable-skia-runtime-opts', '--disable-lcd-text' ],
		},
		storageState: `${ OUT }/.auth.json`,
		locale: 'en-GB',
		timezoneId: 'UTC',
		colorScheme: 'light',
		reducedMotion: 'reduce',
		screenshot: 'off',
		video: 'off',
		trace: 'off',
	},
	projects: [
		{
			name: 'desktop',
			// Runs the tests tagged @desktop (see screens.spec.js).
			grep: /@desktop/,
			use: {
				...devices[ 'Desktop Chrome' ],
				viewport: { width: 1440, height: 900 },
				deviceScaleFactor: 1,
			},
		},
		{
			// Chromium at an iPhone-13-sized viewport. Not devices['iPhone 13'],
			// which defaults to WebKit — neither cached nor installed in CI.
			name: 'phone',
			grep: /@phone/,
			use: {
				...devices[ 'Desktop Chrome' ],
				viewport: { width: 390, height: 844 },
				deviceScaleFactor: 2,
				isMobile: true,
				hasTouch: true,
			},
		},
	],
} );
