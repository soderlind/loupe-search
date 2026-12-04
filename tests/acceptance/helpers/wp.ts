import { execFileSync } from 'node:child_process';
import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

const WP_ROOT = process.env.LS_WP_ROOT ?? path.join( os.homedir(), 'Sites/plugins/app/public' );
const WRAPPER = process.env.LS_WP_CLI ?? path.join( os.homedir(), '.agents/skills/wp-cli-local/scripts/wp' );

export const ORIGIN = 'http://plugins.local';
export const HUB_URL = `${ ORIGIN }/loupe-acc/`;
export const REMOTE_URL = `${ ORIGIN }/loupe-acc-2/`;
/** The block suite's subsite, used by the AC-40 regression run. */
export const BLOCK_URL = `${ ORIGIN }/loupe/`;

export const AUTH_DIR = path.join( __dirname, '../.auth' );
export const ADMIN_STATE = path.join( AUTH_DIR, 'admin.json' );
export const AUTHOR_STATE = path.join( AUTH_DIR, 'author.json' );
const AUTHOR_SECRET = path.join( AUTH_DIR, 'author-secret.json' );
const CROSS_SITE_STASH = path.join( AUTH_DIR, 'cross-site.json' );
const STATE_FILE = path.join( AUTH_DIR, 'state.json' );

export const KEYWORD = 'quillbrook';
export const EN_TITLES = [ 'Alder', 'Birch', 'Cedar', 'Dogwood', 'Elm', 'Fir', 'Ginkgo', 'Hazel', 'Ivy', 'Juniper', 'Larch', 'Author Note' ].map( ( n ) => `Quillbrook ${ n }` );
export const NB_TITLES = [ 'Quillbrook Bjørk', 'Quillbrook Gran' ];
export const PRIVATE_TITLE = 'Quillbrook Private Ledger';
export const AUTHOR_TITLE = 'Quillbrook Author Note';
export const REMOTE_TITLE = 'Quillbrook Remote';
export const AUTHOR_LOGIN = 'accauthor';

const CROSS_SITE_PLUGIN = 'loupe-cross-site-search';

/** Run WP-CLI against a site and return stdout without the wrapper's banner line. */
export function wp( url: string, ...args: string[] ): string {
	const out = execFileSync( 'bash', [ WRAPPER, `--url=${ url }`, ...args ], {
		cwd: WP_ROOT,
		encoding: 'utf8',
		stdio: [ 'ignore', 'pipe', 'pipe' ],
		timeout: 600_000,
	} );
	return out
		.split( '\n' )
		.filter( ( line ) => ! line.startsWith( '[plugins] wp ' ) )
		.join( '\n' )
		.trim();
}

/** Run PHP on a site; the code must echo its result. */
export function php( url: string, code: string ): string {
	return wp( url, 'eval', code );
}

/** Retry an index write that hit SQLite's "database table is locked" from a concurrent writer. */
function retryOnLock< T >( fn: () => T, attempts = 3 ): T {
	for ( let i = 1; ; i++ ) {
		try {
			return fn();
		} catch ( error ) {
			const message = String( ( error as { stdout?: string; stderr?: string } ).stdout ?? '' ) + String( ( error as { stderr?: string } ).stderr ?? '' );
			if ( i >= attempts || ! message.includes( 'database table is locked' ) ) {
				throw error;
			}
			Atomics.wait( new Int32Array( new SharedArrayBuffer( 4 ) ), 0, 0, 2_000 );
		}
	}
}

/** The Author's password: random, created once, kept in the gitignored .auth dir. */
export function authorPassword(): string {
	fs.mkdirSync( AUTH_DIR, { recursive: true } );
	if ( ! fs.existsSync( AUTHOR_SECRET ) ) {
		fs.writeFileSync( AUTHOR_SECRET, JSON.stringify( { password: crypto.randomBytes( 18 ).toString( 'base64url' ) } ), { mode: 0o600 } );
	}
	return JSON.parse( fs.readFileSync( AUTHOR_SECRET, 'utf8' ) ).password;
}

type State = { hubId: number; remoteId: number; scorePostId: number };

export function state(): State {
	return JSON.parse( fs.readFileSync( STATE_FILE, 'utf8' ) );
}

function blogId( url: string ): number {
	return Number( php( url, 'echo get_current_blog_id();' ) );
}

/** Create the dedicated subsites once; they are kept between runs. */
export function ensureSites(): void {
	const urls = wp( BLOCK_URL, 'site', 'list', '--field=url' ).split( '\n' );
	for ( const slug of [ 'loupe-acc', 'loupe-acc-2' ] ) {
		if ( ! urls.includes( `${ ORIGIN }/${ slug }/` ) ) {
			wp( BLOCK_URL, 'site', 'create', `--slug=${ slug }`, `--title=Loupe acceptance ${ slug }`, '--email=accauthor@example.test' );
		}
	}
}

export function clearSearchCache( url: string = HUB_URL ): void {
	php( url, 'global $wpdb; $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE \'%loupe\\\\_search\\\\_cache%\'"); wp_cache_flush(); echo "ok";' );
}

