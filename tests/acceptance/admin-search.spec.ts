import { test, expect } from '@playwright/test';
import { AUTHOR_STATE, AUTHOR_TITLE, KEYWORD, PRIVATE_TITLE } from './helpers/wp';

test.describe( 'Admin Search', () => {
	test( 'AC-20 the admin-bar modal finds posts, including private ones', async ( { page } ) => {
		await page.goto( 'wp-admin/' );
		await page.getByRole( 'menuitem', { name: 'Loupe Search' } ).click();
		const dialog = page.getByRole( 'dialog', { name: 'Loupe Search' } );
		await dialog.getByRole( 'searchbox', { name: 'Search admin content' } ).fill( KEYWORD );
		await dialog.getByRole( 'button', { name: 'Search', exact: true } ).click();
		await expect( dialog.getByText( '15 total matches' ) ).toBeVisible();
		// Ranking ties decide which of the two pages holds the private post.
		const privateLink = dialog.getByRole( 'link', { name: PRIVATE_TITLE } );
		if ( ! ( await privateLink.isVisible() ) ) {
			await dialog.getByRole( 'button', { name: 'Next' } ).click();
			await expect( dialog.getByText( 'Page 2 of 2' ) ).toBeVisible();
		}
		await expect( privateLink ).toBeVisible();
	} );

	test.describe( 'as the Author', () => {
		test.use( { storageState: AUTHOR_STATE } );

		test( 'AC-21 (Author) the Posts search hides the admin\'s private post', async ( { page } ) => {
			await page.goto( `wp-admin/edit.php?s=${ KEYWORD }` );
			const table = page.getByRole( 'table' );
			await expect( table ).toContainText( AUTHOR_TITLE );
			await expect( table ).not.toContainText( PRIVATE_TITLE );
		} );
	} );

	test( 'AC-21 (Admin) the Posts search shows the admin\'s private post', async ( { page } ) => {
		await page.goto( `wp-admin/edit.php?s=${ KEYWORD }` );
		await expect( page.getByRole( 'table' ) ).toContainText( PRIVATE_TITLE );
	} );

	test( 'AC-22 the Published filter with a search hides the private post', async ( { page } ) => {
		await page.goto( 'wp-admin/edit.php' );
		await page.getByRole( 'link', { name: /^Published/ } ).click();
		await page.getByRole( 'searchbox', { name: 'Search Posts' } ).fill( KEYWORD );
		await page.getByRole( 'button', { name: 'Search Posts' } ).click();
		const table = page.getByRole( 'table' );
		await expect( table ).toContainText( 'Quillbrook Alder' );
		await expect( table ).not.toContainText( PRIVATE_TITLE );
	} );

	test( 'AC-23 a Posts search without matches shows "No posts found."', async ( { page } ) => {
		await page.goto( 'wp-admin/edit.php?s=xyzzyplugh' );
		await expect( page.getByRole( 'table' ) ).toContainText( 'No posts found.' );
	} );
} );
