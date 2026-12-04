import { test, expect } from '@playwright/test';
import { HUB_URL, KEYWORD, REMOTE_TITLE, createPage, deletePosts, state } from './helpers/wp';

test.describe( 'Cross-site Search', () => {
	test( 'AC-30 the hub search route returns hits from both sites', async ( { request } ) => {
		const response = await request.get( 'wp-json/loupe-cross-site/v1/search', { params: { q: KEYWORD, per_page: 50 } } );
		expect( response.status() ).toBe( 200 );
		const hits: { title: string; blog_id: number }[] = ( await response.json() ).hits;
		const { hubId, remoteId } = state();
		expect( hits.map( ( h ) => h.title ) ).toContain( REMOTE_TITLE );
		expect( hits.map( ( h ) => h.title ) ).toContain( 'Quillbrook Alder' );
		expect( new Set( hits.map( ( h ) => h.blog_id ) ) ).toEqual( new Set( [ hubId, remoteId ] ) );
	} );

	test( 'AC-31 the cross-site block shows results from both sites', async ( { page } ) => {
		const fixture = createPage( HUB_URL, 'Cross-site acceptance', '<!-- wp:loupe-cross-site/search /-->' );
		try {
			await page.goto( fixture.url );
			const search = page.getByRole( 'search' ).filter( { has: page.getByRole( 'combobox', { name: 'Sort by' } ) } );
			await search.getByRole( 'searchbox' ).fill( KEYWORD );
			await search.getByRole( 'searchbox' ).press( 'Enter' );
			await expect( search.getByRole( 'status' ) ).toContainText( `results for “${ KEYWORD }”` );
			await expect( search.getByRole( 'link', { name: 'Quillbrook Alder' } ) ).toBeVisible();
			// The remote hit ranks below the first page, so narrow to the remote site via its facet.
			await search.getByRole( 'checkbox', { name: /^Loupe acceptance -2 / } ).check();
			await expect( search.getByRole( 'link', { name: REMOTE_TITLE } ) ).toBeVisible();
		} finally {
			deletePosts( HUB_URL, [ fixture.id ] );
		}
	} );
} );
