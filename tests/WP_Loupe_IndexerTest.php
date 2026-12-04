<?php
namespace Soderlind\Plugin\LoupeSearch; // Match plugin namespace for class references.

use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the indexer's indexability rules and document building.
 *
 * The indexer is always constructed with no post types so that no Loupe/SQLite
 * instances are created on disk; the post types the logic needs are injected after.
 */
class WP_Loupe_IndexerTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS[ 'wp_loupe_test_revisions' ]  = [];
		$GLOBALS[ 'wp_loupe_test_autosaves' ]  = [];
		$GLOBALS[ 'wp_loupe_test_terms' ]      = [];
		$GLOBALS[ 'wp_loupe_test_taxonomies' ] = [];
		$GLOBALS[ 'wp_loupe_test_post_meta' ]  = [];
		$GLOBALS[ 'wp_loupe_test_filters' ]    = [];
		$GLOBALS[ 'wp_loupe_test_post_types' ] = [];
		$GLOBALS[ 'wp_loupe_test_posts' ]        = [];
		$GLOBALS[ 'wp_loupe_test_term_objects' ] = [];
		update_option( 'loupe_search_fields', [] );
	}

	protected function tearDown(): void {
		$GLOBALS[ 'wp_loupe_test_filters' ]    = [];
		$GLOBALS[ 'wp_loupe_test_taxonomies' ] = [];
		parent::tearDown();
	}

	private function make_indexer( array $post_types = [ 'post' ] ): WP_Loupe_Indexer {
		$indexer = new WP_Loupe_Indexer( [], false );
		( new \ReflectionProperty( WP_Loupe_Indexer::class, 'post_types' ) )->setValue( $indexer, $post_types );
		return $indexer;
	}

	private function invoke( WP_Loupe_Indexer $indexer, string $method, ...$args ) {
		return ( new \ReflectionMethod( WP_Loupe_Indexer::class, $method ) )->invokeArgs( $indexer, $args );
	}

	// ---------------------------------------------------------------- is_indexable

	public function test_is_indexable_accepts_a_published_post_of_an_indexed_type() {
		$indexer = $this->make_indexer();
		$post    = new \WP_Post( [ 'ID' => 1 ] );

		$this->assertTrue( $this->invoke( $indexer, 'is_indexable', 1, $post ) );
	}

	public function test_is_indexable_rejects_revisions_and_autosaves() {
		$indexer = $this->make_indexer();

		$GLOBALS[ 'wp_loupe_test_revisions' ][ 7 ] = true;
		$this->assertFalse( $this->invoke( $indexer, 'is_indexable', 7, new \WP_Post( [ 'ID' => 7 ] ) ), 'revisions must not be indexed' );

		$GLOBALS[ 'wp_loupe_test_autosaves' ][ 8 ] = true;
		$this->assertFalse( $this->invoke( $indexer, 'is_indexable', 8, new \WP_Post( [ 'ID' => 8 ] ) ), 'autosaves must not be indexed' );
	}

	public function test_is_indexable_rejects_a_post_type_that_is_not_configured() {
		$indexer = $this->make_indexer( [ 'post' ] );
		$post    = new \WP_Post( [ 'ID' => 2, 'post_type' => 'page' ] );

		$this->assertFalse( $this->invoke( $indexer, 'is_indexable', 2, $post ) );
	}

	public function test_is_indexable_rejects_every_status_except_publish() {
		$indexer = $this->make_indexer();

		foreach ( [ 'draft', 'pending', 'private', 'future', 'trash', 'auto-draft', 'inherit' ] as $status ) {
			$post = new \WP_Post( [ 'ID' => 3, 'post_status' => $status ] );
			$this->assertFalse( $this->invoke( $indexer, 'is_indexable', 3, $post ), "{$status} must not be indexed" );
		}
	}

	public function test_is_indexable_rejects_password_protected_posts_by_default() {
		$indexer = $this->make_indexer();
		$post    = new \WP_Post( [ 'ID' => 4, 'post_password' => 'secret' ] );

		$this->assertFalse( $this->invoke( $indexer, 'is_indexable', 4, $post ) );
	}

	/**
	 * @see docs/filters.md — loupe_search_index_protected opts password-protected posts back in.
	 */
	public function test_is_indexable_allows_protected_posts_when_the_filter_opts_in() {
		$GLOBALS[ 'wp_loupe_test_filters' ][ 'loupe_search_index_protected' ] = function () {
			return true;
		};

		$indexer = $this->make_indexer();
		$post    = new \WP_Post( [ 'ID' => 5, 'post_password' => 'secret' ] );

		$this->assertTrue( $this->invoke( $indexer, 'is_indexable', 5, $post ) );
	}

	public function test_is_indexable_honours_a_loupe_search_is_indexable_veto() {
		$GLOBALS[ 'wp_loupe_test_filters' ][ 'loupe_search_is_indexable' ] = function () {
			return false;
		};

		$indexer = $this->make_indexer();
		$post    = new \WP_Post( [ 'ID' => 6 ] );

		$this->assertFalse( $this->invoke( $indexer, 'is_indexable', 6, $post ) );
	}

	public function test_is_indexable_skips_the_veto_filter_for_posts_already_rejected() {
		$called = false;
		$GLOBALS[ 'wp_loupe_test_filters' ][ 'loupe_search_is_indexable' ] = function () use ( &$called ) {
			$called = true;
			return true;
		};

		$indexer = $this->make_indexer();
		$post    = new \WP_Post( [ 'ID' => 9, 'post_status' => 'draft' ] );

		$this->assertFalse( $this->invoke( $indexer, 'is_indexable', 9, $post ) );
		$this->assertFalse( $called, 'a filter returning true must not resurrect a draft' );
	}

	public function test_indexable_post_statuses_filter_can_opt_in_an_extra_status() {
		$GLOBALS[ 'wp_loupe_test_filters' ][ 'loupe_search_indexable_post_statuses' ] = function ( $statuses ) {
			$statuses[] = 'closed';
			return $statuses;
		};

		$indexer = $this->make_indexer( [ 'topic' ] );

		$closed = new \WP_Post( [ 'ID' => 10, 'post_type' => 'topic', 'post_status' => 'closed' ] );
		$this->assertTrue( $this->invoke( $indexer, 'is_indexable', 10, $closed ) );

		$private = new \WP_Post( [ 'ID' => 11, 'post_type' => 'topic', 'post_status' => 'private' ] );
		$this->assertFalse( $this->invoke( $indexer, 'is_indexable', 11, $private ) );
	}

	// -------------------------------------------------------------- is_post_indexable

	public function test_is_post_indexable_uses_the_post_types_from_settings() {
		update_option( 'loupe_search_custom_post_types', [ 'loupe_search_post_type_field' => [ 'book' ] ] );

		$book = new \WP_Post( [ 'ID' => 12, 'post_type' => 'book' ] );
		$post = new \WP_Post( [ 'ID' => 13, 'post_type' => 'post' ] );

		try {
			$this->assertTrue( WP_Loupe_Indexer::is_post_indexable( $book ) );
			$this->assertFalse( WP_Loupe_Indexer::is_post_indexable( $post ), 'post is not an indexed type here' );
		} finally {
			update_option( 'loupe_search_custom_post_types', [] );
		}
	}

	public function test_global_helper_resolves_ids_and_honours_the_exclusion_veto() {
		require_once dirname( __DIR__ ) . '/includes/functions.php';
		$GLOBALS[ 'wp_loupe_test_posts' ][ 14 ] = new \WP_Post( [ 'ID' => 14 ] );

		$this->assertTrue( \loupe_search_is_post_indexable( 14 ) );

		$GLOBALS[ 'wp_loupe_test_filters' ][ 'loupe_search_is_indexable' ] = static fn () => false;
		$this->assertFalse( \loupe_search_is_post_indexable( 14 ) );
	}

	// ------------------------------------------------------------------------- add

	/**
	 * Minimal Loupe double recording add/delete calls.
	 */
	private function fake_loupe() {
		return new class {
			public array $added   = [];
			public array $deleted = [];
			public function addDocument( $doc ) {
				$this->added[] = $doc;
			}
			public function deleteDocument( $id ) {
				$this->deleted[] = $id;
			}
		};
	}

	private function inject_loupe( WP_Loupe_Indexer $indexer, string $post_type, $loupe ): void {
		( new \ReflectionProperty( WP_Loupe_Indexer::class, 'loupe' ) )->setValue( $indexer, [ $post_type => $loupe ] );
	}

	public function test_add_indexes_a_publishable_post() {
		$indexer = $this->make_indexer( [ 'post' ] );
		$loupe   = $this->fake_loupe();
		$this->inject_loupe( $indexer, 'post', $loupe );

		$indexer->add( 23, new \WP_Post( [ 'ID' => 23, 'post_type' => 'post' ] ), true );

		$this->assertCount( 1, $loupe->added );
		$this->assertSame( 23, $loupe->added[ 0 ][ 'id' ] );
		$this->assertSame( [], $loupe->deleted, 'an indexable post is never purged' );
	}

	public function test_add_purges_a_stale_document_when_a_post_becomes_non_indexable() {
		$indexer = $this->make_indexer( [ 'post' ] );
		$loupe   = $this->fake_loupe();
		$this->inject_loupe( $indexer, 'post', $loupe );

		$GLOBALS[ 'wp_loupe_test_post_types' ][ 21 ] = 'post';
		// Published post that has since gained a password — no longer indexable.
		$post = new \WP_Post( [ 'ID' => 21, 'post_type' => 'post', 'post_password' => 'secret' ] );

		$indexer->add( 21, $post, true );

		$this->assertSame( [], $loupe->added, 'a protected post is not (re)indexed' );
		$this->assertSame( [ 21 ], $loupe->deleted, 'a now-protected post must be purged from the index' );
	}

	public function test_add_leaves_the_index_untouched_for_an_unindexed_post_type() {
		$indexer = $this->make_indexer( [ 'post' ] );
		$loupe   = $this->fake_loupe();
		$this->inject_loupe( $indexer, 'post', $loupe );

		$post = new \WP_Post( [ 'ID' => 22, 'post_type' => 'page', 'post_password' => 'secret' ] );

		$indexer->add( 22, $post, true );

		$this->assertSame( [], $loupe->added );
		$this->assertSame( [], $loupe->deleted, 'posts of an unindexed type are never touched' );
	}

	public function test_add_does_not_abort_the_post_save_when_indexing_fails() {
		$indexer = $this->make_indexer( [ 'post' ] );
		$loupe   = new class {
			public function addDocument( $doc ) {
				throw new \RuntimeException( 'index is broken' );
			}
		};
		$this->inject_loupe( $indexer, 'post', $loupe );
		$GLOBALS[ 'wp_loupe_test_actions' ] = [];

		$indexer->add( 24, new \WP_Post( [ 'ID' => 24, 'post_type' => 'post' ] ), true );

		$errors = array_values( array_filter( $GLOBALS[ 'wp_loupe_test_actions' ], static fn ( $a ) => 'loupe_search_index_error' === $a[ 0 ] ) );
		$this->assertCount( 1, $errors );
		$this->assertSame( 'index is broken', $errors[ 0 ][ 1 ]->getMessage() );
		$this->assertSame( [ 'post', [ 24 ] ], [ $errors[ 0 ][ 2 ], $errors[ 0 ][ 3 ] ] );
	}

	public function test_bulk_indexing_skips_only_the_documents_that_do_not_match_the_schema() {
		$indexer = $this->make_indexer( [ 'post' ] );
		$loupe   = new class {
			public array $added = [];
			private function check( $doc ) {
				if ( 32 === $doc[ 'id' ] ) {
					throw new \Soderlind\Plugin\LoupeSearch\Vendor\Loupe\Loupe\Exception\InvalidDocumentException( 'does not match schema' );
				}
			}
			public function addDocuments( array $docs ) {
				array_map( [ $this, 'check' ], $docs );
				$this->added = array_merge( $this->added, array_column( $docs, 'id' ) );
			}
			public function addDocument( $doc ) {
				$this->check( $doc );
				$this->added[] = $doc[ 'id' ];
			}
		};
		$posts = array_map( static fn ( $id ) => new \WP_Post( [ 'ID' => $id, 'post_type' => 'post' ] ), [ 31, 32, 33 ] );

		$this->invoke( $indexer, 'add_posts_to_index', $loupe, 'post', $posts );

		$this->assertSame( [ 31, 33 ], $loupe->added );
	}

	public function test_bulk_indexing_rethrows_errors_other_than_invalid_documents() {
		$indexer = $this->make_indexer( [ 'post' ] );
		$loupe   = new class {
			public function addDocuments( array $docs ) {
				throw new \RuntimeException( 'disk full' );
			}
		};

		$this->expectExceptionMessage( 'disk full' );
		$this->invoke( $indexer, 'add_posts_to_index', $loupe, 'post', [ new \WP_Post( [ 'ID' => 41, 'post_type' => 'post' ] ) ] );
	}

	// ----------------------------------------------------------------- term reindex

	public function test_reindex_term_reindexes_posts_attached_to_the_term() {
		$indexer = $this->make_indexer( [ 'post' ] );
		$loupe   = $this->fake_loupe();
		$this->inject_loupe( $indexer, 'post', $loupe );

		$GLOBALS[ 'wp_loupe_test_term_objects' ]     = [ 31, 32 ];
		$GLOBALS[ 'wp_loupe_test_posts' ][ 31 ]      = new \WP_Post( [ 'ID' => 31, 'post_type' => 'post' ] );
		$GLOBALS[ 'wp_loupe_test_posts' ][ 32 ]      = new \WP_Post( [ 'ID' => 32, 'post_type' => 'post' ] );

		$indexer->reindex_term( 5, 5, 'category' );

		$this->assertSame( [ 31, 32 ], array_column( $loupe->added, 'id' ), 'both posts on the term are reindexed' );
	}

	public function test_reindex_deleted_term_reindexes_the_affected_posts() {
		$indexer = $this->make_indexer( [ 'post' ] );
		$loupe   = $this->fake_loupe();
		$this->inject_loupe( $indexer, 'post', $loupe );

		$GLOBALS[ 'wp_loupe_test_posts' ][ 41 ] = new \WP_Post( [ 'ID' => 41, 'post_type' => 'post' ] );

		$indexer->reindex_deleted_term( 9, 9, 'post_tag', null, [ 41 ] );

		$this->assertSame( [ 41 ], array_column( $loupe->added, 'id' ), 'a post that lost the deleted term is reindexed' );
	}

	public function test_reindex_term_skips_posts_of_unindexed_types() {
		$indexer = $this->make_indexer( [ 'post' ] );
		$loupe   = $this->fake_loupe();
		$this->inject_loupe( $indexer, 'post', $loupe );

		$GLOBALS[ 'wp_loupe_test_term_objects' ] = [ 51 ];
		$GLOBALS[ 'wp_loupe_test_posts' ][ 51 ]  = new \WP_Post( [ 'ID' => 51, 'post_type' => 'page' ] );

		$indexer->reindex_term( 7, 7, 'category' );

		$this->assertSame( [], $loupe->added, 'a term object of an unindexed type is not reindexed' );
		$this->assertSame( [], $loupe->deleted );
	}

	// ------------------------------------------------------------ prepare_document

	public function test_prepare_document_always_carries_id_and_post_type() {
		$indexer = $this->make_indexer();
		$document = $indexer->prepare_document( new \WP_Post( [ 'ID' => 10 ] ) );

		$this->assertSame( 10, $document[ 'id' ] );
		$this->assertSame( 'post', $document[ 'post_type' ] );
	}

	public function test_prepare_document_collects_core_meta_and_taxonomy_fields() {
		update_option( 'loupe_search_fields', [
			'post' => [
				'post_title'     => [ 'indexable' => true ],
				'rating'         => [ 'indexable' => true ],
				'taxonomy_genre' => [ 'indexable' => true ],
			],
		] );
		$GLOBALS[ 'wp_loupe_test_post_meta' ][ 11 ][ 'rating' ] = '5';
		$GLOBALS[ 'wp_loupe_test_terms' ][ 11 ][ 'genre' ]      = [ 'Drama', 'Sci-Fi' ];
		$GLOBALS[ 'wp_loupe_test_taxonomies' ]                  = [ 'genre' ];

		$indexer  = $this->make_indexer();
		$document = $indexer->prepare_document( new \WP_Post( [
			'ID'         => 11,
			'post_title' => '  Dune  ',
			'post_date'  => '2026-01-02 03:04:05',
		] ) );

		$this->assertSame( '2026-01-02 03:04:05', $document[ 'post_date' ], 'post_date is indexable by default' );
		$this->assertSame( 'Dune', $document[ 'post_title' ], 'post properties are read from the post and trimmed' );
		$this->assertSame( '5', $document[ 'rating' ], 'unknown field names fall back to post meta' );
		$this->assertSame( [ 'Drama', 'Sci-Fi' ], $document[ 'taxonomy_genre' ], 'taxonomy_ fields resolve to term names' );
	}

	public function test_prepare_document_skips_fields_configured_as_not_indexable() {
		update_option( 'loupe_search_fields', [ 'post' => [ 'post_date' => [ 'indexable' => false ] ] ] );

		$indexer  = $this->make_indexer();
		$document = $indexer->prepare_document( new \WP_Post( [ 'ID' => 12 ] ) );

		$this->assertArrayNotHasKey( 'post_date', $document );
	}

	/**
	 * A sortable field must exist on every document, otherwise Loupe cannot sort by it.
	 */
	public function test_prepare_document_adds_an_empty_placeholder_for_a_valueless_sortable_field() {
		update_option( 'loupe_search_fields', [
			'post' => [ 'shelf_order' => [ 'indexable' => false, 'sortable' => true ] ],
		] );

		$indexer  = $this->make_indexer();
		$document = $indexer->prepare_document( new \WP_Post( [ 'ID' => 13 ] ) );

		$this->assertArrayHasKey( 'shelf_order', $document );
		$this->assertSame( '', $document[ 'shelf_order' ] );
	}

	public function test_prepare_document_uses_the_meta_value_of_a_sortable_field_when_present() {
		update_option( 'loupe_search_fields', [
			'post' => [ 'shelf_order' => [ 'indexable' => false, 'sortable' => true ] ],
		] );
		$GLOBALS[ 'wp_loupe_test_post_meta' ][ 14 ][ 'shelf_order' ] = '  A7  ';

		$indexer  = $this->make_indexer();
		$document = $indexer->prepare_document( new \WP_Post( [ 'ID' => 14 ] ) );

		$this->assertSame( 'A7', $document[ 'shelf_order' ] );
	}

	// ------------------------------------------------------- sanitize_field_value

	public function test_sanitize_field_value_maps_empty_values_to_null() {
		$indexer = $this->make_indexer();

		foreach ( [ null, '', [], false, '   ' ] as $empty ) {
			$this->assertNull( $this->invoke( $indexer, 'sanitize_field_value', $empty ) );
		}
	}

	public function test_sanitize_field_value_trims_strings_and_passes_numbers_through() {
		$indexer = $this->make_indexer();

		$this->assertSame( 'hello', $this->invoke( $indexer, 'sanitize_field_value', '  hello  ' ) );
		$this->assertSame( 42, $this->invoke( $indexer, 'sanitize_field_value', 42 ) );
		$this->assertSame( '3.14', $this->invoke( $indexer, 'sanitize_field_value', '3.14' ) );
	}

	public function test_sanitize_field_value_reduces_arrays_to_non_empty_strings() {
		$indexer = $this->make_indexer();

		$this->assertSame(
			[ 'a', 'b', '3' ],
			$this->invoke( $indexer, 'sanitize_field_value', [ ' a ', 'b', '', 3, null ] ),
			'empty strings and non-scalars are dropped; numbers become strings'
		);
		$this->assertSame( [ '10', '2.5' ], $this->invoke( $indexer, 'sanitize_field_value', [ 10, 2.5, null ] ) );
		$this->assertNull( $this->invoke( $indexer, 'sanitize_field_value', [ null, [] ] ) );
	}

	public function test_sanitize_field_value_normalises_geo_points_to_lat_lng_floats() {
		$indexer = $this->make_indexer();

		$this->assertSame(
			[ 'lat' => 1.5, 'lng' => 2.5 ],
			$this->invoke( $indexer, 'sanitize_field_value', [ 'lat' => '1.5', 'lon' => '2.5' ] ),
			'lon is accepted as input and normalised to lng'
		);
		$this->assertSame(
			[ 'lat' => 1.0, 'lng' => 2.0 ],
			$this->invoke( $indexer, 'sanitize_field_value', [ 'lat' => 1, 'lng' => 2 ] )
		);
		$this->assertNull(
			$this->invoke( $indexer, 'sanitize_field_value', [ 'lat' => 'north', 'lng' => 2 ] ),
			'a non-numeric coordinate is not a usable geo point'
		);
	}

	public function test_sanitize_field_value_converts_stringable_objects() {
		$indexer    = $this->make_indexer();
		$stringable = new class {
			public function __toString(): string {
				return 'Loupe';
			}
		};

		$this->assertSame( 'Loupe', $this->invoke( $indexer, 'sanitize_field_value', $stringable ) );
	}

	// ---------------------------------------------------------------- permanent delete (issue #59)

	public function test_register_hooks_registers_before_delete_post() {
		$indexer                        = $this->make_indexer();
		$GLOBALS[ 'wp_loupe_test_hooks' ] = [];

		$this->invoke( $indexer, 'register_hooks' );

		$this->assertArrayHasKey( 'before_delete_post', $GLOBALS[ 'wp_loupe_test_hooks' ] );
		$callbacks = array_map( static fn( $h ) => $h[ 0 ], $GLOBALS[ 'wp_loupe_test_hooks' ][ 'before_delete_post' ] );
		$this->assertContains( 'delete_post', array_column( $callbacks, 1 ) );
	}

	public function test_delete_post_ignores_non_indexed_post_type() {
		$indexer                                    = $this->make_indexer( [ 'post' ] );
		$GLOBALS[ 'wp_loupe_test_post_types' ][ 99 ] = 'page';

		// Non-indexed type must return before touching any Loupe instance (none exist).
		$indexer->delete_post( 99 );
		$this->assertTrue( true );
	}

	public function test_delete_post_removes_indexed_post_from_index() {
		$indexer                                    = $this->make_indexer( [ 'post' ] );
		$GLOBALS[ 'wp_loupe_test_post_types' ][ 55 ] = 'post';

		$loupe = new class {
			/** @var array<int,int|string> */
			public array $deleted = [];
			public function needsReindex(): bool {
				return false;
			}
			public function deleteDocument( $id ): void {
				$this->deleted[] = $id;
			}
		};
		( new \ReflectionProperty( WP_Loupe_Indexer::class, 'loupe' ) )->setValue( $indexer, [ 'post' => $loupe ] );

		$indexer->delete_post( 55 );

		$this->assertSame( [ 55 ], $loupe->deleted, 'deleteDocument must receive the permanently deleted post ID' );
	}
}
