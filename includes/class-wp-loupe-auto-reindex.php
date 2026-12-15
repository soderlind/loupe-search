<?php
namespace Soderlind\Plugin\LoupeSearch;

/**
 * Rebuilds out-of-date indexes in the background after a plugin update.
 *
 * A bundled Loupe update (engine version) or a changed language mapping makes an
 * existing index report needsReindex(). Once per plugin version, the stale post
 * types are queued and rebuilt by WP-Cron, so sites do not depend on an admin
 * clicking "Reindex". Missing indexes (fresh installs) are left to the admin.
 * A changed hit limit (loupe_search_max_total_hits) queues the post type too.
 *
 * Each post type is built into a shadow directory next to the live index and
 * swapped in when complete, so searches keep using the old index until then.
 * Post saves/deletes during the build are mirrored into the shadow. If the build
 * fails the shadow is discarded and the stale index (and its admin notice) stays.
 * A failed hit limit rebuild is retried with backoff (up to daily), since the new
 * limit is already recorded and would not queue it again.
 *
 * @since 1.5.3
 */
class WP_Loupe_Auto_Reindex {
	public const HOOK           = 'loupe_search_auto_reindex';
	public const VERSION_OPTION = 'loupe_search_version';
	public const STATE_OPTION   = 'loupe_search_auto_reindex_state';

	private const TIME_BUDGET   = 20;
	private const BATCH_SIZE    = 200;
	private const SHADOW_SUFFIX = '.rebuild';
	private const RETRY_DELAY   = 300;
	private const MAX_RETRY     = 86400;

	private WP_Loupe_Search_Engine $engine;
	/** @var array<int,string> */
	private array $post_types;
	private ?string $plugin_version;
	/** @var callable(): WP_Loupe_Indexer */
	private $indexer_factory;
	private ?WP_Loupe_Indexer $indexer = null;
	/** @var array<string,object> Shadow Loupe instances opened in this request. */
	private array $shadows = [];

	/**
	 * @param WP_Loupe_Search_Engine $engine          Engine used to check index readiness.
	 * @param array                  $post_types      Indexed post types.
	 * @param string|null            $plugin_version  Current plugin version; read from the plugin header when null.
	 * @param callable|null          $indexer_factory Returns the indexer used for the rebuild.
	 */
	public function __construct( WP_Loupe_Search_Engine $engine, array $post_types, ?string $plugin_version = null, ?callable $indexer_factory = null ) {
		$this->engine          = $engine;
		$this->post_types      = array_values( array_map( 'strval', $post_types ) );
		$this->plugin_version  = $plugin_version;
		$this->indexer_factory = $indexer_factory ?? static fn() => new WP_Loupe_Indexer( null, false );
	}

	public function register(): void {
		// Not admin_init: sites updated by auto-updates or WP-CLI may not see an admin visit for a long time.
		add_action( 'init', [ $this, 'maybe_schedule' ] );
		add_action( self::HOOK, [ $this, 'run' ] );
		add_action( 'loupe_search_internal_document_added', [ $this, 'mirror_add' ], 10, 3 );
		add_action( 'loupe_search_internal_documents_deleted', [ $this, 'mirror_delete' ], 10, 2 );
	}

	/**
	 * Queue a background rebuild once per plugin version (of the stale indexes), and
	 * when the hit limit of a post type changes (loupe_search_max_total_hits).
	 *
	 * Runs on every request, so it only compares versions and limits. Opening the
	 * indexes to find the stale ones is left to the cron run.
	 */
	public function maybe_schedule(): void {
		$this->maybe_schedule_for_version();
		$this->maybe_schedule_for_hit_limits();
	}

	private function maybe_schedule_for_version(): void {
		$version = $this->get_plugin_version();
		if ( '' === $version || get_option( self::VERSION_OPTION ) === $version ) {
			return;
		}
		update_option( self::VERSION_OPTION, $version );

		// Search cache keys include the version, so old entries are never read; drop them to free space.
		WP_Loupe_Utils::remove_transient( 'loupe_search_cache_' );

		if ( empty( $this->post_types ) ) {
			return;
		}

		$state = [ 'post_types' => $this->post_types ];
		$old   = get_option( self::STATE_OPTION );
		if ( is_array( $old ) && ! empty( $old[ 'force' ] ) ) {
			// Keep pending hit limit rebuilds.
			$state[ 'force' ] = array_values( array_intersect( (array) $old[ 'force' ], $this->post_types ) );
		}
		update_option( self::STATE_OPTION, $state, false );
		$this->schedule();
	}

