<?php
namespace Soderlind\Plugin\LoupeSearch;

use Soderlind\Plugin\LoupeSearch\Vendor\Loupe\Loupe\Config\TypoTolerance;
use Soderlind\Plugin\LoupeSearch\Vendor\Loupe\Loupe\Configuration;
use Soderlind\Plugin\LoupeSearch\Vendor\Loupe\Loupe\LoupeFactory;
use Soderlind\Plugin\LoupeSearch\Vendor\Loupe\Matcher\Tokenizer\LocaleConfiguration\German\GermanNormalizer;
use Soderlind\Plugin\LoupeSearch\Vendor\Loupe\Matcher\Tokenizer\Normalizer\Normalizer;
use Soderlind\Plugin\LoupeSearch\Vendor\Wamania\Snowball\StemmerFactory;

/**
 * Factory class for creating Loupe instances
 *
 * @package Soderlind\Plugin\LoupeSearch
 * @since 0.1.6
 */
class WP_Loupe_Factory {
	public const DEFAULT_MAX_TOTAL_HITS = 1000;
	/** Option holding the recorded per-post-type hit limits: limits (current) and history (previous ones). */
	public const MAX_TOTAL_HITS_OPTION = 'loupe_search_max_total_hits';
	private const MAX_TOTAL_HITS_HISTORY = 5;

	/**
	 * Fields that are safe to use as sortable attributes in Loupe
	 * Only simple scalar data types like strings and numbers can be sortable
	 */
	private static $sortable_field_types = [
		'post_date',
		'post_modified',
		'post_title',
		'post_name',
		'post_author',
	];

	/**
	 * Fields that are known to be non-scalar and cannot be sortable
	 */
	private static $non_scalar_field_types = [
		'post_content', // Often contains complex HTML
		'post_excerpt', // May contain HTML
	];

	/**
	 * Cache of Loupe instances by post type
	 */
	private static $instance_cache = [];

	/**
	 * Create a Loupe search instance
	 *
	 * @since 0.1.6
	 * @param string $post_type Post type to create instance for.
	 * @param string $lang Language code.
	 * @param WP_Loupe_DB $db Database instance.
	 * @param string $partition Optional index partition, see WP_Loupe_Partitions.
	 * @return \Soderlind\Plugin\LoupeSearch\Vendor\Loupe\Loupe\Loupe Loupe instance
	 */
	public static function create_loupe_instance( string $post_type, string $lang, WP_Loupe_DB $db, string $partition = '' ): \Soderlind\Plugin\LoupeSearch\Vendor\Loupe\Loupe\Loupe {
		// Generate cache key
		$cache_key = "{$post_type}:{$lang}:{$partition}";

		// Return cached instance if available
		if ( isset( self::$instance_cache[ $cache_key ] ) ) {
			return self::$instance_cache[ $cache_key ];
		}

		$instance = self::create_loupe_instance_at( $post_type, $lang, $db->get_db_path( $post_type, $partition ) );

		// Cache the instance
		self::$instance_cache[ $cache_key ] = $instance;

		return $instance;
	}

	/**
	 * Create (or reuse) the Loupe instance for one partition of a post type's index,
	 * using the partition's language.
	 *
	 * @since 1.6.0
	 * @param string      $post_type Post type.
	 * @param string      $partition Partition name, '' when not partitioned.
	 * @param WP_Loupe_DB $db        Database instance.
	 * @return \Soderlind\Plugin\LoupeSearch\Vendor\Loupe\Loupe\Loupe
	 */
	public static function create_partition_instance( string $post_type, string $partition, WP_Loupe_DB $db ): \Soderlind\Plugin\LoupeSearch\Vendor\Loupe\Loupe\Loupe {
		return self::create_loupe_instance( $post_type, WP_Loupe_Partitions::language( $partition, $post_type ), $db, $partition );
	}

