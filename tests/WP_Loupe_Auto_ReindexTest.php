<?php
namespace {
	if ( ! function_exists( 'wp_next_scheduled' ) ) {
		function wp_next_scheduled( $hook ) {
			return $GLOBALS[ 'wp_loupe_test_scheduled' ][ $hook ] ?? false;
		}
	}
	if ( ! function_exists( 'wp_schedule_single_event' ) ) {
		function wp_schedule_single_event( $timestamp, $hook ) {
			$GLOBALS[ 'wp_loupe_test_scheduled' ][ $hook ] = $timestamp;
			return true;
		}
	}
	if ( ! function_exists( 'wp_schedule_event' ) ) {
		function wp_schedule_event( $timestamp, $recurrence, $hook ) {
			$GLOBALS[ 'wp_loupe_test_scheduled' ][ $hook ] = $timestamp;
			return true;
		}
	}
}

namespace Soderlind\Plugin\LoupeSearch\Tests {

	use PHPUnit\Framework\TestCase;
	use Soderlind\Plugin\LoupeSearch\Vendor\Loupe\Loupe\SearchParameters;
	use Soderlind\Plugin\LoupeSearch\WP_Loupe_Auto_Reindex;
	use Soderlind\Plugin\LoupeSearch\WP_Loupe_DB;
	use Soderlind\Plugin\LoupeSearch\WP_Loupe_Factory;
	use Soderlind\Plugin\LoupeSearch\WP_Loupe_Indexer;
	use Soderlind\Plugin\LoupeSearch\WP_Loupe_Search_Engine;

	class WP_Loupe_Auto_ReindexTest extends TestCase {

		protected function setUp(): void {
			parent::setUp();
			$GLOBALS[ 'wp_loupe_test_scheduled' ] = [];
			delete_option( WP_Loupe_Auto_Reindex::VERSION_OPTION );
			delete_option( WP_Loupe_Auto_Reindex::STATE_OPTION );
			delete_option( WP_Loupe_Factory::MAX_TOTAL_HITS_OPTION );
			// English/German build a large per-index tokenizer cache; keep the tests light.
			$GLOBALS[ 'wp_loupe_test_filters' ][ 'loupe_search_language' ] = static fn() => 'fr';
		}

		/**
		 * @param array<string,string|null> $reasons Post type => not-ready reason (null = ready).
		 */
		private function engine( array $reasons ): WP_Loupe_Search_Engine {
			$engine = $this->createStub( WP_Loupe_Search_Engine::class );
			$engine->method( 'is_index_ready' )->willReturnCallback(
				static fn( string $pt ): array => null === ( $reasons[ $pt ] ?? null )
					? [ 'ready' => true ]
					: [ 'ready' => false, 'reason' => $reasons[ $pt ] ]
			);
			return $engine;
		}

		public function test_queues_every_post_type_once_per_version_without_opening_indexes(): void {
			$engine = $this->createMock( WP_Loupe_Search_Engine::class );
			// Runs on every request: finding the stale indexes is left to the cron run.
			$engine->expects( $this->never() )->method( 'is_index_ready' );
			$auto = new WP_Loupe_Auto_Reindex( $engine, [ 'post', 'page' ], '1.5.3' );

			$auto->maybe_schedule();

			$this->assertSame( [ 'post_types' => [ 'post', 'page' ] ], get_option( WP_Loupe_Auto_Reindex::STATE_OPTION ) );
			$this->assertNotFalse( wp_next_scheduled( WP_Loupe_Auto_Reindex::HOOK ) );
			$this->assertSame( '1.5.3', get_option( WP_Loupe_Auto_Reindex::VERSION_OPTION ) );

			// Same version: nothing is queued again.
			delete_option( WP_Loupe_Auto_Reindex::STATE_OPTION );
			$auto->maybe_schedule();
			$this->assertFalse( get_option( WP_Loupe_Auto_Reindex::STATE_OPTION ) );
		}

