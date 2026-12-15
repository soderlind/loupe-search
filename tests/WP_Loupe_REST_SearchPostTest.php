<?php
namespace Soderlind\Plugin\LoupeSearch\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Soderlind\Plugin\LoupeSearch\WP_Loupe_DB;
use Soderlind\Plugin\LoupeSearch\WP_Loupe_Factory;
use Soderlind\Plugin\LoupeSearch\WP_Loupe_REST;

class WP_Loupe_REST_SearchPostTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		// Ensure REST defaults to ['post','page'] regardless of other tests.
		update_option( 'loupe_search_custom_post_types', [] );
	}

	private function seedIndex( string $post_type, array $docs ): void {
		$db    = WP_Loupe_DB::get_instance();
		$loupe = WP_Loupe_Factory::create_loupe_instance( $post_type, 'en', $db );
		// Ensure a fresh index for deterministic totals.
		$loupe->deleteAllDocuments();
		if ( ! empty( $docs ) ) {
			$loupe->addDocuments( $docs );
		}
	}

	private function makeJsonRequest( array $payload ) {
		return new class ($payload) {
			private $payload;
			public function __construct( $payload ) {
				$this->payload = $payload;
			}
			public function get_json_params() {
				return $this->payload;
			}
		};
	}

	private function setSchemaManagerStub( WP_Loupe_REST $rest, array $filterable, array $sortableFields, array $indexable = [] ): void {
		$stub = new class ($filterable, $sortableFields, $indexable) {
			private $filterable;
			private $sortable;
			private $indexable;
			public function __construct( $filterable, $sortable, $indexable ) {
				$this->filterable = $filterable;
				$this->sortable   = $sortable;
				$this->indexable  = $indexable;
			}
			public function get_schema_for_post_type( $pt ) {
				return [];
			}
			public function get_filterable_fields( $schema ) {
				return $this->filterable;
			}
			public function get_indexable_fields( $schema ) {
				return $this->indexable;
			}
			public function get_sortable_fields( $schema ) {
				return array_map( function ( $f ) {
					return [ 'field' => $f, 'direction' => 'desc' ];
				}, $this->sortable );
			}
		};

		$refl = new ReflectionClass( $rest );
		$prop = $refl->getProperty( 'schema_manager' );
		$prop->setAccessible( true );
		$prop->setValue( $rest, $stub );
	}

	public function test_post_search_invalid_payload_returns_error() {
		$rest    = new WP_Loupe_REST();
		$request = new class () {
			public function get_json_params() {
				return null;
			}
		};

		$result = $rest->handle_search_request_post( $request );
		$this->assertInstanceOf( '\\WP_Error', $result );
		$this->assertSame( 'wp_loupe_invalid_payload', $result->get_error_code() );
	}

	public function test_post_search_missing_query_returns_error() {
		$rest   = new WP_Loupe_REST();
		$result = $rest->handle_search_request_post( $this->makeJsonRequest( [ 'q' => '   ' ] ) );
		$this->assertInstanceOf( '\\WP_Error', $result );
		$this->assertSame( 'wp_loupe_missing_query', $result->get_error_code() );
	}

	public function test_post_search_invalid_page_size_returns_error() {
		$rest   = new WP_Loupe_REST();
		$result = $rest->handle_search_request_post(
			$this->makeJsonRequest( [
				'q'    => 'hello',
				'page' => [ 'number' => 1, 'size' => 0 ],
			] )
		);
		$this->assertInstanceOf( '\\WP_Error', $result );
		$this->assertSame( 'wp_loupe_invalid_page_size', $result->get_error_code() );
	}

	public function test_post_search_invalid_post_types_type_returns_error() {
		$rest   = new WP_Loupe_REST();
		$result = $rest->handle_search_request_post(
			$this->makeJsonRequest( [
				'q'         => 'hello',
				'postTypes' => 'post',
			] )
		);
		$this->assertInstanceOf( '\\WP_Error', $result );
		$this->assertSame( 'wp_loupe_invalid_post_types', $result->get_error_code() );
	}

	public function test_post_search_invalid_filter_node_returns_error() {
		// Ensure the index exists so we get to filter validation.
		$this->seedIndex( 'post', [
			[ 'id' => 1, 'post_title' => 'Hello' ],
		] );

		$rest = new WP_Loupe_REST();
		$this->setSchemaManagerStub( $rest, [ 'category' ], [ 'post_date' ] );

		$result = $rest->handle_search_request_post(
			$this->makeJsonRequest( [
				'q'         => 'hello',
				'postTypes' => [ 'post' ],
				'filter'    => [ 'foo' => 'bar' ],
			] )
		);

		$this->assertInstanceOf( '\\WP_Error', $result );
		$this->assertSame( 'wp_loupe_invalid_filter', $result->get_error_code() );
	}

	public function test_post_search_unallowlisted_facet_field_errors() {
		$this->seedIndex( 'post', [
			[ 'id' => 1, 'post_title' => 'Hello' ],
		] );

		$rest = new WP_Loupe_REST();
		$this->setSchemaManagerStub( $rest, [ 'category' ], [ 'post_date' ] );

		$result = $rest->handle_search_request_post(
			$this->makeJsonRequest( [
				'q'         => 'hello',
				'postTypes' => [ 'post' ],
				'facets'    => [
					[ 'type' => 'terms', 'field' => 'not_allowed', 'size' => 10 ],
				],
			] )
		);

		$this->assertInstanceOf( '\\WP_Error', $result );
		$this->assertSame( 'wp_loupe_unallowlisted_field', $result->get_error_code() );
	}

	public function test_post_search_announces_only_when_count_search_is_true() {
		$this->seedIndex( 'post', [
			[ 'id' => 1, 'post_title' => 'Hello world' ],
		] );
		$rest = new WP_Loupe_REST();
		$this->setSchemaManagerStub( $rest, [], [] );

		$GLOBALS[ 'wp_loupe_test_actions' ] = [];
		$rest->handle_search_request_post( $this->makeJsonRequest( [ 'q' => 'Hello', 'postTypes' => [ 'post' ] ] ) );
		$this->assertSame( [], $GLOBALS[ 'wp_loupe_test_actions' ], 'Not counted without countSearch.' );

		$rest->handle_search_request_post( $this->makeJsonRequest( [ 'q' => 'Hello', 'postTypes' => [ 'post' ], 'countSearch' => true ] ) );
		$this->assertSame( [ [ 'loupe_search_searched', 'Hello', 1, 'rest' ] ], $GLOBALS[ 'wp_loupe_test_actions' ] );
	}

	public function test_advanced_hits_filter_can_add_hits_and_raises_total() {
		global $wp_loupe_test_filters;
		$this->seedIndex( 'post', [
			[ 'id' => 2, 'post_title' => 'Hello world' ],
		] );

		$received = null;
		$wp_loupe_test_filters[ 'loupe_search_advanced_hits' ] = function ( array $hits, string $query, array $context ) use ( &$received ) {
			$received   = [ $query, $context ];
			$hits[]     = [ 'id' => 4, 'post_type' => 'post', '_score' => 0.5 ];
			$hits[]     = [ 'id' => 6, 'post_type' => 'not_searched', '_score' => 0.4 ];
			return $hits;
		};

		try {
			$rest = new WP_Loupe_REST();
			$this->setSchemaManagerStub( $rest, [], [] );
			$response = $rest->handle_search_request_post(
				$this->makeJsonRequest( [ 'q' => 'hello', 'postTypes' => [ 'post' ] ] )
			);
		} finally {
			unset( $wp_loupe_test_filters[ 'loupe_search_advanced_hits' ] );
		}

		$this->assertSame( 'hello', $received[ 0 ] );
		$this->assertSame( [ 'post' ], $received[ 1 ][ 'post_types' ] );
		$this->assertSame( '', $received[ 1 ][ 'filter' ] );
		$this->assertIsCallable( $received[ 1 ][ 'matches_filter' ] );
		$this->assertSame( [ 4, 2 ], ( $received[ 1 ][ 'matches_filter' ] )( [ '4', 2, 4 ] ) );

		$this->assertSame( [ 2, 4 ], array_column( $response[ 'hits' ], 'id' ) );
		$this->assertSame( 2, $response[ 'pagination' ][ 'total' ] );
	}

	public function test_advanced_hits_matches_filter_keeps_only_ids_matching_request_filter() {
		global $wp_loupe_test_filters;
		update_option( 'loupe_search_fields', [
			'post' => [
				'post_title' => [ 'indexable' => true, 'weight' => 1 ],
				'category'   => [ 'indexable' => true, 'filterable' => true ],
			],
		] );
		WP_Loupe_Factory::clear_instance_cache();
		$this->seedIndex( 'post', [
			[ 'id' => 2, 'post_title' => 'Hello world', 'category' => 'news' ],
			[ 'id' => 4, 'post_title' => 'Unrelated', 'category' => 'news' ],
			[ 'id' => 6, 'post_title' => 'Other', 'category' => 'sport' ],
		] );

		$matched = null;
		$wp_loupe_test_filters[ 'loupe_search_advanced_hits' ] = function ( array $hits, string $query, array $context ) use ( &$matched ) {
			$matched = ( $context[ 'matches_filter' ] )( [ 4, 6, 99 ] );
			return $hits;
		};

		try {
			$rest = new WP_Loupe_REST();
			$this->setSchemaManagerStub( $rest, [ 'category' ], [] );
			$rest->handle_search_request_post(
				$this->makeJsonRequest( [
					'q'         => 'hello',
					'postTypes' => [ 'post' ],
					'filter'    => [ 'type' => 'pred', 'field' => 'category', 'op' => 'eq', 'value' => 'news' ],
				] )
			);
		} finally {
			unset( $wp_loupe_test_filters[ 'loupe_search_advanced_hits' ] );
			update_option( 'loupe_search_fields', [] );
			WP_Loupe_Factory::clear_instance_cache();
		}

		$this->assertSame( [ 4 ], $matched );
	}

	public function test_post_search_happy_path_sorts_by_score_and_paginates() {
		$this->seedIndex( 'post', [
			[ 'id' => 1, 'post_title' => 'Hello world' ],
			[ 'id' => 2, 'post_title' => 'Hello hello hello' ],
		] );

		$rest = new WP_Loupe_REST();
		$this->setSchemaManagerStub( $rest, [ 'category' ], [ 'post_date' ] );

		$response = $rest->handle_search_request_post(
			$this->makeJsonRequest( [
				'q'         => 'hello',
				'postTypes' => [ 'post' ],
				'page'      => [ 'number' => 1, 'size' => 1 ],
				'sort'      => [ [ 'by' => '_score', 'order' => 'desc' ] ],
			] )
		);

		$this->assertIsArray( $response );
		$this->assertArrayHasKey( 'hits', $response );
		$this->assertArrayHasKey( 'pagination', $response );
		$this->assertCount( 1, $response[ 'hits' ] );

		$hit = $response[ 'hits' ][ 0 ];
		$this->assertArrayHasKey( '_score', $hit );
		$this->assertIsFloat( (float) $hit[ '_score' ] );
		$this->assertArrayHasKey( 'url', $hit );

		$this->assertSame( 2, $response[ 'pagination' ][ 'total' ] );
		$this->assertSame( 1, $response[ 'pagination' ][ 'per_page' ] );
		$this->assertSame( 1, $response[ 'pagination' ][ 'current_page' ] );
		$this->assertSame( 2, $response[ 'pagination' ][ 'total_pages' ] );
	}

	public function test_post_search_pages_hits_with_equal_scores_in_engine_order() {
		$docs = [];
		foreach ( range( 1, 6 ) as $id ) {
			$docs[] = [ 'id' => $id, 'post_title' => 'Retten' ];
		}
		$this->seedIndex( 'post', $docs );

		$rest = new WP_Loupe_REST();
		$this->setSchemaManagerStub( $rest, [], [] );
		$page = function ( int $number, int $size ) use ( $rest ): array {
			$response = $rest->handle_search_request_post(
				$this->makeJsonRequest( [ 'q' => 'retten', 'postTypes' => [ 'post' ], 'page' => [ 'number' => $number, 'size' => $size ] ] )
			);
			return array_map( 'intval', array_column( $response[ 'hits' ], 'id' ) );
		};

		$all    = $page( 1, 6 );
		$first  = $page( 1, 3 );
		$second = $page( 2, 3 );

		$this->assertCount( 6, $all );
		$this->assertSame( [], array_intersect( $first, $second ), 'Page 2 must not repeat page 1.' );
		$this->assertSame( $all, array_merge( $first, $second ) );
	}

	public function test_post_search_counts_facet_values_beyond_the_first_hundred() {
		update_option( 'loupe_search_fields', [
			'post' => [
				'post_title' => [ 'indexable' => true, 'weight' => 1 ],
				'category'   => [ 'indexable' => true, 'filterable' => true ],
			],
		] );
		WP_Loupe_Factory::clear_instance_cache();
		// 120 values that sort before "zz", each once; "zz" is the most common value.
		$docs = [];
		foreach ( range( 1, 120 ) as $id ) {
			$docs[] = [ 'id' => $id, 'post_title' => 'Hello', 'category' => sprintf( 'a%03d', $id ) ];
		}
		foreach ( range( 121, 123 ) as $id ) {
			$docs[] = [ 'id' => $id, 'post_title' => 'Hello', 'category' => 'zz' ];
		}

		try {
			$this->seedIndex( 'post', $docs );
			$rest = new WP_Loupe_REST();
			$this->setSchemaManagerStub( $rest, [ 'category' ], [] );
			$response = $rest->handle_search_request_post(
				$this->makeJsonRequest( [
					'q'         => 'hello',
					'postTypes' => [ 'post' ],
					'facets'    => [ [ 'type' => 'terms', 'field' => 'category', 'size' => 1 ] ],
				] )
			);
		} finally {
			update_option( 'loupe_search_fields', [] );
			WP_Loupe_Factory::clear_instance_cache();
		}

		$this->assertSame( [ [ 'value' => 'zz', 'count' => 3 ] ], $response[ 'facets' ][ 'category' ][ 'buckets' ] );
	}

	public function test_post_search_page_depth_follows_the_hit_limit() {
		global $wp_loupe_test_filters;
		$this->seedIndex( 'post', [ [ 'id' => 1, 'post_title' => 'Hello' ] ] );
		$rest    = new WP_Loupe_REST();
		$this->setSchemaManagerStub( $rest, [], [] );
		$request = $this->makeJsonRequest( [ 'q' => 'hello', 'postTypes' => [ 'post' ], 'page' => [ 'number' => 20, 'size' => 100 ] ] );

		$error = $rest->handle_search_request_post( $request );
		$this->assertInstanceOf( \WP_Error::class, $error );
		$this->assertSame( 'wp_loupe_pagination_limit', $error->get_error_code() );

		$wp_loupe_test_filters[ 'loupe_search_max_total_hits' ] = static fn( int $max, string $pt ): int => 'post' === $pt ? 5000 : $max;
		try {
			$response = $rest->handle_search_request_post( $request );
		} finally {
			unset( $wp_loupe_test_filters[ 'loupe_search_max_total_hits' ] );
			WP_Loupe_Factory::clear_instance_cache();
		}
		$this->assertIsArray( $response );
		$this->assertSame( [], $response[ 'hits' ] );
	}

	public function test_post_search_returns_pages_beyond_the_first_thousand_hits() {
		global $wp_loupe_test_filters;
		$wp_loupe_test_filters[ 'loupe_search_max_total_hits' ] = static fn( int $max, string $pt ): int => 'post' === $pt ? 5000 : $max;
		WP_Loupe_Factory::clear_instance_cache();
		try {
			// Built with the raised limit, as WP_Loupe_Auto_Reindex does.
			$loupe = WP_Loupe_Factory::create_loupe_instance_at( 'post', 'en', WP_Loupe_DB::get_instance()->get_db_path( 'post' ), false );
			$loupe->deleteAllDocuments();
			$loupe->addDocuments( array_map( static fn( int $id ): array => [ 'id' => $id, 'post_title' => 'Hello' ], range( 1, 1015 ) ) );
			WP_Loupe_Factory::clear_instance_cache();
			$rest = new WP_Loupe_REST();
			$this->setSchemaManagerStub( $rest, [], [] );
			$response = $rest->handle_search_request_post(
				$this->makeJsonRequest( [ 'q' => 'hello', 'postTypes' => [ 'post' ], 'page' => [ 'number' => 102, 'size' => 10 ] ] )
			);
		} finally {
			unset( $wp_loupe_test_filters[ 'loupe_search_max_total_hits' ] );
			WP_Loupe_Factory::clear_instance_cache();
		}

		$this->assertIsArray( $response );
		$this->assertSame( 1015, $response[ 'pagination' ][ 'total' ] );
		$this->assertCount( 5, $response[ 'hits' ], 'Hits 1011–1015 are on page 102.' );
	}

	public function test_post_search_facets_return_more_than_fifty_values_and_their_total() {
		update_option( 'loupe_search_fields', [
			'post' => [
				'post_title' => [ 'indexable' => true, 'weight' => 1 ],
				'category'   => [ 'indexable' => true, 'filterable' => true ],
			],
		] );
		WP_Loupe_Factory::clear_instance_cache();
		$docs = array_map( static fn( int $id ): array => [ 'id' => $id, 'post_title' => 'Bucket', 'category' => sprintf( 'c%03d', $id ) ], range( 1, 80 ) );

		try {
			$this->seedIndex( 'post', $docs );
			$rest = new WP_Loupe_REST();
			$this->setSchemaManagerStub( $rest, [ 'category' ], [] );
			$facets = fn( int $size ): array => $rest->handle_search_request_post(
				$this->makeJsonRequest( [
					'q'         => 'bucket',
					'postTypes' => [ 'post' ],
					'facets'    => [ [ 'type' => 'terms', 'field' => 'category', 'size' => $size ] ],
				] )
			)[ 'facets' ][ 'category' ];
			$all    = $facets( 1000 );
			$top    = $facets( 10 );
		} finally {
			update_option( 'loupe_search_fields', [] );
			WP_Loupe_Factory::clear_instance_cache();
		}

		$this->assertCount( 80, $all[ 'buckets' ] );
		$this->assertSame( 80, $all[ 'total' ] );
		$this->assertCount( 10, $top[ 'buckets' ] );
		$this->assertSame( 80, $top[ 'total' ] );
	}

	public function test_post_search_serves_a_stale_index_instead_of_erroring() {
		// Built with another language, so the site's configuration sees it as needing a reindex.
		$db    = WP_Loupe_DB::get_instance();
		$loupe = WP_Loupe_Factory::create_loupe_instance( 'post', 'sv', $db );
		$loupe->deleteAllDocuments();
		$loupe->addDocuments( [ [ 'id' => 1, 'post_title' => 'Hello world' ] ] );
		WP_Loupe_Factory::clear_instance_cache();

		$rest = new WP_Loupe_REST();
		$this->setSchemaManagerStub( $rest, [], [] );

		foreach ( [ [ 'post' ], 'all' ] as $post_types ) {
			$response = $rest->handle_search_request_post(
				$this->makeJsonRequest( [ 'q' => 'hello', 'postTypes' => $post_types ] )
			);
			$this->assertIsArray( $response );
			$this->assertSame( 1, $response[ 'pagination' ][ 'total' ] );
		}

		WP_Loupe_Factory::clear_instance_cache();
	}

	public function test_post_search_without_highlight_has_no_formatted_key() {
		$this->seedIndex( 'post', [
			[ 'id' => 1, 'post_title' => 'Hello world' ],
		] );

		$rest = new WP_Loupe_REST();
		$this->setSchemaManagerStub( $rest, [ 'category' ], [ 'post_date' ], [ 'post_title' ] );

		$response = $rest->handle_search_request_post(
			$this->makeJsonRequest( [
				'q'         => 'hello',
				'postTypes' => [ 'post' ],
			] )
		);

		$this->assertIsArray( $response );
		$this->assertNotEmpty( $response[ 'hits' ] );
		$this->assertArrayNotHasKey( '_formatted', $response[ 'hits' ][ 0 ] );
	}

	public function test_post_search_highlight_returns_formatted_field() {
		$this->seedIndex( 'post', [
			[ 'id' => 1, 'post_title' => 'Hello world' ],
		] );

		$rest = new WP_Loupe_REST();
		$this->setSchemaManagerStub( $rest, [ 'category' ], [ 'post_date' ], [ 'post_title' ] );

		$response = $rest->handle_search_request_post(
			$this->makeJsonRequest( [
				'q'                     => 'hello',
				'postTypes'             => [ 'post' ],
				'attributesToHighlight' => [ 'post_title' ],
				'highlightStartTag'     => '<mark>',
				'highlightEndTag'       => '</mark>',
			] )
		);

		$this->assertIsArray( $response );
		$this->assertNotEmpty( $response[ 'hits' ] );
		$hit = $response[ 'hits' ][ 0 ];
		$this->assertArrayHasKey( '_formatted', $hit );
		$this->assertArrayHasKey( 'post_title', $hit[ '_formatted' ] );
		$this->assertStringContainsString( '<mark>', $hit[ '_formatted' ][ 'post_title' ] );
		$this->assertStringContainsString( '</mark>', $hit[ '_formatted' ][ 'post_title' ] );
	}

	public function test_post_search_formatted_strips_stored_markup() {
		$this->seedIndex( 'post', [
			[
				'id'           => 1,
				'post_title'   => 'Hello <script>alert(1)</script><img src=x onerror=alert(2)>',
				'post_content' => 'Hello <a href="javascript:alert(3)">there</a>',
			],
		] );

		$rest = new WP_Loupe_REST();
		$this->setSchemaManagerStub( $rest, [], [], [ 'post_title', 'post_content' ] );

		$response = $rest->handle_search_request_post(
			$this->makeJsonRequest( [
				'q'                     => 'hello',
				'postTypes'             => [ 'post' ],
				'attributesToHighlight' => [ 'post_title', 'post_content' ],
				'highlightStartTag'     => '<mark>',
				'highlightEndTag'       => '</mark>',
			] )
		);

		$formatted = $response[ 'hits' ][ 0 ][ '_formatted' ];
		foreach ( [ 'post_title', 'post_content' ] as $field ) {
			$this->assertStringContainsString( '<mark>', $formatted[ $field ] );
			$this->assertDoesNotMatchRegularExpression( '/<\s*(script|img|a)\b/i', $formatted[ $field ] );
		}
	}

	public function test_search_fields_lists_public_types_with_their_allowlists() {
		$GLOBALS[ 'wp_loupe_test_non_public_post_types' ] = [ 'page' ];

		$rest = new WP_Loupe_REST();
		$this->setSchemaManagerStub( $rest, [ 'post_date', 'taxonomy_category', 'bad field' ], [ 'post_date', 'post_title' ] );

		$response = $rest->handle_search_fields_request();

		unset( $GLOBALS[ 'wp_loupe_test_non_public_post_types' ] );

		$this->assertSame( [ 'post' ], array_keys( $response[ 'post_types' ] ) );
		$this->assertSame( [ 'post_date', 'taxonomy_category' ], $response[ 'post_types' ][ 'post' ][ 'filterable' ] );
		$this->assertSame( [ 'post_date', 'post_title' ], $response[ 'post_types' ][ 'post' ][ 'sortable' ] );
		$this->assertIsString( $response[ 'post_types' ][ 'post' ][ 'label' ] );
	}

	public function test_post_search_highlight_accepts_schema_manager_field_entries() {
		$this->seedIndex( 'post', [
			[ 'id' => 1, 'post_title' => 'Hello world' ],
		] );

		$rest = new WP_Loupe_REST();
		// The real schema manager returns indexable fields as [ field, weight ] entries.
		$this->setSchemaManagerStub( $rest, [], [], [ [ 'field' => 'post_title', 'weight' => 2.0 ] ] );

		$response = $rest->handle_search_request_post(
			$this->makeJsonRequest( [
				'q'                     => 'hello',
				'postTypes'             => [ 'post' ],
				'attributesToHighlight' => [ 'post_title' ],
				'highlightStartTag'     => '<mark>',
				'highlightEndTag'       => '</mark>',
			] )
		);

		$this->assertStringContainsString( '<mark>', $response[ 'hits' ][ 0 ][ '_formatted' ][ 'post_title' ] ?? '' );
	}

	public function test_post_search_highlight_unknown_field_is_dropped() {
		$this->seedIndex( 'post', [
			[ 'id' => 1, 'post_title' => 'Hello world' ],
		] );

		$rest = new WP_Loupe_REST();
		$this->setSchemaManagerStub( $rest, [ 'category' ], [ 'post_date' ], [ 'post_title' ] );

		$response = $rest->handle_search_request_post(
			$this->makeJsonRequest( [
				'q'                     => 'hello',
				'postTypes'             => [ 'post' ],
				'attributesToHighlight' => [ 'nonexistent_field' ],
			] )
		);

		// Unknown field dropped => no formatting requested => no _formatted key.
		$this->assertIsArray( $response );
		$this->assertNotEmpty( $response[ 'hits' ] );
		$this->assertArrayNotHasKey( '_formatted', $response[ 'hits' ][ 0 ] );
	}

	public function test_post_search_highlight_tag_is_sanitized() {
		$this->seedIndex( 'post', [
			[ 'id' => 1, 'post_title' => 'Hello world' ],
		] );

		$rest = new WP_Loupe_REST();
		$this->setSchemaManagerStub( $rest, [ 'category' ], [ 'post_date' ], [ 'post_title' ] );

		$response = $rest->handle_search_request_post(
			$this->makeJsonRequest( [
				'q'                     => 'hello',
				'postTypes'             => [ 'post' ],
				'attributesToHighlight' => [ 'post_title' ],
				'highlightStartTag'     => '<script>alert(1)</script>',
				'highlightEndTag'       => '</em>',
			] )
		);

		$this->assertIsArray( $response );
		$hit = $response[ 'hits' ][ 0 ];
		$this->assertArrayHasKey( '_formatted', $hit );
		$this->assertStringNotContainsString( '<script>', $hit[ '_formatted' ][ 'post_title' ] );
	}

	public function test_post_search_invalid_highlight_type_returns_error() {
		$this->seedIndex( 'post', [
			[ 'id' => 1, 'post_title' => 'Hello world' ],
		] );

		$rest = new WP_Loupe_REST();
		$this->setSchemaManagerStub( $rest, [ 'category' ], [ 'post_date' ], [ 'post_title' ] );

		$result = $rest->handle_search_request_post(
			$this->makeJsonRequest( [
				'q'                     => 'hello',
				'postTypes'             => [ 'post' ],
				'attributesToHighlight' => 'post_title',
			] )
		);

		$this->assertInstanceOf( '\\WP_Error', $result );
		$this->assertSame( 'wp_loupe_invalid_highlight', $result->get_error_code() );
	}
}
