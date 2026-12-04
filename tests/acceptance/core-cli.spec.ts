import { test, expect } from '@playwright/test';
import { HUB_URL, deletePosts, randomWord, wp } from './helpers/wp';

test.describe( 'Loupe Search WP-CLI', () => {
	test( 'AC-10 the CLI reindexes, and a CLI-created post is searchable at once', async ( { page } ) => {
		test.setTimeout( 180_000 );
		// execFileSync throws on a non-zero exit code.
		expect( wp( HUB_URL, 'loupe-search', 'reindex' ) ).toContain( 'Success' );

		const word = randomWord( 'cli' );
		const id = Number( wp( HUB_URL, 'post', 'create', '--post_status=publish', `--post_title=Clinote ${ word }`, `--post_content=Created from WP-CLI with ${ word }.`, '--porcelain' ) );
		try {
			await page.goto( `?s=${ word }` );
			await expect( page.getByRole( 'main' ).getByRole( 'heading', { level: 2, name: `Clinote ${ word }` } ) ).toBeVisible();
		} finally {
			deletePosts( HUB_URL, [ id ] );
		}
	} );
} );