	/**
	 * Rebuild post types whose hit limit changed. The index is built with the new
	 * limit in a shadow directory; until it is swapped in, WP_Loupe_Factory opens the
	 * live index with the limit it was built with, so it is never migrated in place.
	 */
	private function maybe_schedule_for_hit_limits(): void {
		$changed = WP_Loupe_Factory::record_max_total_hits( $this->post_types );
		if ( empty( $changed ) ) {
			return;
		}
		WP_Loupe_Utils::remove_transient( 'loupe_search_cache_' );

		$state = get_option( self::STATE_OPTION );
		if ( ! is_array( $state ) || empty( $state[ 'post_types' ] ) ) {
			$state = [ 'post_types' => [] ];
		}
		$state[ 'post_types' ] = array_values( array_unique( array_merge( (array) $state[ 'post_types' ], $changed ) ) );
		$state[ 'force' ]      = array_values( array_unique( array_merge( (array) ( $state[ 'force' ] ?? [] ), $changed ) ) );
		if ( isset( $state[ 'queue' ] ) ) {
			// A rebuild is under way; a post type being built now is built again with the new limit.
			$state[ 'queue' ] = array_values( array_unique( array_merge( (array) $state[ 'queue' ], $changed ) ) );
		}
		update_option( self::STATE_OPTION, $state, false );
		$this->schedule();
	}

	/**
	 * Cron callback: advance the rebuild within a time budget, then reschedule.
	 *
	 * State: post_types (queued), force (rebuilt even when not stale, e.g. after a
	 * hit limit change), queue (post types left), post_type (being built), after
	 * (last post ID), attempts (failed runs of the forced rebuilds).
	 * At most one post type is completed per request: Loupe keeps each opened
	 * index (and its tokenizer cache) in memory until the request ends.
	 */
	public function run(): void {
		$state = get_option( self::STATE_OPTION );
		if ( ! is_array( $state ) || empty( $state[ 'post_types' ] ) ) {
			return;
		}

		if ( ! isset( $state[ 'queue' ] ) ) {
			// Skip post types an admin or WP-CLI already rebuilt since queueing.
			$state[ 'queue' ]     = $this->get_stale_post_types( (array) $state[ 'post_types' ], (array) ( $state[ 'force' ] ?? [] ) );
			$state[ 'post_type' ] = null;
			$state[ 'after' ]     = 0;
		}

		try {
			$deadline = microtime( true ) + self::TIME_BUDGET;
			while ( microtime( true ) < $deadline ) {
				if ( null === $state[ 'post_type' ] ) {
					if ( empty( $state[ 'queue' ] ) ) {
						$this->finish();
						return;
					}
					$state[ 'post_type' ] = (string) array_shift( $state[ 'queue' ] );
					$state[ 'after' ]     = 0;
					$this->forget_shadows( $state[ 'post_type' ] );
					$this->delete_directory( $this->get_shadow_path( $state[ 'post_type' ] ) );
					if ( WP_Loupe_Partitions::is_partitioned( $state[ 'post_type' ] ) ) {
						// Create every partition, so ones without posts are not reported missing.
						foreach ( $this->open_shadow_target( $state[ 'post_type' ] ) as $shadow ) {
							$shadow->deleteAllDocuments();
						}
					}
					// Mirror edits from now on; the batches pick up everything else.
					update_option( self::STATE_OPTION, $state, false );
				}

				$post_type = $state[ 'post_type' ];
				$last_id   = $this->get_indexer()->index_batch_into( $this->open_shadow_target( $post_type ), $post_type, (int) $state[ 'after' ], self::BATCH_SIZE );

				if ( $last_id > 0 ) {
					$state[ 'after' ] = $last_id;
					continue;
				}

				$this->swap( $post_type );
				$state[ 'post_type' ] = null;
				if ( empty( $state[ 'queue' ] ) ) {
					$this->finish();
					return;
				}
				break;
			}
		} catch (\Throwable $e) {
			// Keep the stale live index (still searchable, still flagged by the admin notice).
			WP_Loupe_Utils::debug_log( 'Background reindex failed: ' . $e->getMessage(), 'WP Loupe' );
			if ( ! empty( $state[ 'post_type' ] ) ) {
				$this->forget_shadows( (string) $state[ 'post_type' ] );
				$this->delete_directory( $this->get_shadow_path( (string) $state[ 'post_type' ] ) );
			}
			$this->retry_forced( $state );
			return;
		}

		update_option( self::STATE_OPTION, $state, false );
		$this->schedule();
	}