		public function test_nothing_is_queued_without_indexed_post_types(): void {
			$auto = new WP_Loupe_Auto_Reindex( $this->engine( [] ), [], '1.5.3' );
			$auto->maybe_schedule();

			$this->assertFalse( get_option( WP_Loupe_Auto_Reindex::STATE_OPTION ) );
			$this->assertFalse( wp_next_scheduled( WP_Loupe_Auto_Reindex::HOOK ) );
		}

		public function test_version_check_runs_on_every_request_not_only_in_the_admin(): void {
			$GLOBALS[ 'wp_loupe_test_hooks' ] = [];
			$auto = new WP_Loupe_Auto_Reindex( $this->engine( [] ), [ 'post' ], '1.5.3' );

			$auto->register();

			$this->assertSame( [ $auto, 'maybe_schedule' ], $GLOBALS[ 'wp_loupe_test_hooks' ][ 'init' ][ 0 ][ 0 ] ?? null );
			$this->assertArrayNotHasKey( 'admin_init', $GLOBALS[ 'wp_loupe_test_hooks' ] );
		}

		private const PT = 'auto_reindex_test';

		protected function tearDown(): void {
			unset( $GLOBALS[ 'wp_loupe_test_filters' ][ 'loupe_search_language' ], $GLOBALS[ 'wp_loupe_test_filters' ][ 'loupe_search_partitions' ], $GLOBALS[ 'wp_loupe_test_filters' ][ 'loupe_search_max_total_hits' ] );
			delete_option( WP_Loupe_Factory::MAX_TOTAL_HITS_OPTION );
			WP_Loupe_Factory::clear_instance_cache();
			$dirs = [];
			foreach ( [ $this->livePath(), $this->livePath() . '2' ] as $live ) {
				array_push( $dirs, $live, $live . '.rebuild', $live . '.old' );
			}
			foreach ( $dirs as $dir ) {
				if ( is_dir( $dir ) ) {
					$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
					foreach ( $items as $item ) {
						$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
					}
					rmdir( $dir );
				}
			}
			parent::tearDown();
		}

		private function livePath(): string {
			return WP_Loupe_DB::get_instance()->get_base_path() . '/' . self::PT;
		}

		private function open( string $path, string $lang = '' ) {
			return WP_Loupe_Factory::create_loupe_instance_at( self::PT, '' === $lang ? WP_Loupe_Factory::get_site_language() : $lang, $path );
		}

		/** A live index built with another language, so it reports needsReindex(). */
		private function seedStaleLive(): void {
			$this->open( $this->livePath(), 'es' )->addDocuments( [ [ 'id' => 1, 'post_title' => 'Old title' ] ] );
		}

		private function ids( $loupe ): array {
			$ids = array_map( 'intval', array_column( $loupe->search( SearchParameters::create()->withQuery( '' )->withHitsPerPage( 100 ) )->toArray()[ 'hits' ], 'id' ) );
			sort( $ids );
			return $ids;
		}

		/**
		 * @param callable $on_batch fn( $shadow, int $after ): int, return last ID or 0.
		 */
		private function indexer( callable $on_batch ): WP_Loupe_Indexer {
			$indexer = $this->createStub( WP_Loupe_Indexer::class );
			$indexer->method( 'index_batch_into' )->willReturnCallback(
				static fn( $shadow, string $pt, int $after ): int => $on_batch( $shadow, $after )
			);
			return $indexer;
		}

		private function auto( WP_Loupe_Indexer $indexer, ?string $reason = 'index_needs_reindex' ): WP_Loupe_Auto_Reindex {
			return new WP_Loupe_Auto_Reindex( $this->engine( [ self::PT => $reason ] ), [ self::PT ], '1.5.3', static fn() => $indexer );
		}