	/**
	 * Create an uncached Loupe instance for a post type at an explicit directory,
	 * e.g. a shadow index that is built before replacing the live one.
	 *
	 * @since 1.5.3
	 * @param string $post_type Post type whose field configuration to use.
	 * @param string $lang      Language code.
	 * An existing index is opened with the hit limit it was built with when that differs
	 * from the current one (see get_max_total_hits()): opening it with another limit
	 * makes Loupe migrate the whole index in place on the next write, which fails on
	 * large indexes. WP_Loupe_Auto_Reindex rebuilds it with the new limit instead.
	 *
	 * @since 1.5.3
	 * @since 1.8.3 Added the `$match_built_limit` parameter.
	 * @param string $post_type         Post type whose field configuration to use.
	 * @param string $lang              Language code.
	 * @param string $path              Index directory.
	 * @param bool   $match_built_limit Reuse the hit limit an existing index was built with. Pass
	 *                                  false when (re)building the index with the current limit.
	 * @return \Soderlind\Plugin\LoupeSearch\Vendor\Loupe\Loupe\Loupe
	 */
	public static function create_loupe_instance_at( string $post_type, string $lang, string $path, bool $match_built_limit = true ): \Soderlind\Plugin\LoupeSearch\Vendor\Loupe\Loupe\Loupe {
		$field_config  = self::get_field_configuration( $post_type );
		$attributes    = self::extract_attributes_from_fields( $field_config );
		$configuration = self::build_configuration( $attributes, $lang );
		$limit         = self::get_max_total_hits( $post_type );
		$history       = self::get_max_total_hits_history( $post_type );
		// Sites that never change the limit skip the needsReindex() check below.
		$check   = $match_built_limit
			&& ( self::DEFAULT_MAX_TOTAL_HITS !== $limit || [] !== $history )
			&& file_exists( rtrim( $path, '/' ) . '/loupe.db' );
		$factory = new LoupeFactory();
		$loupe   = $factory->create( $path, $configuration->withMaxTotalHits( $limit ) );
		if ( ! $check ) {
			return $loupe;
		}

		try {
			if ( ! $loupe->needsReindex() ) {
				return $loupe;
			}
			$others = array_diff( array_unique( array_merge( [ self::DEFAULT_MAX_TOTAL_HITS ], array_reverse( $history ) ) ), [ $limit ] );
			foreach ( $others as $other ) {
				$candidate = $factory->create( $path, $configuration->withMaxTotalHits( $other ) );
				if ( ! $candidate->needsReindex() ) {
					return $candidate;
				}
			}
		} catch (\Throwable $e) {
			WP_Loupe_Utils::debug_log( 'Could not match the hit limit of the index: ' . $e->getMessage(), 'WP Loupe' );
		}

		// Stale for another reason (e.g. a Loupe update): keep the current limit.
		return $loupe;
	}

	/**
	 * Get field configuration for a post type, creating defaults if needed
	 * 
	 * @param string $post_type Post type to get configuration for
	 * @return array Field configuration
	 */
	private static function get_field_configuration( string $post_type ): array {
		// Get all saved fields
		$all_saved_fields = get_option( 'loupe_search_fields', [] );
		$needs_save       = false;

		// If settings don't exist for this post type, create defaults
		if ( ! is_array( $all_saved_fields ) ) {
			$all_saved_fields = [];
			$needs_save       = true;
		}

		if ( ! isset( $all_saved_fields[ $post_type ] ) ) {
			$needs_save = true;

			// Set default fields for this post type
			$all_saved_fields[ $post_type ] = [
				'post_title'   => [
					'indexable'      => true,
					'weight'         => 2.0,
					'filterable'     => true,
					'sortable'       => true,
					'sort_direction' => 'desc',
				],
				'post_content' => [
					'indexable'  => true,
					'weight'     => 1.0,
					'filterable' => true,
					'sortable'   => false,
				],
				'post_date'    => [
					'indexable'      => true,
					'weight'         => 1.0,
					'filterable'     => true,
					'sortable'       => true,
					'sort_direction' => 'desc',
				],
			];

			// Add taxonomy fields
			self::add_taxonomy_fields( $post_type, $all_saved_fields[ $post_type ] );
		}

		// Save if needed
		if ( $needs_save ) {
			update_option( 'loupe_search_fields', $all_saved_fields );
		}

		return $all_saved_fields[ $post_type ] ?? [];
	}

