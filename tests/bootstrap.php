<?php
// Lightweight PHPUnit bootstrap for WP Loupe.
// No full WP stack; only minimal shims/mocks for functions referenced in unit tests.

require_once __DIR__ . '/../vendor/autoload.php';

// Load the Strauss-scoped dependencies when a production build is present.
// Otherwise (dev checkout, no Strauss build) only the unscoped classes exist, so
// alias them to the prefixed names the plugin source references. Mirrors
// WP_Loupe_Loader: never probe the unscoped names in a real build, because
// Strauss's alias autoloader would try to extend final prefixed classes.
if ( file_exists( __DIR__ . '/../vendor-prefixed/autoload.php' ) ) {
	require_once __DIR__ . '/../vendor-prefixed/autoload.php';
} else foreach ( array(
	'Loupe\\Loupe\\Config\\TypoTolerance',
	'Loupe\\Loupe\\Configuration',
	'Loupe\\Loupe\\Exception\\InvalidDocumentException',
	'Loupe\\Loupe\\Loupe',
	'Loupe\\Loupe\\LoupeFactory',
	'Loupe\\Loupe\\SearchParameters',
	'Wamania\\Snowball\\StemmerFactory',
) as $loupe_class ) {
	$prefixed = 'Soderlind\\Plugin\\LoupeSearch\\Vendor\\' . $loupe_class;
	if ( ! class_exists( $prefixed, false ) && class_exists( $loupe_class ) ) {
		class_alias( $loupe_class, $prefixed );
	}
}

// Ensure Patchwork is loaded before any shim functions are defined.
// This allows Brain Monkey to redefine functions like add_action/add_filter in tests.
require_once __DIR__ . '/../vendor/antecedent/patchwork/Patchwork.php';

require_once __DIR__ . '/wp-shims-hooks.php';

// Basic WP function shims (only those actually touched by tested units). If a test needs more, add here.
// Simple in-memory option store shared across calls.
global $wp_loupe_test_options, $wp_loupe_test_transients;
$wp_loupe_test_options    = [];
$wp_loupe_test_transients = [];

// Simple post/meta store for tests that need post meta and WP_Query.
global $wp_loupe_test_posts, $wp_loupe_test_post_meta;
$wp_loupe_test_posts     = []; // [ post_id => [ 'post_type' => 'post' ] ]
$wp_loupe_test_post_meta = []; // [ post_id => [ meta_key => meta_value ] ]

// Opt-in filter callbacks, keyed by hook name. Empty unless a test registers one.
global $wp_loupe_test_filters;
$wp_loupe_test_filters = [];
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default = false ) {
		global $wp_loupe_test_options;
		return $wp_loupe_test_options[ $name ] ?? $default;
	}
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $name, $value ) {
		global $wp_loupe_test_options;
		$wp_loupe_test_options[ $name ] = $value;
		return true;
	}
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $name ) {
		global $wp_loupe_test_options;
		unset( $wp_loupe_test_options[ $name ] );
		return true;
	}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $tag, $value, ...$args ) {
		global $wp_loupe_test_filters;
		if ( isset( $wp_loupe_test_filters[ $tag ] ) ) {
			return call_user_func( $wp_loupe_test_filters[ $tag ], $value, ...$args );
		}
		return $value;
	}
}
if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = null ) {
		return $text;
	}
}
if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '/' ) {
		return 'https://example.test' . $path;
	}
}

if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( $post_id, $meta_key, $meta_value ) {
		global $wp_loupe_test_post_meta;
		if ( ! isset( $wp_loupe_test_post_meta[ $post_id ] ) ) {
			$wp_loupe_test_post_meta[ $post_id ] = [];
		}
		$wp_loupe_test_post_meta[ $post_id ][ $meta_key ] = $meta_value;
		return true;
	}
}

if ( ! function_exists( 'delete_post_meta' ) ) {
	function delete_post_meta( $post_id, $meta_key, $meta_value = '' ) {
		global $wp_loupe_test_post_meta;
		unset( $wp_loupe_test_post_meta[ $post_id ][ $meta_key ] );
		return true;
	}
}

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post_id, $meta_key, $single = true ) {
		global $wp_loupe_test_post_meta;
		if ( isset( $wp_loupe_test_post_meta[ $post_id ] ) && array_key_exists( $meta_key, $wp_loupe_test_post_meta[ $post_id ] ) ) {
			return $wp_loupe_test_post_meta[ $post_id ][ $meta_key ];
		}
		return $single ? '' : [];
	}
}

