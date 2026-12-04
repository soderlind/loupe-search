<?php
/**
 * Seed the hub subsite (/loupe-acc/) for the Loupe Search acceptance suite. Idempotent.
 *
 * Run with: wp --url=<hub> eval-file seed-hub.php <author-password>
 * Prints "reindex" on the last line when fixtures or settings changed, else "unchanged".
 *
 * @var array $args Positional arguments from wp eval-file.
 */

$password = (string) ( $args[ 0 ] ?? '' );
if ( '' === $password ) {
	WP_CLI::error( 'Pass the Author password as the first argument.' );
}

$changed = false;

// Plugins: Loupe Search and every per-site add-on. Semantic needs the AI plugin first.
foreach ( [ 'polylang', 'ai', 'loupe-search', 'loupe-search-block', 'wp-loupe-admin-search', 'loupe-search-multilingual', 'loupe-semantic-search' ] as $slug ) {
	$file = $slug . '/' . ( 'ai' === $slug ? 'ai.php' : ( 'wp-loupe-admin-search' === $slug ? 'wp-loupe-admin-search.php' : $slug . '.php' ) );
	if ( ! is_plugin_active( $file ) ) {
		$result = activate_plugin( $file );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( "Could not activate {$file}: " . $result->get_error_message() );
		}
		$changed = true;
	}
}

// Keyword search keeps result counts deterministic; semantic hits would depend on embeddings.
$semantic = get_option( 'loupe_semantic_settings', [] );
$semantic = is_array( $semantic ) ? $semantic : [];
if ( false !== ( $semantic[ 'hybrid_frontend' ] ?? null ) || false !== ( $semantic[ 'hybrid_rest' ] ?? null ) ) {
	$semantic[ 'hybrid_frontend' ] = false;
	$semantic[ 'hybrid_rest' ]     = false;
	remove_all_filters( 'sanitize_option_loupe_semantic_settings' );
	remove_all_actions( 'update_option_loupe_semantic_settings' );
	update_option( 'loupe_semantic_settings', $semantic );
}

// Polylang: English (default) and Norwegian Bokmål.
if ( ! function_exists( 'PLL' ) || ! isset( PLL()->model ) ) {
	WP_CLI::error( 'Polylang is not loaded.' );
}
foreach ( [ 'en_US', 'nb_NO' ] as $order => $locale ) {
	$slug = 'en_US' === $locale ? 'en' : 'nb';
	if ( ! PLL()->model->get_language( $slug ) ) {
		$added = PLL()->model->languages->add( [ 'locale' => $locale, 'slug' => $slug, 'term_group' => $order ] );
		if ( is_wp_error( $added ) ) {
			WP_CLI::error( "Could not add {$locale}: " . $added->get_error_message() );
		}
		PLL()->model->clean_languages_cache();
		$changed = true;
	}
}
if ( 'en' !== pll_default_language() ) {
	WP_CLI::error( 'Polylang default language must be English; got ' . var_export( pll_default_language(), true ) );
}

// Loupe Search: index posts and pages; fields the criteria rely on.
$types = [ 'loupe_search_post_type_field' => [ 'post', 'page' ] ];
if ( get_option( 'loupe_search_custom_post_types' ) != $types ) {
	update_option( 'loupe_search_custom_post_types', $types );
	$changed = true;
}
$field  = static fn( float $weight, bool $filterable = false, bool $sortable = false ): array => [
	'indexable'      => true,
	'weight'         => $weight,
	'filterable'     => $filterable,
	'sortable'       => $sortable,
	'sort_direction' => 'desc',
];
$fields = [
	'post' => [
		'post_title'   => $field( 2.0, false, true ),
		'post_content' => $field( 1.0 ),
		'post_excerpt' => $field( 1.0 ),
		'post_date'    => $field( 1.0, true, true ),
		'acc_score'    => $field( 1.0, true, true ),
	],
	'page' => [
		'post_title'   => $field( 2.0, false, true ),
		'post_content' => $field( 1.0 ),
		'post_date'    => $field( 1.0, true, true ),
	],
];
if ( get_option( 'loupe_search_fields' ) != $fields ) {
	update_option( 'loupe_search_fields', $fields );
	$changed = true;
}

