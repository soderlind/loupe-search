import { test, expect, type Page } from '@playwright/test';
import { EN_TITLES, KEYWORD, NB_TITLES, PRIVATE_TITLE } from './helpers/wp';

/** Post titles in the theme's search results. */
function resultTitles( page: Page ) {
	// Post titles are linked h2s; the theme's "More posts" h2 has no link.
	return page.getByRole( 'main' ).getByRole( 'heading', { level: 2 } ).filter( { has: page.getByRole( 'link' ) } );
}

test.describe( 'Loupe Search front end', () => {
	test( 'AC-01 the search page shows the English results over two pages', async ( { page } ) => {
		await page.goto( `?s=${ KEYWORD }` );
		await expect( resultTitles( page ) ).toHaveCount( 10 );
		const first = await resultTitles( page ).allInnerTexts();

		await page.getByRole( 'link', { name: 'Next Page' } ).first().click();
		await expect( resultTitles( page ) ).toHaveCount( 2 );
		const seen = [ ...first, ...( await resultTitles( page ).allInnerTexts() ) ].map( ( t ) => t.trim() );

		expect( seen.sort() ).toEqual( [ ...EN_TITLES ].sort() );
		for ( const hidden of [ ...NB_TITLES, PRIVATE_TITLE ] ) {
			expect( seen ).not.toContain( hidden );
		}
	} );

	test( 'AC-02 a typo still finds the posts', async ( { page } ) => {
		await page.goto( '?s=quilbrook' );
		await expect( resultTitles( page ).first() ).toBeVisible();
		await expect( resultTitles( page ).filter( { hasText: 'Quillbrook Alder' } ) ).toHaveCount( 1 );
	} );

	test( 'AC-03 a query without matches shows the no-results text', async ( { page } ) => {
		await page.goto( '?s=xyzzyplugh' );
		await expect( page.getByText( 'Sorry, but nothing was found.' ) ).toBeVisible();
		await expect( resultTitles( page ) ).toHaveCount( 0 );
	} );
} );