if ( ! class_exists( 'WP_Block' ) ) {
	class WP_Block {
		public $context = [];
	}
}

if ( ! class_exists( 'WP_Query' ) ) {
	class WP_Query {
		public $posts = [];
		private $have_posts = false;

		public function __construct( $args = [] ) {
			global $wp_loupe_test_posts, $wp_loupe_test_post_meta;
			$post_type = $args[ 'post_type' ] ?? null;
			$meta_key  = $args[ 'meta_key' ] ?? null;
			$limit     = isset( $args[ 'posts_per_page' ] ) ? (int) $args[ 'posts_per_page' ] : 5;

			$ids = [];
			foreach ( $wp_loupe_test_posts as $id => $row ) {
				if ( $post_type && ( $row[ 'post_type' ] ?? null ) !== $post_type ) {
					continue;
				}
				if ( $meta_key ) {
					$val = $wp_loupe_test_post_meta[ $id ][ $meta_key ] ?? null;
					if ( null === $val || '' === $val ) {
						continue;
					}
				}
				$ids[] = $id;
				if ( count( $ids ) >= $limit ) {
					break;
				}
			}

			$this->posts      = $ids;
			$this->have_posts = ! empty( $ids );
		}

		public function have_posts() {
			return $this->have_posts;
		}
	}
}
if ( ! function_exists( 'untrailingslashit' ) ) {
	function untrailingslashit( $s ) {
		return rtrim( $s, '/' );
	}
}
if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( $s ) {
		return rtrim( (string) $s, '/' ) . '/';
	}
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data ) {
		return json_encode( $data );
	}
}
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) {
		global $wp_loupe_test_transients;
		if ( isset( $wp_loupe_test_transients[ $key ] ) ) {
			$row = $wp_loupe_test_transients[ $key ];
			if ( 0 !== $row[ 'expires' ] && time() > $row[ 'expires' ] ) {
				unset( $wp_loupe_test_transients[ $key ] );
				return false;
			}
			return $row[ 'value' ];
		}
		return false;
	}
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $val, $exp ) {
		global $wp_loupe_test_transients;
		if ( ! is_array( $wp_loupe_test_transients ) ) {
			$wp_loupe_test_transients = [];
		}
		$wp_loupe_test_transients[ $key ] = [ 'value' => $val, 'expires' => $exp ? time() + (int) $exp : 0 ];
		return true;
	}
}
if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $key ) {
		global $wp_loupe_test_transients;
		unset( $wp_loupe_test_transients[ $key ] );
		return true;
	}
}
if ( ! function_exists( 'wp_parse_args' ) ) {
	function wp_parse_args( $args, $defaults = [] ) {
		return array_merge( (array) $defaults, (array) $args );
	}
}
if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( $scheme = 'auth' ) {
		return 'testsalt';
	}
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $u ) {
		return $u;
	}
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = null ) {
		return $text;
	}
}
if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' );
	}
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $t ) {
		return $t;
	}
}
if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $v ) {
		return $v;
	}
}
if ( ! function_exists( 'status_header' ) ) {
	function status_header( $c ) {}
}
// Minimal WP_Filesystem_Direct shim: the directory operations used to delete indexes.
if ( ! class_exists( 'WP_Filesystem_Direct' ) ) {
	class WP_Filesystem_Direct {
		public function __construct( $arg = null ) {
		}
		public function is_dir( $path ) {
			return is_dir( $path );
		}
		public function rmdir( $path, $recursive = false ) {
			if ( ! is_dir( $path ) ) {
				return false;
			}
			foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST ) as $file ) {
				$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
			}
			return rmdir( $path );
		}
	}
}

