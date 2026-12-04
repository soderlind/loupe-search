import { test, expect } from '@playwright/test';
import { EN_TITLES, KEYWORD } from './helpers/wp';

const SEARCH = 'wp-json/loupe-search/v1/search';

test.describe( 'Loupe Search REST API', () => {
	test( 'AC-04 the public search route returns the English hits', async ( { request } ) => {
		const response = await request.get( SEARCH, { params: { q: KEYWORD, per_page: 50 } } );
		expect( response.status() ).toBe( 200 );
		const titles = ( await response.json() ).hits.map( ( h: { title: string } ) => h.title );
		expect( titles ).toEqual( expect.arrayContaining( EN_TITLES ) );
	} );

	test( 'AC-05 a missing or empty query is rejected with 400', async ( { request } ) => {
		const missing = await request.get( SEARCH );
		const emptyGet = await request.get( SEARCH, { params: { q: '' } } );
		const emptyPost = await request.post( SEARCH, { data: { q: '' } } );
		expect.soft( missing.status(), 'GET without q' ).toBe( 400 );
		expect.soft( emptyGet.status(), 'GET with q=' ).toBe( 400 );
		expect.soft( emptyPost.status(), 'POST with q ""' ).toBe( 400 );
	} );

	test( 'AC-06 index routes refuse anonymous visitors', async ( { request } ) => {
		const status = await request.get( 'wp-json/loupe-search/v1/index-status' );
		const reindex = await request.post( 'wp-json/loupe-search/v1/reindex-batch', { data: {} } );
		expect( [ 401, 403 ] ).toContain( status.status() );
		expect( [ 401, 403 ] ).toContain( reindex.status() );
	} );
} );