	/**
	 * Add taxonomy fields to the field configuration
	 * 
	 * @param string $post_type Post type
	 * @param array &$fields Fields array to modify
	 */
	private static function add_taxonomy_fields( string $post_type, array &$fields ): void {
		$taxonomies = get_object_taxonomies( $post_type, 'objects' );
		foreach ( $taxonomies as $tax_name => $tax_obj ) {
			if ( $tax_obj->show_ui ) {
				$fields[ 'taxonomy_' . $tax_name ] = [
					'indexable'  => true,
					'weight'     => 1.5,
					'filterable' => true,
					'sortable'   => false // Taxonomies are arrays, not scalar
				];
			}
		}
	}

	/**
	 * Extract searchable, filterable, and sortable attributes from field configuration
	 * 
	 * @param array $fields Field configuration
	 * @return array Attributes for indexable, filterable, and sortable fields
	 */
	private static function extract_attributes_from_fields( array $fields ): array {
		$attributes = [
			'indexable'  => [],
			'filterable' => [],
			'sortable'   => [],
		];

		$indexable = [];

		foreach ( $fields as $field_name => $settings ) {
			if ( ! empty( $settings[ 'indexable' ] ) ) {
				$indexable[] = [
					'name'   => $field_name,
					'weight' => isset( $settings[ 'weight' ] ) ? (float) $settings[ 'weight' ] : 1.0,
				];
			}

			if ( ! empty( $settings[ 'filterable' ] ) ) {
				$attributes[ 'filterable' ][] = $field_name;
			}

			if ( ! empty( $settings[ 'sortable' ] ) ) {
				$attributes[ 'sortable' ][] = $field_name;
			}
		}

		// Loupe has no numeric per-field boost; searchable-attribute order drives
		// relevance (earlier = more important). Order heavier fields first so weights
		// influence ranking (issue #51). usort is stable in PHP 8.0+, so fields with
		// equal weight keep their original configuration order.
		usort( $indexable, static fn( array $a, array $b ): int => $b[ 'weight' ] <=> $a[ 'weight' ] );
		$attributes[ 'indexable' ] = array_column( $indexable, 'name' );

		return $attributes;
	}

	/**
	 * Get the Loupe language for the current site locale.
	 *
	 * @since 1.5.1
	 * @return string Language code, see resolve_language().
	 */
	public static function get_site_language(): string {
		$locale   = (string) get_locale();
		$language = self::resolve_language( $locale );

		/**
		 * Filters the language Loupe uses for stemming and tokenization.
		 *
		 * @since 1.5.1
		 * @param string $language Resolved language code, e.g. "no" for nb_NO.
		 * @param string $locale   The WordPress locale.
		 */
		$filtered = apply_filters( 'loupe_search_language', $language, $locale );

		return is_string( $filtered ) && '' !== $filtered ? $filtered : $language;
	}

