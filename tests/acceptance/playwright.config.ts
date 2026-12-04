import { defineConfig, devices } from '@playwright/test';
import path from 'node:path';
import { ADMIN_STATE, HUB_URL } from './helpers/wp';

// The Local site is already running, so there is no webServer. Tests share WordPress
// state (indexes, options, the network), so they run serially.
export default defineConfig( {
	testDir: __dirname,
	fullyParallel: false,
	workers: 1,
	retries: 0,
	timeout: 60_000,
	expect: { timeout: 10_000 },
	reporter: [ [ 'list' ] ],
	outputDir: path.join( __dirname, '../../test-results' ),
	use: {
		...devices[ 'Desktop Chrome' ],
		baseURL: HUB_URL,
		locale: 'en-US',
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
	},
	projects: [
		{ name: 'setup', testMatch: /global\.setup\.ts/, teardown: 'teardown' },
		{ name: 'teardown', testMatch: /global\.teardown\.ts/ },
		{
			name: 'visitor',
			testMatch: /(core-frontend|core-rest|cross-site|multilingual)\.spec\.ts/,
			dependencies: [ 'setup' ],
		},
		{
			name: 'admin',
			testMatch: /(core-admin|core-cli|admin-search|addons)\.spec\.ts/,
			dependencies: [ 'setup' ],
			use: { storageState: ADMIN_STATE },
		},
		{
			// Runs the block plugin's own suite. Listed last so the single worker runs it last;
			// it does not depend on the other projects, so their failures do not skip it.
			name: 'regression',
			testMatch: /regression\.spec\.ts/,
			dependencies: [ 'setup' ],
		},
	],
} );