		public function test_run_builds_a_shadow_and_swaps_it_in_when_complete(): void {
			$this->seedStaleLive();
			update_option( WP_Loupe_Auto_Reindex::STATE_OPTION, [ 'post_types' => [ self::PT ] ] );

			$live_during_build = null;
			$indexer           = $this->indexer( function ( $shadow, int $after ) use ( &$live_during_build ): int {
				if ( 0 === $after ) {
					$shadow->addDocuments( [ [ 'id' => 2, 'post_title' => 'New title' ] ] );
					$live_during_build = $this->ids( $this->open( $this->livePath(), 'es' ) );
					return 2;
				}
				return 0;
			} );

			$this->auto( $indexer )->run();

			$this->assertSame( [ 1 ], $live_during_build, 'Live index stays intact while the shadow is built.' );
			$this->assertSame( [ 2 ], $this->ids( $this->open( $this->livePath() ) ) );
			$this->assertDirectoryDoesNotExist( $this->livePath() . '.rebuild' );
			$this->assertDirectoryDoesNotExist( $this->livePath() . '.old' );
			$this->assertFalse( get_option( WP_Loupe_Auto_Reindex::STATE_OPTION ) );
			$this->assertFalse( wp_next_scheduled( WP_Loupe_Auto_Reindex::HOOK ) );
		}

		public function test_run_completes_one_post_type_per_request_and_reschedules(): void {
			$second = self::PT . '2';
			update_option( WP_Loupe_Auto_Reindex::STATE_OPTION, [ 'post_types' => [ self::PT, $second ] ] );

			$built   = [];
			$indexer = $this->createStub( WP_Loupe_Indexer::class );
			$indexer->method( 'index_batch_into' )->willReturnCallback(
				static function ( $shadow, string $pt ) use ( &$built ): int {
					$built[] = $pt;
					return 0;
				}
			);
			$engine = $this->engine( [ self::PT => 'index_needs_reindex', $second => 'index_needs_reindex' ] );
			$auto   = new WP_Loupe_Auto_Reindex( $engine, [ self::PT, $second ], '1.5.3', static fn() => $indexer );

			$auto->run();
			$this->assertSame( [ self::PT ], $built );
			$this->assertSame( [ $second ], get_option( WP_Loupe_Auto_Reindex::STATE_OPTION )[ 'queue' ] );
			$this->assertNotFalse( wp_next_scheduled( WP_Loupe_Auto_Reindex::HOOK ) );

			$GLOBALS[ 'wp_loupe_test_scheduled' ] = [];
			$auto->run();
			$this->assertSame( [ self::PT, $second ], $built );
			$this->assertFalse( get_option( WP_Loupe_Auto_Reindex::STATE_OPTION ) );
			$this->assertFalse( wp_next_scheduled( WP_Loupe_Auto_Reindex::HOOK ) );
		}

		public function test_run_mirrors_edits_made_during_the_build_into_the_shadow(): void {
			$this->seedStaleLive();
			update_option( WP_Loupe_Auto_Reindex::STATE_OPTION, [ 'post_types' => [ self::PT ] ] );

			$auto    = null;
			$indexer = $this->indexer( function ( $shadow, int $after ) use ( &$auto ): int {
				if ( 0 === $after ) {
					$shadow->addDocuments( [ [ 'id' => 2, 'post_title' => 'Two' ], [ 'id' => 3, 'post_title' => 'Three' ] ] );
					// A post is saved and another deleted while the build is in progress.
					$auto->mirror_add( self::PT, [ 'id' => 4, 'post_title' => 'Four' ] );
					$auto->mirror_delete( self::PT, [ 3 ] );
					return 3;
				}
				return 0;
			} );
			$auto = $this->auto( $indexer );

			$auto->run();

			$this->assertSame( [ 2, 4 ], $this->ids( $this->open( $this->livePath() ) ) );
		}