	/**
	 * Resolve a WordPress locale (or language code) to the code Loupe expects.
	 *
	 * Loupe passes the code straight to its Snowball stemmer, which silently skips
	 * stemming for codes it does not know. Locales are therefore mapped onto the
	 * stemmer's own codes: first by the primary language subtag ("pt_BR" → "pt"),
	 * then by its English name, so "nb_NO" (Norwegian Bokmål) and "nn_NO"
	 * (Norwegian Nynorsk) both become "no". Languages without a stemmer keep their
	 * full primary subtag ("fil", not "fi", which would apply Finnish stemming).
	 *
	 * @since 1.5.1
	 * @param string $locale WordPress locale such as "nb_NO", or a language code.
	 * @return string Language code; "en" when the locale is empty.
	 */
	public static function resolve_language( string $locale ): string {
		$locale = trim( $locale );
		if ( '' === $locale ) {
			return 'en';
		}

		$primary = class_exists( \Locale::class ) ? (string) \Locale::getPrimaryLanguage( $locale ) : '';
		if ( '' === $primary ) {
			$primary = (string) strtok( str_replace( '-', '_', $locale ), '_' );
		}
		$primary = strtolower( $primary );

		if ( ! class_exists( StemmerFactory::class ) ) {
			return $primary;
		}

		$candidates = [ $primary ];
		if ( class_exists( \Locale::class ) ) {
			$name = strtolower( (string) \Locale::getDisplayLanguage( $primary, 'en' ) );
			if ( '' !== $name && $name !== $primary ) {
				$candidates[] = $name;
				$candidates[] = (string) strtok( $name, ' ' );
			}
		}

		foreach ( $candidates as $candidate ) {
			foreach ( StemmerFactory::LANGS as $codes ) {
				if ( in_array( $candidate, $codes, true ) ) {
					return $codes[ 0 ];
				}
			}
		}

		return $primary;
	}

	/**
	 * Maximum number of hits Loupe returns for one search of a post type's index.
	 *
	 * The total shown for a search and the facet counts never exceed it. Loupe stores
	 * the limit in the index configuration, so a changed limit takes effect when
	 * WP_Loupe_Auto_Reindex has rebuilt the index in the background.
	 *
	 * @since 1.8.3
	 * @param string $post_type Post type.
	 * @return int
	 */
	public static function get_max_total_hits( string $post_type ): int {
		/**
		 * Filters the maximum number of hits for one search of a post type's index.
		 *
		 * Raise it for large post types, so totals and facet counts cover every match.
		 * When it changes, the post type's index is rebuilt in the background; searches
		 * use the old limit until then.
		 *
		 * @since 1.8.3
		 * @param int    $max       Maximum number of hits. Default 1000.
		 * @param string $post_type Post type.
		 */
		return max( 1, (int) apply_filters( 'loupe_search_max_total_hits', self::DEFAULT_MAX_TOTAL_HITS, $post_type ) );
	}

	/**
	 * Hit limits a post type's index may have been built with before the current one, oldest first.
	 *
	 * @param string $post_type Post type.
	 * @return array<int,int>
	 */
	private static function get_max_total_hits_history( string $post_type ): array {
		$stored = get_option( self::MAX_TOTAL_HITS_OPTION );
		if ( ! is_array( $stored ) || ! is_array( $stored[ 'history' ][ $post_type ] ?? null ) ) {
			return [];
		}
		return array_values( array_map( 'intval', $stored[ 'history' ][ $post_type ] ) );
	}

	/**
	 * Record the current hit limit of each post type and return those whose limit changed
	 * since the last call. A post type never recorded counts as built with the default.
	 *
	 * @since 1.8.3
	 * @param array<int,string> $post_types Post types.
	 * @return array<int,string> Post types whose limit changed.
	 */
	public static function record_max_total_hits( array $post_types ): array {
		$stored  = get_option( self::MAX_TOTAL_HITS_OPTION );
		$limits  = is_array( $stored[ 'limits' ] ?? null ) ? $stored[ 'limits' ] : [];
		$history = is_array( $stored[ 'history' ] ?? null ) ? $stored[ 'history' ] : [];
		$changed = [];

		foreach ( $post_types as $post_type ) {
			$post_type = (string) $post_type;
			$current   = self::get_max_total_hits( $post_type );
			$previous  = (int) ( $limits[ $post_type ] ?? self::DEFAULT_MAX_TOTAL_HITS );
			if ( $current === $previous ) {
				continue;
			}
			$changed[]              = $post_type;
			$limits[ $post_type ]   = $current;
			$known                  = array_diff( array_map( 'intval', (array) ( $history[ $post_type ] ?? [] ) ), [ $previous, $current ] );
			$known[]                = $previous;
			$known[]                = $current;
			$history[ $post_type ]  = array_values( array_slice( $known, -self::MAX_TOTAL_HITS_HISTORY ) );
		}

		if ( [] !== $changed ) {
			update_option( self::MAX_TOTAL_HITS_OPTION, [ 'limits' => $limits, 'history' => $history ] );
		}
		return $changed;
	}