$insights = [ 'enabled' => true, 'retention_days' => 30 ];
if ( get_option( 'loupe_search_insights' ) != $insights ) {
	update_option( 'loupe_search_insights', $insights );
}

// The Author actor.
$author = get_user_by( 'login', 'accauthor' );
if ( ! $author ) {
	$author_id = wp_insert_user( [ 'user_login' => 'accauthor', 'user_email' => 'accauthor@example.test', 'user_pass' => $password, 'role' => 'author', 'display_name' => 'Acc Author' ] );
	if ( is_wp_error( $author_id ) ) {
		WP_CLI::error( $author_id->get_error_message() );
	}
	$changed = true;
} else {
	$author_id = (int) $author->ID;
	if ( ! wp_check_password( $password, $author->user_pass, $author_id ) ) {
		wp_set_password( $password, $author_id );
	}
}
if ( ! is_user_member_of_blog( $author_id ) ) {
	add_user_to_blog( get_current_blog_id(), $author_id, 'author' );
}
$per = get_user_by( 'login', 'per' );
if ( ! $per ) {
	WP_CLI::error( "The admin user 'per' is missing." );
}

// Title suffix, language, status, author. 12 English published, 2 Norwegian, 1 private.
$fixtures = [];
foreach ( [ 'Alder', 'Birch', 'Cedar', 'Dogwood', 'Elm', 'Fir', 'Ginkgo', 'Hazel', 'Ivy', 'Juniper', 'Larch' ] as $name ) {
	$fixtures[] = [ $name, 'en', 'publish', (int) $per->ID ];
}
$fixtures[] = [ 'Author Note', 'en', 'publish', $author_id ];
$fixtures[] = [ 'Bjørk', 'nb', 'publish', (int) $per->ID ];
$fixtures[] = [ 'Gran', 'nb', 'publish', (int) $per->ID ];
$fixtures[] = [ 'Private Ledger', 'en', 'private', (int) $per->ID ];

$day = 0;
foreach ( $fixtures as [ $name, $lang, $status, $owner ] ) {
	$title = 'Quillbrook ' . $name;
	++$day;
	$found = get_posts( [ 'title' => $title, 'post_type' => 'post', 'post_status' => 'any', 'numberposts' => 1, 'fields' => 'ids', 'lang' => '' ] );
	if ( $found ) {
		$id = (int) $found[ 0 ];
	} else {
		$id = wp_insert_post( [
			'post_title'   => $title,
			'post_status'  => $status,
			'post_author'  => $owner,
			'post_date'    => sprintf( '2021-03-%02d 12:00:00', $day ),
			'post_content' => sprintf( '<!-- wp:paragraph --><p>The %s note mentions quillbrook for the Loupe Search acceptance tests.</p><!-- /wp:paragraph -->', $name ),
		], true );
		if ( is_wp_error( $id ) ) {
			WP_CLI::error( $id->get_error_message() );
		}
		$changed = true;
	}
	if ( pll_get_post_language( $id ) !== $lang ) {
		pll_set_post_language( $id, $lang );
		$changed = true;
	}
	if ( (string) get_post_meta( $id, 'acc_score', true ) !== (string) $day ) {
		update_post_meta( $id, 'acc_score', $day );
		$changed = true;
	}
}

// The post AC-12 corrupts. Its title shares nothing with the keyword, so it never counts in keyword results.
$score_post = get_posts( [ 'title' => 'Ashgrove Score', 'post_type' => 'post', 'post_status' => 'any', 'numberposts' => 1, 'fields' => 'ids', 'lang' => '' ] );
if ( ! $score_post ) {
	$score_id = wp_insert_post( [ 'post_title' => 'Ashgrove Score', 'post_status' => 'publish', 'post_author' => (int) $per->ID, 'post_content' => 'Ashgrove keeps a numeric score.' ], true );
	pll_set_post_language( $score_id, 'en' );
	$changed = true;
} else {
	$score_id = (int) $score_post[ 0 ];
}
if ( ! is_numeric( get_post_meta( $score_id, 'acc_score', true ) ) ) {
	update_post_meta( $score_id, 'acc_score', 50 );
	$changed = true;
}

if ( $changed ) {
	flush_rewrite_rules( false );
}
echo "score_post:{$score_id}\n";
echo $changed ? 'reindex' : 'unchanged';