	/**
	 * Mirror a document saved to the live index into the shadow being built.
	 *
	 * @param string $post_type
	 * @param array  $document
	 * @param string $partition Partition the document belongs to.
	 */
	public function mirror_add( $post_type, $document, $partition = '' ): void {
		$post_type = (string) $post_type;
		if ( ! $this->is_building( $post_type ) ) {
			return;
		}
		$partition = (string) $partition;
		try {
			foreach ( WP_Loupe_Partitions::all( $post_type ) as $other ) {
				if ( $other !== $partition ) {
					$this->open_shadow( $post_type, $other )->deleteDocuments( [ ( (array) $document )[ 'id' ] ?? 0 ] );
				}
			}
			$this->open_shadow( $post_type, $partition )->addDocument( (array) $document );
		} catch (\Throwable $e) {
			WP_Loupe_Utils::debug_log( 'Background reindex mirror failed: ' . $e->getMessage(), 'WP Loupe' );
		}
	}

	/**
	 * Mirror documents deleted from the live index into the shadow being built.
	 *
	 * @param string $post_type
	 * @param array  $ids
	 */
	public function mirror_delete( $post_type, $ids ): void {
		$post_type = (string) $post_type;
		if ( ! $this->is_building( $post_type ) ) {
			return;
		}
		try {
			foreach ( WP_Loupe_Partitions::all( $post_type ) as $partition ) {
				$this->open_shadow( $post_type, $partition )->deleteDocuments( array_values( (array) $ids ) );
			}
		} catch (\Throwable $e) {
			WP_Loupe_Utils::debug_log( 'Background reindex mirror failed: ' . $e->getMessage(), 'WP Loupe' );
		}
	}

	/**
	 * Remove scheduled work and stored state (deactivation/uninstall).
	 */
	public static function clear(): void {
		wp_clear_scheduled_hook( self::HOOK );
		delete_option( self::STATE_OPTION );
	}

	/**
	 * @param array $post_types
	 * @param array $force      Post types to rebuild when they are not stale, unless their index is missing.
	 * @return array<int,string>
	 */
	private function get_stale_post_types( array $post_types, array $force = [] ): array {
		$force = array_map( 'strval', $force );
		$stale = [];
		foreach ( $post_types as $post_type ) {
			$status = $this->engine->is_index_ready( (string) $post_type );
			$reason = $status[ 'reason' ] ?? null;
			if ( 'index_needs_reindex' === $reason
				|| ( in_array( (string) $post_type, $force, true ) && ( ! empty( $status[ 'ready' ] ) ) ) ) {
				$stale[] = (string) $post_type;
			}
		}
		return $stale;
	}