	/**
	 * Build the Loupe configuration object
	 * 
	 * @param array  $attributes Attributes for configuration
	 * @param string $lang       ISO 639-1 language code from the site locale.
	 * @return Configuration Loupe configuration object
	 */
	private static function build_configuration( array $attributes, string $lang = 'en' ): Configuration {
		$advanced_settings = get_option( 'loupe_search_advanced', [] );

		// Use the site locale for stemming/stopwords instead of hardcoding English
		// (issue #57). An explicit `languages` advanced setting still wins if present.
		$languages = $advanced_settings[ 'languages' ] ?? [];
		$languages = is_array( $languages )
			? array_values( array_unique( array_filter( array_map(
				static fn( $code ) => is_string( $code ) ? self::resolve_language( $code ) : '',
				$languages
			) ) ) )
			: [];
		if ( [] === $languages ) {
			$languages = [ '' !== $lang ? $lang : 'en' ];
		}

		// Create the configuration
		$configuration = Configuration::create()
			->withPrimaryKey( 'id' )
			->withSearchableAttributes( $attributes[ 'indexable' ] )
			->withFilterableAttributes( $attributes[ 'filterable' ] )
			->withSortableAttributes( $attributes[ 'sortable' ] )
			->withMaxQueryTokens( $advanced_settings[ 'max_query_tokens' ] ?? 12 )
			->withMinTokenLengthForPrefixSearch( $advanced_settings[ 'min_prefix_length' ] ?? 3 )
			->withLanguages( $languages )
			->withStopWords( self::get_stop_words( $languages ) )
			->withTypoTolerance( self::configure_typo_tolerance( $advanced_settings ) );

		return $configuration;
	}

	/**
	 * Stop words for the index languages: common words such as "the" or "er" that
	 * Loupe drops from search queries (not from the index). A query made up only of
	 * stop words is searched as typed.
	 *
	 * Bundled lists (includes/stop-words/<code>.php) come from the Snowball project.
	 * The list is part of Loupe's index configuration, so changing it marks the
	 * indexes as needing a rebuild.
	 *
	 * @since 1.5.5
	 * @param string[] $languages Loupe language codes, see resolve_language().
	 * @return string[] Lowercase, unique stop words, including their ASCII-folded spelling.
	 */
	public static function get_stop_words( array $languages ): array {
		$words = [];
		foreach ( $languages as $code ) {
			$file = __DIR__ . '/stop-words/' . $code . '.php';
			if ( is_string( $code ) && preg_match( '/^[a-z]{2,3}$/', $code ) && is_readable( $file ) ) {
				$list  = include $file;
				$words = array_merge( $words, is_array( $list ) ? $list : [] );
			}
		}

		/**
		 * Filters the stop words dropped from search queries.
		 *
		 * Return an empty array to disable stop words. Changing the list requires
		 * the indexes to be rebuilt.
		 *
		 * @since 1.5.5
		 * @param string[] $words     Stop words for the index languages.
		 * @param string[] $languages Loupe language codes.
		 */
		$words = apply_filters( 'loupe_search_stop_words', $words, $languages );

		$words = array_map(
			static fn( $word ) => mb_strtolower( trim( (string) $word ) ),
			array_filter( is_array( $words ) ? $words : [], 'is_scalar' )
		);

		$words = array_filter( $words, static fn( string $word ): bool => '' !== $word );

		// Loupe folds query terms to ASCII before the stop word check ("på" becomes
		// "pa"), so add the folded spelling of each word as well.
		$normalizers = [ new Normalizer() ];
		if ( in_array( 'de', $languages, true ) ) {
			$normalizers[] = new GermanNormalizer( new Normalizer() );
		}
		foreach ( $words as $word ) {
			foreach ( $normalizers as $normalizer ) {
				$words[] = $normalizer->normalize( $word );
			}
		}

		return array_values( array_unique( array_filter( $words, static fn( string $word ): bool => '' !== $word ) ) );
	}

