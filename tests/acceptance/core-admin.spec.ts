import { test, expect, devices, type APIRequestContext } from '@playwright/test';
import { EN_TITLES, HUB_URL, KEYWORD, clearSearchCache, php, randomWord, state, wp } from './helpers/wp';

const SETTINGS = 'wp-admin/options-general.php?page=loupe-search';

async function englishTotal( request: APIRequestContext ): Promise< number > {
	const response = await request.get( `${ HUB_URL }wp-json/loupe-search/v1/search`, { params: { q: KEYWORD, lang: 'en' } } );
	expect( response.status() ).toBe( 200 );
	return ( await response.json() ).pagination.total;
}

test.describe( 'Loupe Search admin', () => {
	test( 'AC-07 the settings tabs are in order, with Add-ons last if present', async ( { page } ) => {
		await page.goto( SETTINGS );
		const tabs = ( await page.getByRole( 'navigation' ).filter( { has: page.getByRole( 'link', { name: 'Fields', exact: true } ) } ).getByRole( 'link' ).allInnerTexts() ).map( ( t ) => t.trim() );
		expect( tabs.slice( 0, 4 ) ).toEqual( [ 'Dashboard', 'Fields', 'Search Behavior', 'Search insights' ] );
		if ( tabs.includes( 'Add-ons' ) ) {
			expect( tabs.at( -1 ) ).toBe( 'Add-ons' );
		}
	} );

	test( 'AC-08 unticking a post type persists after reload', async ( { page } ) => {
		test.setTimeout( 180_000 );
		page.on( 'dialog', ( dialog ) => dialog.accept() );
		const pages = page.getByRole( 'group', { name: 'Select Post Types' } ).getByRole( 'checkbox', { name: /^Pages/ } );
		try {
			await page.goto( `${ SETTINGS }&tab=fields` );
			await expect( pages ).toBeChecked();
			await pages.uncheck();
			await page.getByRole( 'button', { name: 'Save Changes' } ).click();
			await page.waitForLoadState( 'load' );
			await page.goto( `${ SETTINGS }&tab=fields` );
			await expect( pages ).not.toBeChecked();
		} finally {
			php( HUB_URL, 'update_option( "loupe_search_custom_post_types", [ "loupe_search_post_type_field" => [ "post", "page" ] ] ); echo "ok";' );
			wp( HUB_URL, 'loupe-search', 'reindex', '--post-types=page' );
			clearSearchCache();
		}
	} );

	test( 'AC-09 the Reindex button completes and search keeps working', async ( { page } ) => {
		test.setTimeout( 180_000 );
		page.on( 'dialog', ( dialog ) => dialog.accept() );
		await page.goto( `${ SETTINGS }&tab=dashboard` );
		await page.getByRole( 'button', { name: 'Reindex now' } ).click();
		await expect( page.getByText( 'Reindex completed successfully!' ) ).toBeVisible( { timeout: 120_000 } );
		clearSearchCache();
		expect( await englishTotal( page.request ) ).toBe( EN_TITLES.length );
	} );

	test( 'AC-11 visitor searches appear in Search insights; admin searches do not', async ( { page, browser } ) => {
		const visitorWord = randomWord( 'visit' );
		const adminWord = randomWord( 'admin' );
		const visitor = await browser.newContext( { ...devices[ 'Desktop Chrome' ], storageState: { cookies: [], origins: [] } } );
		try {
			const visitorPage = await visitor.newPage();
			await visitorPage.goto( `${ HUB_URL }?s=${ visitorWord }` );
			await expect( visitorPage.getByText( 'Sorry, but nothing was found.' ) ).toBeVisible();
		} finally {
			await visitor.close();
		}
		await page.goto( `?s=${ adminWord }` );
		await expect( page.getByText( 'Sorry, but nothing was found.' ) ).toBeVisible();

		await page.goto( 'wp-admin/index.php?page=loupe-search-insights' );
		const row = page.getByRole( 'row', { name: new RegExp( `^${ visitorWord } ` ) } ).first();
		await expect( row ).toBeVisible();
		expect( Number( ( await row.getByRole( 'cell' ).nth( 1 ).innerText() ).trim() ) ).toBeGreaterThanOrEqual( 1 );
		await expect( page.getByRole( 'cell', { name: adminWord, exact: true } ) ).toHaveCount( 0 );
	} );

	test( 'AC-12 a field whose type changed does not block saving or search', async ( { page } ) => {
		const { scorePostId } = state();
		try {
			wp( HUB_URL, 'post', 'meta', 'update', String( scorePostId ), 'acc_score', '[1,2]', '--format=json' );
			const nonce = await ( await page.request.get( 'wp-admin/admin-ajax.php?action=rest-nonce' ) ).text();
			const saved = await page.request.post( `wp-json/wp/v2/posts/${ scorePostId }`, {
				headers: { 'X-WP-Nonce': nonce },
				data: { title: 'Ashgrove Score' },
			} );
			expect( saved.status() ).toBe( 200 );
			clearSearchCache();
			expect( await englishTotal( page.request ) ).toBe( EN_TITLES.length );
		} finally {
			wp( HUB_URL, 'post', 'meta', 'update', String( scorePostId ), 'acc_score', '50' );
			wp( HUB_URL, 'post', 'update', String( scorePostId ), '--post_title=Ashgrove Score' );
			clearSearchCache();
		}
	} );
} );