		public function test_run_rebuilds_every_partition_and_mirrors_moves_between_them(): void {
			$this->seedStaleLive();
			$GLOBALS[ 'wp_loupe_test_filters' ][ 'loupe_search_partitions' ] = static fn() => [ 'a', 'b', 'c' ];
			update_option( WP_Loupe_Auto_Reindex::STATE_OPTION, [ 'post_types' => [ self::PT ] ] );

			$auto    = null;
			$indexer = $this->indexer( function ( $shadows, int $after ) use ( &$auto ): int {
				if ( 0 === $after ) {
					$this->assertSame( [ 'a', 'b', 'c' ], array_keys( $shadows ) );
					$shadows[ 'a' ]->addDocuments( [ [ 'id' => 2, 'post_title' => 'Two' ] ] );
					$shadows[ 'b' ]->addDocuments( [ [ 'id' => 3, 'post_title' => 'Three' ] ] );
					// Post 2 moves to partition "b"; post 3 is deleted.
					$auto->mirror_add( self::PT, [ 'id' => 2, 'post_title' => 'Two' ], 'b' );
					$auto->mirror_delete( self::PT, [ 3 ] );
					return 3;
				}
				return 0;
			} );
			$auto = $this->auto( $indexer );

			$auto->run();

			$this->assertSame( [], $this->ids( $this->open( $this->livePath() . '/a' ) ) );
			$this->assertSame( [ 2 ], $this->ids( $this->open( $this->livePath() . '/b' ) ) );
			$this->assertFileExists( $this->livePath() . '/c/loupe.db', 'Empty partitions exist, so the index is not reported missing.' );
			$this->assertFileDoesNotExist( $this->livePath() . '/loupe.db', 'The old unpartitioned index is replaced.' );
		}

		public function test_run_skips_post_types_already_rebuilt(): void {
			update_option( WP_Loupe_Auto_Reindex::STATE_OPTION, [ 'post_types' => [ self::PT ] ] );

			$indexer = $this->createMock( WP_Loupe_Indexer::class );
			$indexer->expects( $this->never() )->method( 'index_batch_into' );

			$this->auto( $indexer, null )->run();

			$this->assertFalse( get_option( WP_Loupe_Auto_Reindex::STATE_OPTION ) );
		}

		private function limit( int $max ): void {
			$GLOBALS[ 'wp_loupe_test_filters' ][ 'loupe_search_max_total_hits' ] = static fn( int $default, string $pt ): int => self::PT === $pt ? $max : $default;
		}

		public function test_a_changed_hit_limit_queues_a_rebuild_without_opening_indexes(): void {
			update_option( WP_Loupe_Auto_Reindex::VERSION_OPTION, '1.5.3' );
			$engine = $this->createMock( WP_Loupe_Search_Engine::class );
			$engine->expects( $this->never() )->method( 'is_index_ready' );
			$auto = new WP_Loupe_Auto_Reindex( $engine, [ self::PT, 'page' ], '1.5.3' );

			$auto->maybe_schedule();
			$this->assertFalse( get_option( WP_Loupe_Auto_Reindex::STATE_OPTION ), 'Unchanged limits queue nothing.' );

			$this->limit( 50000 );
			$auto->maybe_schedule();
			$this->assertSame( [ 'post_types' => [ self::PT ], 'force' => [ self::PT ] ], get_option( WP_Loupe_Auto_Reindex::STATE_OPTION ) );
			$this->assertNotFalse( wp_next_scheduled( WP_Loupe_Auto_Reindex::HOOK ) );

			// Recorded: the next request does not queue it again.
			delete_option( WP_Loupe_Auto_Reindex::STATE_OPTION );
			$auto->maybe_schedule();
			$this->assertFalse( get_option( WP_Loupe_Auto_Reindex::STATE_OPTION ) );
		}