	/**
	 * Configure typo tolerance settings
	 * 
	 * @param array $settings Advanced settings
	 * @return TypoTolerance Configured typo tolerance object
	 */
	private static function configure_typo_tolerance( array $settings ): TypoTolerance {
		// Default to enabled when the setting was never saved, matching the settings
		// UI default. A saved-but-unchecked value is stored as false and disables it
		// (issue #58).
		if ( ! ( $settings[ 'typo_enabled' ] ?? true ) ) {
			return TypoTolerance::disabled();
		}

		$typo = TypoTolerance::create();

		// Apply settings if they exist
		if ( ! empty( $settings[ 'alphabet_size' ] ) ) {
			$typo = $typo->withAlphabetSize( $settings[ 'alphabet_size' ] );
		}

		if ( ! empty( $settings[ 'index_length' ] ) ) {
			$typo = $typo->withIndexLength( $settings[ 'index_length' ] );
		}

		// Configure boolean settings
		$typo = $typo->withFirstCharTypoCountsDouble( ! empty( $settings[ 'first_char_typo_double' ] ) );
		$typo = $typo->withEnabledForPrefixSearch( ! empty( $settings[ 'typo_prefix_search' ] ) );

		// Configure thresholds
		if ( ! empty( $settings[ 'typo_thresholds' ] ) && is_array( $settings[ 'typo_thresholds' ] ) ) {
			$typo = $typo->withTypoThresholds( $settings[ 'typo_thresholds' ] );
		}

		return $typo;
	}

	/**
	 * Clear the instance cache for all post types or a specific one
	 * 
	 * @param string|null $post_type Optional post type to clear cache for
	 */
	public static function clear_instance_cache( ?string $post_type = null ): void {
		if ( $post_type === null ) {
			self::$instance_cache = [];
		} else {
			foreach ( array_keys( self::$instance_cache ) as $key ) {
				if ( strpos( $key, "{$post_type}:" ) === 0 ) {
					unset( self::$instance_cache[ $key ] );
				}
			}
		}
	}

	/**
	 * Determine if a field is safe to use as a sortable attribute
	 * 
	 * @param string $field_name The field name to check
	 * @param string $post_type The post type being processed
	 * @return bool Whether the field can be safely sorted
	 */
	private static function is_safely_sortable( string $field_name, string $post_type ): bool {
		// Core WP fields we know are safely sortable
		if ( in_array( $field_name, self::$sortable_field_types ) ) {
			return true;
		}

		// Fields we know are not safely sortable
		if ( in_array( $field_name, self::$non_scalar_field_types ) ) {
			return false;
		}

		// Check if it's a taxonomy field (these are arrays and not safely sortable)
		if ( strpos( $field_name, 'taxonomy_' ) === 0 ) {
			return false;
		}

		// Core post fields list
		$core_fields = [
			'ID', 'post_author', 'post_date', 'post_date_gmt',
			'post_content', 'post_title', 'post_excerpt',
			'post_status', 'comment_status', 'ping_status',
			'post_password', 'post_name', 'to_ping', 'pinged',
			'post_modified', 'post_modified_gmt', 'post_content_filtered',
			'post_parent', 'guid', 'menu_order', 'post_type', 'post_mime_type', 'comment_count',
		];

		// If not a core field, treat as a meta field
		if ( ! in_array( $field_name, $core_fields ) ) {
			return self::check_meta_field_sortability( $field_name, $post_type );
		}

		// Allow plugins to override for custom field types
		$sortable = apply_filters( "loupe_search_is_safely_sortable_{$post_type}", false, $field_name );
		$sortable = apply_filters_deprecated( "wp_loupe_is_safely_sortable_{$post_type}", array( $sortable, $field_name ), '1.1.0', "loupe_search_is_safely_sortable_{$post_type}" );
		return $sortable;
	}

