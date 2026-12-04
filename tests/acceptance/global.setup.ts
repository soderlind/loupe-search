import { test as setup, expect } from '@playwright/test';
import fs from 'node:fs';
import { ADMIN_STATE, AUTHOR_LOGIN, AUTHOR_STATE, AUTH_DIR, HUB_URL, authorPassword, enableCrossSite, ensureSites, seedSites } from './helpers/wp';

setup.describe.configure( { mode: 'serial' } );

setup( 'create the subsites and seed fixtures', () => {
	setup.setTimeout( 600_000 );
	fs.mkdirSync( AUTH_DIR, { recursive: true } );
	ensureSites();
	seedSites();
} );

setup( 'network-activate cross-site search for the run', () => {
	setup.setTimeout( 600_000 );
	enableCrossSite();
} );

// Local's one-click admin login; no passwords.
setup( 'log in as the Local one-click admin', async ( { page } ) => {
	await page.goto( 'http://plugins.local/wp-admin/?localwp_auto_login=1' );
	await page.goto( `${ HUB_URL }wp-admin/` );
	await expect( page.locator( '#wpadminbar' ) ).toContainText( 'per' );
	await page.context().storageState( { path: ADMIN_STATE } );
} );

setup( 'log in as the Author', async ( { page } ) => {
	await page.goto( `${ HUB_URL }wp-login.php` );
	await page.getByLabel( 'Username or Email Address' ).fill( AUTHOR_LOGIN );
	await page.getByLabel( 'Password', { exact: true } ).fill( authorPassword() );
	await page.getByRole( 'button', { name: 'Log In' } ).click();
	await expect( page.locator( '#wpadminbar' ) ).toContainText( 'Acc Author' );
	await page.context().storageState( { path: AUTHOR_STATE } );
} );
