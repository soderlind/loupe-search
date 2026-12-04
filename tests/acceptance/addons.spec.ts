import { test, expect } from '@playwright/test';
import { ORIGIN } from './helpers/wp';

const ADDONS = [ 'Loupe Search Block', 'Loupe Semantic Search', 'Loupe Search Multilingual' ];

test.describe( 'Add-ons manager', () => {
	test( 'AC-34 the network Add-ons page lists the catalogued add-ons as installed', async ( { page } ) => {
		await page.goto( `${ ORIGIN }/wp-admin/network/plugins.php?page=loupe-search-addons` );
		await expect( page.getByRole( 'heading', { level: 1, name: 'Loupe Search Add-ons' } ) ).toBeVisible();
		for ( const title of ADDONS ) {
			await expect( page.getByRole( 'heading', { level: 3, name: title } ) ).toBeVisible();
		}
		await expect( page.getByRole( 'heading', { level: 3 } ) ).toHaveCount( ADDONS.length );
		await expect( page.getByText( /Version \d+\.\d+\.\d+, / ) ).toHaveCount( ADDONS.length );
		await expect( page.getByText( 'Not installed' ) ).toHaveCount( 0 );
	} );
} );
