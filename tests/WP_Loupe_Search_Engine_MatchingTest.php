<?php
namespace Soderlind\Plugin\LoupeSearch\Tests;

use PHPUnit\Framework\TestCase;
use Soderlind\Plugin\LoupeSearch\WP_Loupe_Search_Engine;

/**
 * Multi-word queries require every word, and widen to any word only when that
 * finds nothing in any post type.
 */
class WP_Loupe_Search_Engine_MatchingTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		global $wp_loupe_test_transients, $wp_loupe_test_filters;
		$wp_loupe_test_transients = [];
		$wp_loupe_test_filters    = [];
	}

	/**
	 * @param array<string,array<string,array<int,array<string,mixed>>>> $hits_by_type Hits per post type, keyed by matching strategy.
	 * @return array{0:WP_Loupe_Search_Engine,1:array<string,object>}
	 */
	private function make_engine( array $hits_by_type ): array {
		$engine = new WP_Loupe_Search_Engine( [], new \stdClass() );
		$loupes = [];
		$fields = [];
		foreach ( $hits_by_type as $post_type => $hits_by_strategy ) {
			$loupes[ $post_type ] = new class( $hits_by_strategy ) {
				/** @var string[] */
				public array $strategies = [];
				/** @var int[] */
				public array $facet_max = [];
				public function __construct( private array $hits_by_strategy ) {
				}
				public function search( $params ) {
					$strategy           = $params->getMatchingStrategy();
					$this->strategies[] = $strategy;
					$this->facet_max[]  = $params->getMaxValuesPerFacet();
					$hits               = $this->hits_by_strategy[ $strategy ] ?? [];
					return new class( $hits ) {
						public function __construct( private array $hits ) {
						}
						public function toArray(): array {
							return [ 'hits' => $this->hits, 'totalHits' => count( $this->hits ), 'processingTimeMs' => 1 ];
						}
					};
				}
			};
			$fields[ $post_type ] = [ 'post_title' => [ 'indexable' => true, 'weight' => 1.0 ] ];
		}

		foreach ( [ 'post_types' => array_keys( $hits_by_type ), 'saved_fields' => $fields, 'loupe' => $loupes ] as $prop => $value ) {
			$ref = new \ReflectionProperty( WP_Loupe_Search_Engine::class, $prop );
			$ref->setAccessible( true );
			$ref->setValue( $engine, $value );
		}

		return [ $engine, $loupes ];
	}

	public function test_all_words_match_skips_fallback(): void {
		[ $engine, $loupes ] = $this->make_engine( [
			'post' => [ 'all' => [ [ 'id' => 1, '_rankingScore' => 0.9 ] ], 'any' => [ [ 'id' => 2, '_rankingScore' => 0.5 ] ] ],
			'page' => [ 'any' => [ [ 'id' => 3, '_rankingScore' => 0.4 ] ] ],
		] );

		$hits = $engine->search( 'pc-en er treg' );

		$this->assertSame( [ 1 ], array_column( $hits, 'id' ) );
		$this->assertSame( [ 'all' ], $loupes[ 'post' ]->strategies );
		$this->assertSame( [ 'all' ], $loupes[ 'page' ]->strategies );
	}

	public function test_falls_back_to_any_word_when_nothing_matches_all(): void {
		[ $engine, $loupes ] = $this->make_engine( [
			'post' => [ 'any' => [ [ 'id' => 2, '_rankingScore' => 0.5 ] ] ],
		] );

		$hits = $engine->search( 'treg xyzzy' );

		$this->assertSame( [ 2 ], array_column( $hits, 'id' ) );
		$this->assertSame( [ 'all', 'any' ], $loupes[ 'post' ]->strategies );
	}

	public function test_advanced_search_falls_back_only_without_hits(): void {
		[ $engine, $loupes ] = $this->make_engine( [
			'post' => [ 'all' => [ [ 'id' => 1 ] ], 'any' => [ [ 'id' => 1 ], [ 'id' => 2 ] ] ],
		] );
		$this->assertSame( 1, $engine->search_advanced( 'pc er treg', [] )[ 'totalHits' ] );
		$this->assertSame( [ 'all' ], $loupes[ 'post' ]->strategies );

		[ $engine, $loupes ] = $this->make_engine( [
			'post' => [ 'any' => [ [ 'id' => 1 ], [ 'id' => 2 ] ] ],
		] );
		$this->assertSame( 2, $engine->search_advanced( 'treg xyzzy', [] )[ 'totalHits' ] );
		$this->assertSame( [ 'all', 'any' ], $loupes[ 'post' ]->strategies );
	}

	public function test_advanced_search_fetches_more_than_a_thousand_hits_in_chunks(): void {
		$engine = new WP_Loupe_Search_Engine( [], new \stdClass() );
		$loupe  = new class() {
			/** @var array<int,array{offset:int,limit:int,facets:array}> */
			public array $calls = [];
			public function search( $params ) {
				$this->calls[] = [ 'offset' => $params->getOffset(), 'limit' => $params->getLimit(), 'facets' => $params->getFacets() ];
				// 2300 matching documents.
				$ids  = range( $params->getOffset() + 1, min( 2300, $params->getOffset() + $params->getLimit() ) );
				$hits = array_map( static fn( int $id ): array => [ 'id' => $id ], $ids );
				return new class( $hits ) {
					public function __construct( private array $hits ) {
					}
					public function toArray(): array {
						return [ 'hits' => $this->hits, 'totalHits' => 2300, 'processingTimeMs' => 1, 'facetDistribution' => [] ];
					}
				};
			}
		};
		foreach ( [ 'post_types' => [ 'post' ], 'saved_fields' => [ 'post' => [] ], 'loupe' => [ 'post' => $loupe ] ] as $prop => $value ) {
			$ref = new \ReflectionProperty( WP_Loupe_Search_Engine::class, $prop );
			$ref->setAccessible( true );
			$ref->setValue( $engine, $value );
		}

		$out = $engine->search_advanced( 'treg', [ 'limit' => 3500, 'facets' => [ 'category' ] ] );

		$this->assertSame( range( 1, 2300 ), array_column( $out[ 'hits' ], 'id' ) );
		$this->assertSame( 2300, $out[ 'totalHits' ] );
		$this->assertSame( [ [ 0, 1000 ], [ 1000, 1000 ], [ 2000, 300 ] ], array_map( static fn( array $c ): array => [ $c[ 'offset' ], $c[ 'limit' ] ], $loupe->calls ), 'Stops at totalHits.' );
		$this->assertSame( [ [ 'category' ], [], [] ], array_column( $loupe->calls, 'facets' ), 'Only the first chunk counts facets.' );
	}

	public function test_advanced_search_does_not_repeat_hits_beyond_an_index_hit_cap(): void {
		$engine = new WP_Loupe_Search_Engine( [], new \stdClass() );
		// Like Loupe with maxTotalHits 1000: totalHits is capped and a deeper offset moves back.
		$loupe = new class() {
			public array $calls = [];
			public function search( $params ) {
				$limit  = min( $params->getLimit(), 1000 );
				$offset = min( $params->getOffset(), 1000 - $limit );
				$this->calls[] = [ $offset, $limit ];
				$hits = array_map( static fn( int $id ): array => [ 'id' => $id ], range( $offset + 1, $offset + $limit ) );
				return new class( $hits ) {
					public function __construct( private array $hits ) {
					}
					public function toArray(): array {
						return [ 'hits' => $this->hits, 'totalHits' => 1000, 'processingTimeMs' => 1, 'facetDistribution' => [] ];
					}
				};
			}
		};
		foreach ( [ 'post_types' => [ 'post' ], 'saved_fields' => [ 'post' => [] ], 'loupe' => [ 'post' => $loupe ] ] as $prop => $value ) {
			$ref = new \ReflectionProperty( WP_Loupe_Search_Engine::class, $prop );
			$ref->setAccessible( true );
			$ref->setValue( $engine, $value );
		}

		$out = $engine->search_advanced( 'capped', [ 'limit' => 1010 ] );

		$this->assertSame( range( 1, 1000 ), array_column( $out[ 'hits' ], 'id' ) );
		$this->assertSame( [ [ 0, 1000 ] ], $loupe->calls, 'No chunk past the index cap.' );
	}

	public function test_advanced_search_cache_key_includes_the_facet_value_limit(): void {
		[ $engine, $loupes ] = $this->make_engine( [
			'post' => [ 'all' => [ [ 'id' => 1 ] ] ],
		] );
		$engine->search_advanced( 'treg', [ 'facets' => [ 'category' ] ] );
		$this->assertSame( [ 10000 ], $loupes[ 'post' ]->facet_max );

		$GLOBALS[ 'wp_loupe_test_filters' ][ 'loupe_search_max_values_per_facet' ] = static fn(): int => 500;
		$engine->search_advanced( 'treg', [ 'facets' => [ 'category' ] ] );
		$this->assertSame( [ 10000, 500 ], $loupes[ 'post' ]->facet_max, 'A changed limit is not served from the cache.' );

		$engine->search_advanced( 'treg', [ 'facets' => [ 'category' ] ] );
		$this->assertSame( [ 10000, 500 ], $loupes[ 'post' ]->facet_max, 'The same limit is served from the cache.' );
	}

	public function test_cleared_search_cache_is_not_served_when_transients_cannot_be_listed(): void {
		global $wp_loupe_test_options;
		unset( $wp_loupe_test_options[ \Soderlind\Plugin\LoupeSearch\WP_Loupe_Utils::SEARCH_CACHE_GENERATION_OPTION ] );
		[ $engine, $loupes ] = $this->make_engine( [
			'post' => [ 'all' => [ [ 'id' => 1 ] ] ],
		] );
		$engine->search_advanced( 'treg', [] );
		$engine->search_advanced( 'treg', [] );
		$this->assertCount( 1, $loupes[ 'post' ]->strategies, 'The second search is served from the cache.' );

		// A persistent object cache keeps transients out of the options table, so only the generation can invalidate them.
		\Soderlind\Plugin\LoupeSearch\WP_Loupe_Utils::clear_search_cache();
		$engine->search_advanced( 'treg', [] );
		$this->assertCount( 2, $loupes[ 'post' ]->strategies, 'Results cached before the index changed are not reused.' );
	}
}
