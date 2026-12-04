import { test, expect } from '@playwright/test';
import { KEYWORD, NB_TITLES } from './helpers/wp';

test.describe( 'Multilingual', () => {
	test( 'AC-32 the Norwegian search page shows only Norwegian posts', async ( { page } ) => {
		await page.goto( `nb/?s=${ KEYWORD }` );
		// Post titles are linked h2s; the theme's "More posts" h2 has no link.
		const titles = page.getByRole( 'main' ).getByRole( 'heading', { level: 2 } ).filter( { has: page.getByRole( 'link' ) } );
		await expect( titles ).toHaveCount( 2 );
		expect( ( await titles.allInnerTexts() ).map( ( t ) => t.trim() ).sort() ).toEqual( [ ...NB_TITLES ].sort() );
	} );

	test( 'AC-33 the REST lang parameter scopes the search', async ( { request } ) => {
		const nb = await request.get( 'wp-json/loupe-search/v1/search', { params: { q: KEYWORD, lang: 'nb', per_page: 50 } } );
		expect( nb.status() ).toBe( 200 );
		expect( ( await nb.json() ).hits.map( ( h: { title: string } ) => h.title ).sort() ).toEqual( [ ...NB_TITLES ].sort() );

		const unknown = await request.get( 'wp-json/loupe-search/v1/search', { params: { q: KEYWORD, lang: 'xx' } } );
		expect( unknown.status() ).toBe( 200 );
	} );
} );
