import { test, expect } from '@playwright/test';
import { spawnSync } from 'node:child_process';
import path from 'node:path';
import { BLOCK_URL, php, wp } from './helpers/wp';

const BLOCK_PLUGIN_DIR = path.resolve( __dirname, '../../../loupe-search-block' );
const ADMIN_SEARCH = 'wp-loupe-admin-search/wp-loupe-admin-search.php';

test.describe( 'Regression', () => {
	test( 'AC-40 the Search Block suite passes with every add-on active', () => {
		test.setTimeout( 900_000 );
		const wasActive = php( BLOCK_URL, `echo is_plugin_active( '${ ADMIN_SEARCH }' ) ? 'yes' : 'no';` ) === 'yes';
		if ( ! wasActive ) {
			// Skip the plugin while toggling it so a fatal in it cannot block cleanup.
			wp( BLOCK_URL, 'plugin', 'activate', 'wp-loupe-admin-search', '--skip-plugins=wp-loupe-admin-search' );
		}
		try {
			const run = spawnSync( 'npm', [ 'run', 'test:acceptance', '--', '--reporter=line' ], {
				cwd: BLOCK_PLUGIN_DIR,
				encoding: 'utf8',
				timeout: 840_000,
			} );
			const output = `${ run.stdout ?? '' }${ run.stderr ?? '' }`;
			// Attach the summary lines so a failure shows which block criteria broke.
			test.info().annotations.push( { type: 'block suite', description: output.split( '\n' ).filter( ( l ) => /passed|failed|flaky|skipped|AC-\d+/.test( l ) ).slice( -40 ).join( '\n' ) } );
			expect( run.status, output.slice( -4_000 ) ).toBe( 0 );
		} finally {
			if ( ! wasActive ) {
				wp( BLOCK_URL, 'plugin', 'deactivate', 'wp-loupe-admin-search', '--skip-plugins=wp-loupe-admin-search' );
			}
		}
	} );
} );