// Minimal WP_Error shim for tests (subset implementation)
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private $code;
		private $message;
		private $data;
		public function __construct( $code = '', $message = '', $data = [] ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = (array) $data;
		}
		public function get_error_code() {
			return $this->code;
		}
		public function get_error_message() {
			return $this->message;
		}
		public function get_error_data() {
			return $this->data;
		}
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ) {
		return $thing instanceof \WP_Error;
	}
}
if ( ! function_exists( 'get_objects_in_term' ) ) {
	function get_objects_in_term( $term_ids, $taxonomies, $args = [] ) {
		return $GLOBALS[ 'wp_loupe_test_term_objects' ] ?? [];
	}
}
if ( ! function_exists( 'get_query_var' ) ) {
	function get_query_var( $v ) {
		return null;
	}
}
if ( ! function_exists( 'wp_die' ) ) {
	function wp_die() { /* no-op for tests */
	}
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) );
	}
}
if ( ! function_exists( 'absint' ) ) {
	function absint( $maybeint ) {
		return abs( intval( $maybeint ) );
	}
}
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! defined( 'YEAR_IN_SECONDS' ) ) {
	define( 'YEAR_IN_SECONDS', 31536000 );
}
if ( ! defined( 'WP_CONTENT_DIR' ) ) {
	define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/wp-content' );
}
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', sys_get_temp_dir() . '/wp-root/' );
}

