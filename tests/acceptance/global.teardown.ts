import { test as teardown } from '@playwright/test';
import { restoreCrossSite } from './helpers/wp';

teardown( 'restore cross-site activation and settings', () => {
	teardown.setTimeout( 300_000 );
	restoreCrossSite();
} );