/** Seed the hub and the remote site, then rebuild the indexes when anything changed. */
export function seedSites(): void {
	const out = wp( HUB_URL, 'eval-file', path.join( __dirname, 'seed-hub.php' ), authorPassword() ).split( '\n' );
	const scorePostId = Number( out.find( ( l ) => l.startsWith( 'score_post:' ) )?.slice( 'score_post:'.length ) );
	if ( out.pop() === 'reindex' ) {
		wp( HUB_URL, 'loupe-search', 'reindex' );
		wp( HUB_URL, 'loupe-admin', 'reindex' );
	}
	clearSearchCache( HUB_URL );

	php( REMOTE_URL, `if ( ! is_plugin_active( 'loupe-search/loupe-search.php' ) ) { activate_plugin( 'loupe-search/loupe-search.php' ); }
		if ( ! get_posts( [ 'title' => '${ REMOTE_TITLE }', 'post_type' => 'post', 'numberposts' => 1, 'fields' => 'ids' ] ) ) {
			wp_insert_post( [ 'post_title' => '${ REMOTE_TITLE }', 'post_status' => 'publish', 'post_author' => get_user_by( 'login', 'per' )->ID, 'post_content' => 'The remote note mentions quillbrook on the second site.' ] );
		}
		echo 'ok';` );

	fs.writeFileSync( STATE_FILE, JSON.stringify( { hubId: blogId( HUB_URL ), remoteId: blogId( REMOTE_URL ), scorePostId } satisfies State ) );
}

type CrossSiteStash = { networkActive: boolean; settings: unknown };

function crossSiteNetworkActive(): boolean {
	return php( HUB_URL, `echo is_plugin_active_for_network( '${ CROSS_SITE_PLUGIN }/${ CROSS_SITE_PLUGIN }.php' ) ? 'yes' : 'no';` ) === 'yes';
}

function putCrossSiteSettings( settings: unknown ): void {
	const json = JSON.stringify( settings ).replace( /\\/g, '\\\\' ).replace( /'/g, "\\'" );
	php( HUB_URL, `$s = json_decode( '${ json }', true ); if ( null === $s ) { delete_site_option( 'loupe_cross_site_settings' ); } else { update_site_option( 'loupe_cross_site_settings', $s ); } echo 'ok';` );
}

/** Network-activate cross-site search for the run (allowlist: hub + remote), remembering the original state once. */
export function enableCrossSite(): void {
	const { hubId, remoteId } = state();
	if ( ! fs.existsSync( CROSS_SITE_STASH ) ) {
		const settings = JSON.parse( php( HUB_URL, 'echo wp_json_encode( get_site_option( "loupe_cross_site_settings", null ) );' ) || 'null' );
		fs.writeFileSync( CROSS_SITE_STASH, JSON.stringify( { networkActive: crossSiteNetworkActive(), settings } satisfies CrossSiteStash ) );
	}
	putCrossSiteSettings( { hub_blog_id: hubId, mode: 'allowlist', sites: [ hubId, remoteId ], language: 'en', post_types: [ 'post', 'page' ] } );
	if ( ! crossSiteNetworkActive() ) {
		wp( HUB_URL, 'plugin', 'activate', CROSS_SITE_PLUGIN, '--network' );
	}
	// `loupe-cross-site reindex` launches one child WP-CLI per site, and the children miss the
	// Local wrapper's php.ini (no database socket). Run the per-site worker directly instead.
	for ( const url of [ HUB_URL, REMOTE_URL ] ) {
		retryOnLock( () => wp( url, 'loupe-cross-site', 'reindex-site' ) );
	}
}

/** Remove this run's documents from the shared combined index and restore the original activation and settings. */
export function restoreCrossSite(): void {
	if ( ! fs.existsSync( CROSS_SITE_STASH ) ) {
		return;
	}
	const stash: CrossSiteStash = JSON.parse( fs.readFileSync( CROSS_SITE_STASH, 'utf8' ) );
	const { hubId, remoteId } = state();
	if ( crossSiteNetworkActive() ) {
		for ( const id of [ hubId, remoteId ] ) {
			wp( HUB_URL, 'loupe-cross-site', 'purge', `--site=${ id }` );
		}
	}
	putCrossSiteSettings( stash.settings );
	if ( ! stash.networkActive && crossSiteNetworkActive() ) {
		wp( HUB_URL, 'plugin', 'deactivate', CROSS_SITE_PLUGIN, '--network' );
	}
	fs.unlinkSync( CROSS_SITE_STASH );
}

/** Create a published page with the given block markup on a site. Returns its ID and URL. */
export function createPage( url: string, title: string, content: string ): { id: number; url: string } {
	const id = Number( wp( url, 'post', 'create', '--post_type=page', '--post_status=publish', `--post_title=${ title }`, `--post_content=${ content }`, '--porcelain' ) );
	return { id, url: wp( url, 'post', 'url', String( id ) ) };
}

export function deletePosts( url: string, ids: number[] ): void {
	if ( ids.length ) {
		wp( url, 'post', 'delete', ...ids.map( String ), '--force' );
	}
}

/** A random lowercase word that cannot collide with fixture text. */
export function randomWord( prefix: string ): string {
	const letters = 'bcdfghjkmnpqrstvwxz';
	return prefix + Array.from( crypto.randomBytes( 6 ), ( b ) => letters[ b % letters.length ] ).join( '' );
}