// Minimal $wpdb shim for REST meta key discovery queries.
if ( ! isset( $GLOBALS[ 'wpdb' ] ) ) {
	class WP_Loupe_Test_WPDB {
		// Recorded so tests can assert on query parameters; get_col() results are test-injectable.
		public $last_prepare_args = [];
		public $col_results       = [];

		public function prepare( $query, ...$args ) {
			$this->last_prepare_args = $args;
			// Naive sequential replacement for %s / %d placeholders.
			foreach ( $args as $arg ) {
				$replacement = is_int( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'";
				$query       = preg_replace( '/%[sd]/', $replacement, $query, 1 );
			}
			return $query;
		}
		public function esc_like( $text ) {
			return addcslashes( (string) $text, '_%\\' );
		}
		public function get_col( $sql ) {
			return $this->col_results;
		}
		// Transient lookups during the reserved-prefix migration.
		public $row_results = [];
		public function get_results( $sql ) {
			return $this->row_results;
		}
		public $options = 'wp_options';
		public $postmeta = 'wp_postmeta';
		public $posts = 'wp_posts';
	}
	$GLOBALS[ 'wpdb' ] = new WP_Loupe_Test_WPDB();
}

// Additional shims required for REST search test.
if ( ! function_exists( 'get_locale' ) ) {
	function get_locale() {
		return 'en_US';
	}
}
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $cap ) {
		// Tests may set $GLOBALS['wp_loupe_test_user_can'] to simulate a visitor.
		return $GLOBALS[ 'wp_loupe_test_user_can' ] ?? true;
	}
}
if ( ! function_exists( 'rest_sanitize_boolean' ) ) {
	function rest_sanitize_boolean( $value ) {
		if ( is_string( $value ) ) {
			$value = strtolower( $value );
			if ( in_array( $value, [ 'false', '0', '' ], true ) ) {
				return false;
			}
		}
		return (bool) $value;
	}
}
if ( ! function_exists( 'rest_ensure_response' ) ) {
	function rest_ensure_response( $value ) {
		return $value;
	}
}
if ( ! function_exists( 'clean_post_cache' ) ) {
	function clean_post_cache( $post ) {
	}
}
if ( ! function_exists( 'get_post' ) ) {
	function get_post( $id ) {
		if ( isset( $GLOBALS[ 'wp_loupe_test_posts' ][ (int) $id ] ) ) {
			return $GLOBALS[ 'wp_loupe_test_posts' ][ (int) $id ];
		}
		// Provide richer WP_Post-like stub so REST enrichment passes.
		return (object) [
			'ID'            => (int) $id,
			'post_status'   => 'publish',
			'post_type'     => ( (int) $id % 2 === 0 ) ? 'post' : 'page', // alternate types deterministically
			'post_title'    => 'Title ' . $id,
			'post_content'  => 'Content for ' . $id,
			'post_author'   => 1,
			'post_password' => '',
		];
	}
}
if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite() {
		return ! empty( $GLOBALS[ 'wp_loupe_test_is_multisite' ] );
	}
}
if ( ! function_exists( 'wp_count_posts' ) ) {
	function wp_count_posts( $type = 'post' ) {
		$publish = $GLOBALS[ 'wp_loupe_test_published_counts' ][ $type ] ?? 0;
		return (object) [ 'publish' => $publish ];
	}
}
if ( ! function_exists( 'get_current_blog_id' ) ) {
	function get_current_blog_id() {
		return (int) ( $GLOBALS[ 'wp_loupe_test_blog_id' ] ?? 1 );
	}
}
if ( ! function_exists( 'get_post_type' ) ) {
	function get_post_type( $post = null ) {
		$id = is_object( $post ) ? ( $post->ID ?? 0 ) : (int) $post;
		return $GLOBALS[ 'wp_loupe_test_post_types' ][ $id ] ?? 'post';
	}
}
if ( ! function_exists( 'get_post_type_object' ) ) {
	function get_post_type_object( $pt ) {
		$non_public = $GLOBALS[ 'wp_loupe_test_non_public_post_types' ] ?? [];
		return (object) [
			'labels' => (object) [ 'singular_name' => ucfirst( $pt ) ],
			'public' => ! in_array( $pt, (array) $non_public, true ),
		];
	}
}
if ( ! function_exists( 'get_the_title' ) ) {
	function get_the_title( $post ) {
		$id = is_object( $post ) ? $post->ID : $post;
		return 'Title ' . $id;
	}
}
if ( ! function_exists( 'get_permalink' ) ) {
	function get_permalink( $post ) {
		$id = is_object( $post ) ? $post->ID : $post;
		return 'https://example.test/post/' . $id;
	}
}
if ( ! function_exists( 'get_the_excerpt' ) ) {
	function get_the_excerpt( $post ) {
		$id = is_object( $post ) ? $post->ID : $post;
		return 'Excerpt ' . $id;
	}
}
if ( ! function_exists( 'get_the_date' ) ) {
	function get_the_date( $format = '', $post = null ) {
		return '2026-01-01T00:00:00+00:00';
	}
}
if ( ! function_exists( 'get_the_author_meta' ) ) {
	function get_the_author_meta( $field, $user_id = 0 ) {
		return 'Author ' . (int) $user_id;
	}
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $string, $remove_breaks = false ) {
		return trim( strip_tags( (string) $string ) );
	}
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $str ) {
		return trim( preg_replace( '/[\r\n\t ]+/', ' ', wp_strip_all_tags( (string) $str ) ) );
	}
}
if ( ! function_exists( 'wp_kses' ) ) {
	// Minimal test shim: keep allowlisted tags verbatim, drop any other tag while
	// preserving its inner text (mirrors wp_kses's tag-stripping behavior).
	function wp_kses( $content, $allowed_html, $allowed_protocols = [] ) {
		$allowed = array_map( 'strtolower', array_keys( (array) $allowed_html ) );
		return preg_replace_callback(
			'#</?\s*([a-zA-Z0-9]+)([^>]*)>#',
			function ( $m ) use ( $allowed ) {
				return in_array( strtolower( $m[ 1 ] ), $allowed, true ) ? $m[ 0 ] : '';
			},
			(string) $content
		);
	}
}
if ( ! function_exists( 'post_type_exists' ) ) {
	function post_type_exists( $pt ) {
		// Include custom post types referenced in tests.
		return in_array( $pt, [ 'post', 'page', 'hlz_movie' ], true );
	}
}
if ( ! function_exists( 'get_object_taxonomies' ) ) {
	function get_object_taxonomies( $pt ) {
		return [];
	}
}
if ( ! function_exists( 'taxonomy_exists' ) ) {
	function taxonomy_exists( $tax ) {
		global $wp_loupe_test_taxonomies;
		return in_array( $tax, (array) $wp_loupe_test_taxonomies, true );
	}
}
if ( ! function_exists( 'wp_register_ability' ) ) {
	function wp_register_ability( $name, $args = [] ) {
		$GLOBALS[ '__wp_loupe_registered_abilities' ][ $name ] = $args;
		return true;
	}
}
if ( ! function_exists( 'wp_register_ability_category' ) ) {
	function wp_register_ability_category( $slug, $args = [] ) {
		$GLOBALS[ '__wp_loupe_registered_ability_categories' ][ $slug ] = $args;
		return true;
	}
}