	/**
	 * Check if a meta field contains only scalar values
	 * 
	 * @param string $field_name Meta field name
	 * @param string $post_type Post type
	 * @return bool Whether the field contains only scalar values
	 */
	private static function check_meta_field_sortability( string $field_name, string $post_type ): bool {
		// Check a sample value
		$args = [
			'post_type'         => $post_type,
			'posts_per_page'    => 5, // Check a few posts for better accuracy
			'meta_key'          => $field_name,
			'meta_value_exists' => true,
			'fields'            => 'ids', // We only need the IDs
		];

		$result = false;

		$query = new \WP_Query( $args );

		if ( $query->have_posts() ) {
			$result = true;
			// Check the meta values from these posts
			foreach ( $query->posts as $post_id ) {
				$value = get_post_meta( $post_id, $field_name, true );

				// Loupe supports geo-point sorting via _geoPoint(field,...).
				// A geo-point meta value is stored as an array: { lat: float, lng: float }.
				if ( self::is_geo_point_meta_value( $value ) ) {
					continue;
				}

				// If we find a non-scalar value, mark as not sortable.
				if ( ! is_scalar( $value ) && $value !== null ) {
					$result = false;
					break;
				}
			}
		}

		// Allow plugins/themes to override meta-field sortability.
		$sortable = apply_filters( "loupe_search_is_safely_sortable_meta_{$post_type}", $result, $field_name );
		$sortable = apply_filters_deprecated( "wp_loupe_is_safely_sortable_meta_{$post_type}", array( $sortable, $field_name ), '1.1.0', "loupe_search_is_safely_sortable_meta_{$post_type}" );
		return (bool) $sortable;
	}

	/**
	 * Determine whether a meta value is a Loupe geo-point.
	 *
	 * Accepts both lng and lon as input keys.
	 */
	private static function is_geo_point_meta_value( $value ): bool {
		if ( ! is_array( $value ) ) {
			return false;
		}
		if ( ! isset( $value[ 'lat' ] ) ) {
			return false;
		}
		if ( ! isset( $value[ 'lng' ] ) && ! isset( $value[ 'lon' ] ) ) {
			return false;
		}

		$lat = $value[ 'lat' ];
		$lng = isset( $value[ 'lng' ] ) ? $value[ 'lng' ] : $value[ 'lon' ];
		if ( ! is_numeric( $lat ) || ! is_numeric( $lng ) ) {
			return false;
		}

		$lat = (float) $lat;
		$lng = (float) $lng;
		return $lat >= -90 && $lat <= 90 && $lng >= -180 && $lng <= 180;
	}

	/**
	 * Validate sortable fields in the settings
	 *
	 * @param array $fields All field settings
	 * @return array Validated field settings
	 */
	public static function validate_sortable_fields( array $fields ): array {
		$updated = false;

		foreach ( $fields as $post_type => &$post_type_fields ) {
			foreach ( $post_type_fields as $field_name => &$settings ) {
				// If marked as sortable but not safely sortable, correct it
				if ( ! empty( $settings[ 'sortable' ] ) && ! self::is_safely_sortable( $field_name, $post_type ) ) {
					$settings[ 'sortable' ] = false;
					$updated              = true;
				}
			}
		}

		// Save the corrected settings if needed
		if ( $updated ) {
			update_option( 'loupe_search_fields', $fields );
		}

		return $fields;
	}

	/**
	 * Public method to check if a field is safely sortable
	 * 
	 * @param string $field_name The field name to check
	 * @param string $post_type The post type being processed
	 * @return bool True if field can be safely sorted
	 */
	public static function check_sortable_field( string $field_name, string $post_type ): bool {
		// Use static cache for frequently checked fields
		static $field_cache = [];
		$cache_key = "{$post_type}:{$field_name}";

		if ( ! isset( $field_cache[ $cache_key ] ) ) {
			$field_cache[ $cache_key ] = self::is_safely_sortable( $field_name, $post_type );
		}

		return $field_cache[ $cache_key ];
	}
}