		public function test_a_new_plugin_version_keeps_pending_hit_limit_rebuilds(): void {
			update_option( WP_Loupe_Auto_Reindex::STATE_OPTION, [ 'post_types' => [ self::PT ], 'force' => [ self::PT ] ] );
			( new WP_Loupe_Auto_Reindex( $this->engine( [] ), [ self::PT, 'page' ], '1.8.3' ) )->maybe_schedule();

			$this->assertSame( [ 'post_types' => [ self::PT, 'page' ], 'force' => [ self::PT ] ], get_option( WP_Loupe_Auto_Reindex::STATE_OPTION ) );
		}

		public function test_run_rebuilds_a_ready_index_with_the_new_hit_limit(): void {
			$this->open( $this->livePath() )->addDocuments( [ [ 'id' => 1, 'post_title' => 'Old title' ] ] );
			$this->limit( 50000 );
			WP_Loupe_Factory::record_max_total_hits( [ self::PT ] );
			update_option( WP_Loupe_Auto_Reindex::STATE_OPTION, [ 'post_types' => [ self::PT ], 'force' => [ self::PT ] ] );

			$indexer = $this->indexer( static function ( $shadow, int $after ): int {
				if ( 0 === $after ) {
					$shadow->addDocuments( [ [ 'id' => 2, 'post_title' => 'New title' ] ] );
					return 2;
				}
				return 0;
			} );
			// Not stale by needsReindex(): the live index is opened with the limit it was built with.
			$this->auto( $indexer, null )->run();

			$this->assertSame( [ 2 ], $this->ids( $this->open( $this->livePath() ) ) );
			$this->assertFalse( WP_Loupe_Factory::create_loupe_instance_at( self::PT, WP_Loupe_Factory::get_site_language(), $this->livePath(), false )->needsReindex(), 'Built with the new limit.' );
			$this->assertFalse( get_option( WP_Loupe_Auto_Reindex::STATE_OPTION ) );
		}

		public function test_run_leaves_a_missing_index_to_the_admin_after_a_hit_limit_change(): void {
			update_option( WP_Loupe_Auto_Reindex::STATE_OPTION, [ 'post_types' => [ self::PT ], 'force' => [ self::PT ] ] );
			$indexer = $this->createMock( WP_Loupe_Indexer::class );
			$indexer->expects( $this->never() )->method( 'index_batch_into' );

			$this->auto( $indexer, 'index_missing' )->run();

			$this->assertFalse( get_option( WP_Loupe_Auto_Reindex::STATE_OPTION ) );
		}

		public function test_failed_rebuild_discards_the_shadow_and_keeps_the_live_index(): void {
			$this->seedStaleLive();
			update_option( WP_Loupe_Auto_Reindex::STATE_OPTION, [ 'post_types' => [ self::PT ] ] );

			$indexer = $this->indexer( static function ( $shadow, int $after ): int {
				if ( 0 === $after ) {
					$shadow->addDocuments( [ [ 'id' => 2, 'post_title' => 'Partial' ] ] );
					return 2;
				}
				throw new \RuntimeException( 'disk full' );
			} );

			$this->auto( $indexer )->run();

			$this->assertSame( [ 1 ], $this->ids( $this->open( $this->livePath(), 'es' ) ) );
			$this->assertTrue( $this->open( $this->livePath() )->needsReindex(), 'Still stale, so the admin notice keeps asking for a reindex.' );
			$this->assertDirectoryDoesNotExist( $this->livePath() . '.rebuild' );
			$this->assertFalse( get_option( WP_Loupe_Auto_Reindex::STATE_OPTION ) );
			$this->assertFalse( wp_next_scheduled( WP_Loupe_Auto_Reindex::HOOK ) );
		}