// Indexer shims. The revision/autosave/term stores are empty by default, so a post
// looks like an ordinary published post unless a test says otherwise.
global $wp_loupe_test_revisions, $wp_loupe_test_autosaves, $wp_loupe_test_terms, $wp_loupe_test_taxonomies;
$wp_loupe_test_revisions  = []; // [ post_id => true ]
$wp_loupe_test_autosaves  = []; // [ post_id => true ]
$wp_loupe_test_terms      = []; // [ post_id => [ taxonomy => [ term names ] ] ]
$wp_loupe_test_taxonomies = []; // registered taxonomy slugs

if ( ! function_exists( 'wp_is_post_revision' ) ) {
	function wp_is_post_revision( $post_id ) {
		global $wp_loupe_test_revisions;
		return $wp_loupe_test_revisions[ $post_id ] ?? false;
	}
}
if ( ! function_exists( 'wp_is_post_autosave' ) ) {
	function wp_is_post_autosave( $post_id ) {
		global $wp_loupe_test_autosaves;
		return $wp_loupe_test_autosaves[ $post_id ] ?? false;
	}
}
if ( ! function_exists( 'wp_get_post_terms' ) ) {
	function wp_get_post_terms( $post_id, $taxonomy, $args = [] ) {
		global $wp_loupe_test_terms;
		return $wp_loupe_test_terms[ $post_id ][ $taxonomy ] ?? [];
	}
}
if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public $ID            = 0;
		public $post_type     = 'post';
		public $post_status   = 'publish';
		public $post_parent   = 0;
		public $post_password = '';
		public $post_title    = '';
		public $post_content  = '';
		public $post_excerpt  = '';
		public $post_date     = '2026-01-01 00:00:00';

		public function __construct( array $props = [] ) {
			foreach ( $props as $key => $value ) {
				$this->{$key} = $value;
			}
		}
	}
}

// Request-context shims. Tests run as an anonymous front-end request by default.
global $wp_loupe_test_is_admin, $wp_loupe_test_doing_ajax, $wp_loupe_test_deprecated, $wp_loupe_test_textdomains;
$wp_loupe_test_is_admin    = false;
$wp_loupe_test_doing_ajax  = false;
$wp_loupe_test_deprecated  = []; // [ [ function, version, replacement ], … ]
$wp_loupe_test_textdomains = []; // [ [ domain, false, path ], … ]

if ( ! function_exists( 'is_admin' ) ) {
	function is_admin() {
		global $wp_loupe_test_is_admin;
		return (bool) $wp_loupe_test_is_admin;
	}
}
if ( ! function_exists( 'wp_doing_ajax' ) ) {
	function wp_doing_ajax() {
		global $wp_loupe_test_doing_ajax;
		return (bool) $wp_loupe_test_doing_ajax;
	}
}
if ( ! function_exists( '_deprecated_function' ) ) {
	function _deprecated_function( $function, $version, $replacement = '' ) {
		global $wp_loupe_test_deprecated;
		$wp_loupe_test_deprecated[] = [ $function, $version, $replacement ];
	}
}
if ( ! function_exists( 'plugin_basename' ) ) {
	function plugin_basename( $file ) {
		return 'loupe-search/' . basename( $file );
	}
}
if ( ! function_exists( 'load_plugin_textdomain' ) ) {
	function load_plugin_textdomain( $domain, $abs_rel_path = false, $plugin_rel_path = '' ) {
		global $wp_loupe_test_textdomains;
		$wp_loupe_test_textdomains[] = [ $domain, $abs_rel_path, $plugin_rel_path ];
		return true;
	}
}

// The loader resolves its own source files against these.
if ( ! defined( 'LOUPE_SEARCH_PATH' ) ) {
	define( 'LOUPE_SEARCH_PATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'LOUPE_SEARCH_FILE' ) ) {
	define( 'LOUPE_SEARCH_FILE', dirname( __DIR__ ) . '/loupe-search.php' );
}

// Shut down Monkey after suite.
// (No shutdown handler needed in this lightweight bootstrap)
