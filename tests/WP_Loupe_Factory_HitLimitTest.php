<?php
namespace Soderlind\Plugin\LoupeSearch\Tests;

use PHPUnit\Framework\TestCase;
use Soderlind\Plugin\LoupeSearch\Vendor\Loupe\Loupe\SearchParameters;
use Soderlind\Plugin\LoupeSearch\WP_Loupe_DB;
use Soderlind\Plugin\LoupeSearch\WP_Loupe_Factory;

class WP_Loupe_Factory_HitLimitTest extends TestCase {
	private const PT = 'hit_limit_test';

	protected function setUp(): void {
		parent::setUp();
		delete_option( WP_Loupe_Factory::MAX_TOTAL_HITS_OPTION );
		// English/German build a large per-index tokenizer cache; keep the tests light.
		$GLOBALS[ 'wp_loupe_test_filters' ][ 'loupe_search_language' ] = static fn() => 'fr';
	}

	protected function tearDown(): void {
		unset( $GLOBALS[ 'wp_loupe_test_filters' ][ 'loupe_search_language' ], $GLOBALS[ 'wp_loupe_test_filters' ][ 'loupe_search_max_total_hits' ] );
		delete_option( WP_Loupe_Factory::MAX_TOTAL_HITS_OPTION );
		WP_Loupe_Factory::clear_instance_cache();
		$dir = $this->path();
		if ( is_dir( $dir ) ) {
			$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $items as $item ) {
				$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
			}
			rmdir( $dir );
		}
		parent::tearDown();
	}

	private function path(): string {
		return WP_Loupe_DB::get_instance()->get_base_path() . '/' . self::PT;
	}

	private function limit( int $max ): void {
		$GLOBALS[ 'wp_loupe_test_filters' ][ 'loupe_search_max_total_hits' ] = static fn( int $default, string $pt ): int => self::PT === $pt ? $max : $default;
	}

	private function open( bool $match_built_limit = true ) {
		return WP_Loupe_Factory::create_loupe_instance_at( self::PT, 'fr', $this->path(), $match_built_limit );
	}

	/** Index built with the given limit. */
	private function build( int $max ): void {
		$this->limit( $max );
		$this->open( false )->addDocuments( [ [ 'id' => 1, 'post_title' => 'Un' ], [ 'id' => 2, 'post_title' => 'Deux' ] ] );
	}

	public function test_max_total_hits_defaults_to_1000_and_is_filterable(): void {
		$this->assertSame( 1000, WP_Loupe_Factory::get_max_total_hits( self::PT ) );
		$this->limit( 50000 );
		$this->assertSame( 50000, WP_Loupe_Factory::get_max_total_hits( self::PT ) );
		$this->assertSame( 1000, WP_Loupe_Factory::get_max_total_hits( 'post' ) );
		$this->limit( 0 );
		$this->assertSame( 1, WP_Loupe_Factory::get_max_total_hits( self::PT ) );
	}

	public function test_an_index_is_opened_with_the_limit_it_was_built_with(): void {
		$this->build( 1000 );
		$this->limit( 50000 );

		$this->assertTrue( $this->open( false )->needsReindex(), 'The new limit does not match the built index.' );

		$loupe = $this->open();
		$this->assertFalse( $loupe->needsReindex() );

		// A write does not migrate the index to the new limit.
		$loupe->addDocument( [ 'id' => 3, 'post_title' => 'Trois' ] );
		$this->assertTrue( $this->open( false )->needsReindex() );
		$this->assertSame( 3, $loupe->search( SearchParameters::create()->withQuery( '' ) )->getTotalHits() );
	}

	public function test_a_previously_recorded_limit_is_matched(): void {
		$this->build( 50000 );
		$this->limit( 50000 );
		WP_Loupe_Factory::record_max_total_hits( [ self::PT ] );
		$this->limit( 80000 );
		WP_Loupe_Factory::record_max_total_hits( [ self::PT ] );

		$this->assertFalse( $this->open()->needsReindex() );
		$this->assertTrue( $this->open( false )->needsReindex() );
	}

	public function test_an_index_stale_for_another_reason_keeps_the_current_limit(): void {
		$this->limit( 50000 );
		WP_Loupe_Factory::create_loupe_instance_at( self::PT, 'es', $this->path(), false )->addDocuments( [ [ 'id' => 1, 'post_title' => 'Uno' ] ] );

		$this->assertTrue( $this->open()->needsReindex() );
	}

	public function test_record_returns_changed_post_types_only(): void {
		$this->assertSame( [], WP_Loupe_Factory::record_max_total_hits( [ self::PT, 'post' ] ) );
		$this->assertFalse( get_option( WP_Loupe_Factory::MAX_TOTAL_HITS_OPTION ), 'Nothing is stored until a limit changes.' );

		$this->limit( 50000 );
		$this->assertSame( [ self::PT ], WP_Loupe_Factory::record_max_total_hits( [ self::PT, 'post' ] ) );
		$this->assertSame( [], WP_Loupe_Factory::record_max_total_hits( [ self::PT, 'post' ] ) );
		$this->assertSame( [ 1000, 50000 ], get_option( WP_Loupe_Factory::MAX_TOTAL_HITS_OPTION )[ 'history' ][ self::PT ] );
	}
}