		public function test_failed_hit_limit_rebuild_is_kept_for_a_delayed_retry(): void {
			$this->open( $this->livePath() )->addDocuments( [ [ 'id' => 1, 'post_title' => 'Old title' ] ] );
			$this->limit( 50000 );
			WP_Loupe_Factory::record_max_total_hits( [ self::PT ] );
			update_option( WP_Loupe_Auto_Reindex::STATE_OPTION, [ 'post_types' => [ self::PT ], 'force' => [ self::PT ] ] );

			$indexer = $this->indexer( static function (): int {
				throw new \RuntimeException( 'disk full' );
			} );
			$this->auto( $indexer, null )->run();

			$this->assertSame( [ 'post_types' => [ self::PT ], 'force' => [ self::PT ], 'attempts' => 1 ], get_option( WP_Loupe_Auto_Reindex::STATE_OPTION ) );
			$this->assertGreaterThan( time(), wp_next_scheduled( WP_Loupe_Auto_Reindex::HOOK ), 'Retried later, not in a tight loop.' );
			$this->assertDirectoryDoesNotExist( $this->livePath() . '.rebuild' );

			// The retry builds it with the new limit.
			$GLOBALS[ 'wp_loupe_test_scheduled' ] = [];
			$indexer = $this->indexer( static fn(): int => 0 );
			$this->auto( $indexer, null )->run();
			$this->assertFalse( WP_Loupe_Factory::create_loupe_instance_at( self::PT, WP_Loupe_Factory::get_site_language(), $this->livePath(), false )->needsReindex() );
			$this->assertFalse( get_option( WP_Loupe_Auto_Reindex::STATE_OPTION ) );
		}

		public function test_swap_clears_search_results_cached_during_the_build(): void {
			global $wpdb;
			$this->seedStaleLive();
			update_option( WP_Loupe_Auto_Reindex::STATE_OPTION, [ 'post_types' => [ self::PT ] ] );
			$wpdb->row_results = [ (object) [ 'option_name' => '_transient_loupe_search_cache_test' ] ];

			$indexer = $this->indexer( static function ( $shadow, int $after ): int {
				// A search during the build caches results from the old index.
				set_transient( 'loupe_search_cache_test', [ 'hits' => [ 1 ] ], 3600 );
				return 0;
			} );
			try {
				$this->auto( $indexer )->run();
			} finally {
				$wpdb->row_results = [];
			}

			$this->assertFalse( get_transient( 'loupe_search_cache_test' ) );
		}

		public function test_a_shadow_keeps_its_hit_limit_when_the_limit_changes_during_the_build(): void {
			$this->limit( 50000 );
			WP_Loupe_Factory::record_max_total_hits( [ self::PT ] );
			// Shadow half built with 50000 in an earlier request.
			WP_Loupe_Factory::create_loupe_instance_at( self::PT, WP_Loupe_Factory::get_site_language(), $this->livePath() . '.rebuild', false )
				->addDocuments( [ [ 'id' => 1, 'post_title' => 'One' ] ] );
			WP_Loupe_Factory::clear_instance_cache();
			update_option( WP_Loupe_Auto_Reindex::STATE_OPTION, [ 'post_types' => [ self::PT ], 'force' => [ self::PT ], 'queue' => [], 'post_type' => self::PT, 'after' => 1 ] );

			update_option( WP_Loupe_Auto_Reindex::VERSION_OPTION, '1.5.3' );
			$this->limit( 70000 );
			$auto = $this->auto( $this->indexer( static fn(): int => 0 ), null );
			$auto->maybe_schedule();
			$auto->mirror_add( self::PT, [ 'id' => 2, 'post_title' => 'Two' ] );

			$this->limit( 50000 );
			$this->assertFalse(
				WP_Loupe_Factory::create_loupe_instance_at( self::PT, WP_Loupe_Factory::get_site_language(), $this->livePath() . '.rebuild', false )->needsReindex(),
				'Not migrated to the new limit.'
			);
			$this->assertSame( [ self::PT ], get_option( WP_Loupe_Auto_Reindex::STATE_OPTION )[ 'queue' ], 'Rebuilt again with the new limit.' );
		}
	}
}