	/**
	 * After a failed run, keep the unfinished hit limit rebuilds and retry them later.
	 * Their new limit is already recorded, so maybe_schedule() would not queue them
	 * again and the old limit would stay in use. Other post types are given up.
	 *
	 * @param array $state Run state at the failure.
	 */
	private function retry_forced( array $state ): void {
		$left  = array_merge( [ (string) ( $state[ 'post_type' ] ?? '' ) ], (array) ( $state[ 'queue' ] ?? [] ) );
		$retry = array_values( array_intersect( array_unique( array_map( 'strval', (array) ( $state[ 'force' ] ?? [] ) ) ), $left ) );
		if ( empty( $retry ) ) {
			$this->finish();
			return;
		}
		$attempts = (int) ( $state[ 'attempts' ] ?? 0 ) + 1;
		update_option( self::STATE_OPTION, [ 'post_types' => $retry, 'force' => $retry, 'attempts' => $attempts ], false );
		WP_Loupe_Index_Notice::flush();
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + min( self::MAX_RETRY, self::RETRY_DELAY * 2 ** ( min( $attempts, 10 ) - 1 ) ), self::HOOK );
		}
	}

	private function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
	}

	/**
	 * Whether a shadow index for the post type is being built right now.
	 */
	private function is_building( string $post_type ): bool {
		$state = get_option( self::STATE_OPTION );
		if ( ! is_array( $state ) || ( $state[ 'post_type' ] ?? null ) !== $post_type ) {
			return false;
		}
		return is_dir( $this->get_shadow_path( $post_type ) );
	}

	/**
	 * Shadow index for one partition, stored like the live index: the unnamed
	 * partition in the shadow directory itself, named ones in subdirectories.
	 *
	 * @return \Soderlind\Plugin\LoupeSearch\Vendor\Loupe\Loupe\Loupe
	 */
	private function open_shadow( string $post_type, string $partition = '' ) {
		$key = "{$post_type}/{$partition}";
		if ( ! isset( $this->shadows[ $key ] ) ) {
			$path                  = $this->get_shadow_path( $post_type ) . ( '' === $partition ? '' : '/' . $partition );
			// A new shadow gets the current hit limit; a populated one keeps the limit it is
			// being built with, so a limit change during the build does not migrate it.
			$this->shadows[ $key ] = WP_Loupe_Factory::create_loupe_instance_at( $post_type, WP_Loupe_Partitions::language( $partition, $post_type ), $path );
		}
		return $this->shadows[ $key ];
	}

	/**
	 * Where a rebuild batch writes: the shadow, or a partition => shadow map.
	 *
	 * @return \Soderlind\Plugin\LoupeSearch\Vendor\Loupe\Loupe\Loupe|array<string,\Soderlind\Plugin\LoupeSearch\Vendor\Loupe\Loupe\Loupe>
	 */
	private function open_shadow_target( string $post_type ) {
		$partitions = WP_Loupe_Partitions::all( $post_type );
		if ( [ '' ] === $partitions ) {
			return $this->open_shadow( $post_type );
		}
		$target = [];
		foreach ( $partitions as $partition ) {
			$target[ $partition ] = $this->open_shadow( $post_type, $partition );
		}
		return $target;
	}

	private function forget_shadows( string $post_type ): void {
		foreach ( array_keys( $this->shadows ) as $key ) {
			if ( 0 === strpos( $key, "{$post_type}/" ) ) {
				unset( $this->shadows[ $key ] );
			}
		}
	}

	/**
	 * Replace the live index with the completed shadow.
	 */
	private function swap( string $post_type ): void {
		$live   = $this->get_live_path( $post_type );
		$shadow = $this->get_shadow_path( $post_type );
		$old    = $live . '.old';

		$this->forget_shadows( $post_type );
		$this->delete_directory( $old );
		if ( is_dir( $live ) && ! rename( $live, $old ) ) {
			throw new \RuntimeException( "Could not move {$live} aside." );
		}
		if ( ! rename( $shadow, $live ) ) {
			if ( is_dir( $old ) ) {
				rename( $old, $live );
			}
			throw new \RuntimeException( "Could not move {$shadow} into place." );
		}
		$this->delete_directory( $old );
		WP_Loupe_Factory::clear_instance_cache( $post_type );
		// Searches during the build may have cached results from the old index.
		WP_Loupe_Utils::remove_transient( 'loupe_search_cache_' );
	}

	private function get_live_path( string $post_type ): string {
		return rtrim( WP_Loupe_DB::get_instance()->get_base_path(), '/' ) . '/' . $post_type;
	}

	private function get_shadow_path( string $post_type ): string {
		return $this->get_live_path( $post_type ) . self::SHADOW_SUFFIX;
	}

	private function delete_directory( string $path ): void {
		if ( ! is_dir( $path ) ) {
			return;
		}
		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			$item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	private function get_indexer(): WP_Loupe_Indexer {
		if ( null === $this->indexer ) {
			$this->indexer = ( $this->indexer_factory )();
		}
		return $this->indexer;
	}

	private function finish(): void {
		delete_option( self::STATE_OPTION );
		WP_Loupe_Index_Notice::flush();
	}

	private function get_plugin_version(): string {
		if ( null === $this->plugin_version ) {
			$data                 = get_file_data( LOUPE_SEARCH_FILE, [ 'Version' => 'Version' ] );
			$this->plugin_version = (string) ( $data[ 'Version' ] ?? '' );
		}
		return $this->plugin_version;
	}
}
