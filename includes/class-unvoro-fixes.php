<?php
/**
 * One-click technical-SEO fixes (plugin ≥ 1.1).
 *
 * Unvoro plans a fix, shows the site owner a preview, and — once approved —
 * writes it through these routes. Every write is COMPARE-AND-SET: the caller
 * sends the hash of the value it expects to find, and the write is refused with
 * `conflict` when the live value differs, so an edit made in wp-admin since the
 * plan is never overwritten. Hashes are sha256 hex of the value (UTF-8); an
 * empty/unset value is expected with the literal string `empty`.
 *
 *   POST /fix/resolve            URLs → post ids
 *   POST /fix/read               read SEO fields / image alt text
 *   POST /fix/write              write SEO fields / image alt text (CAS)
 *   POST /fix/images             images on posts, with their alt text
 *   POST /fix/redirects/find     redirects for paths (ours + other plugins')
 *   POST /fix/redirects/upsert   create / change one of OUR redirects (CAS)
 *   POST /fix/redirects/delete   delete one of OUR redirects (CAS)
 *   GET  /fix/site-head          site-wide head outputs we manage
 *   POST /fix/site-head          switch one on (value) or off (null) (CAS)
 *   POST /fix/indexnow           ask IndexNow engines (Bing, Yandex, …) to
 *                                re-crawl changed URLs; the plugin hosts the key
 *
 * Also serves the redirects and site-wide head outputs on the front end, and
 * fills an empty alt on content images from the media library.
 *
 * @package Unvoro
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fix routes + their front-end effects.
 */
class Unvoro_Fixes {

	const REDIRECTS_OPTION = 'unvoro_redirects';
	const HEAD_OPTION      = 'unvoro_head_fixes';
	const MAX_ITEMS        = 100;
	const INDEXNOW_OPTION  = 'unvoro_indexnow_key';

	/** Head roles we can output, and nothing else. */
	const HEAD_ROLES = array( 'og_defaults', 'twitter_card', 'viewport', 'schema_website', 'schema_organization', 'canonical' );

	/** Capabilities reported on /status. */
	public static function capabilities() {
		return array( 'fix:resolve', 'fix:seo_fields', 'fix:social_fields', 'fix:alt', 'fix:redirects', 'fix:site_head', 'fix:indexnow', 'fix:schema' );
	}

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'template_redirect', array( $this, 'serve_redirect' ), 1 );
		add_action( 'wp_head', array( $this, 'render_head_fixes' ), 2 );
		add_filter( 'wp_content_img_tag', array( $this, 'fill_empty_alt' ), 10, 3 );
		add_action( 'init', array( $this, 'serve_indexnow_key' ), 0 );
	}

	// ── Routes ───────────────────────────────────────────────────────────────

	public function register_routes() {
		$auth   = array( 'Unvoro_Auth', 'verify_request' );
		$routes = array(
			'/fix/resolve'          => array( WP_REST_Server::CREATABLE, 'handle_resolve' ),
			'/fix/read'             => array( WP_REST_Server::CREATABLE, 'handle_read' ),
			'/fix/write'            => array( WP_REST_Server::CREATABLE, 'handle_write' ),
			'/fix/images'           => array( WP_REST_Server::CREATABLE, 'handle_images' ),
			'/fix/redirects/find'   => array( WP_REST_Server::CREATABLE, 'handle_redirects_find' ),
			'/fix/redirects/upsert' => array( WP_REST_Server::CREATABLE, 'handle_redirects_upsert' ),
			'/fix/redirects/delete' => array( WP_REST_Server::CREATABLE, 'handle_redirects_delete' ),
			'/fix/indexnow'         => array( WP_REST_Server::CREATABLE, 'handle_indexnow' ),
		);
		foreach ( $routes as $path => $def ) {
			register_rest_route(
				UNVORO_REST_NAMESPACE,
				$path,
				array(
					'methods'             => $def[0],
					'permission_callback' => $auth,
					'callback'            => array( $this, $def[1] ),
				)
			);
		}
		register_rest_route(
			UNVORO_REST_NAMESPACE,
			'/fix/site-head',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'permission_callback' => $auth,
					'callback'            => array( $this, 'handle_head_read' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'permission_callback' => $auth,
					'callback'            => array( $this, 'handle_head_write' ),
				),
			)
		);
	}

	/**
	 * Cap and shape a list parameter.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $key     Param name.
	 * @return array|WP_Error
	 */
	private function items( $request, $key ) {
		$items = $request->get_param( $key );
		if ( ! is_array( $items ) ) {
			return new WP_Error( 'unvoro_bad_request', "'$key' must be an array.", array( 'status' => 400 ) );
		}
		if ( count( $items ) > self::MAX_ITEMS ) {
			return new WP_Error( 'unvoro_bad_request', 'Too many items (max ' . self::MAX_ITEMS . ').', array( 'status' => 400 ) );
		}
		return array_values( $items );
	}

	/** sha256 of a value, or 'empty' for unset. */
	public static function value_hash( $value ) {
		return ( null === $value || '' === $value ) ? 'empty' : hash( 'sha256', (string) $value );
	}

	/** True when the caller's expectation (if any) matches the live value. */
	private static function expectation_holds( $expected, $live ) {
		if ( null === $expected || '' === $expected ) {
			return true;
		}
		return hash_equals( self::value_hash( $live ), (string) $expected );
	}

	/**
	 * A public post we are allowed to touch, or null.
	 *
	 * @param mixed $post_id Id.
	 * @return WP_Post|null
	 */
	private static function fixable_post( $post_id ) {
		$post = get_post( absint( $post_id ) );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return null;
		}
		$type = get_post_type_object( $post->post_type );
		return ( $type && $type->public ) ? $post : null;
	}

	// ── Resolve ──────────────────────────────────────────────────────────────

	public function handle_resolve( $request ) {
		$urls = $this->items( $request, 'urls' );
		if ( is_wp_error( $urls ) ) {
			return $urls;
		}
		$home_host = wp_parse_url( home_url(), PHP_URL_HOST );
		$out       = array();
		foreach ( $urls as $url ) {
			$url  = is_string( $url ) ? esc_url_raw( $url ) : '';
			$host = $url ? wp_parse_url( $url, PHP_URL_HOST ) : '';
			$item = array( 'url' => $url, 'kind' => 'none' );
			if ( $url && $host && 0 === strcasecmp( preg_replace( '/^www\./i', '', $host ), preg_replace( '/^www\./i', '', (string) $home_host ) ) ) {
				$path    = (string) wp_parse_url( $url, PHP_URL_PATH );
				$post_id = 0;
				if ( '' === trim( $path, '/' ) ) {
					if ( 'page' === get_option( 'show_on_front' ) ) {
						$post_id = (int) get_option( 'page_on_front' );
					} else {
						$item['kind'] = 'front_page_posts';
					}
				} else {
					$post_id = url_to_postid( $url );
				}
				$post = $post_id ? self::fixable_post( $post_id ) : null;
				if ( $post ) {
					$kind = 'cpt';
					if ( 'post' === $post->post_type ) {
						$kind = 'post';
					} elseif ( 'page' === $post->post_type ) {
						$kind = 'page';
					} elseif ( 'product' === $post->post_type ) {
						$kind = 'product';
					}
					$item = array(
						'url'       => $url,
						'kind'      => $kind,
						'post_id'   => $post->ID,
						'post_type' => $post->post_type,
						'edit_link' => admin_url( 'post.php?post=' . $post->ID . '&action=edit' ),
					);
				}
			}
			$out[] = $item;
		}
		return new WP_REST_Response( array( 'items' => $out ), 200 );
	}

	// ── SEO fields + alt text ────────────────────────────────────────────────

	/** Meta key for a field on the active SEO plugin (or ours). */
	private static function field_key( $field, $plugin ) {
		$map = array(
			'seo_title'       => array(
				'yoast'    => '_yoast_wpseo_title',
				'rankmath' => 'rank_math_title',
				'seopress' => '_seopress_titles_title',
				''         => '_unvoro_seo_title',
			),
			'seo_description' => array(
				'yoast'    => '_yoast_wpseo_metadesc',
				'rankmath' => 'rank_math_description',
				'seopress' => '_seopress_titles_desc',
				''         => '_unvoro_seo_metadesc',
			),
			// Per-post Open Graph overrides (1.2). Same keys the blog publisher writes.
			'og_title'        => array(
				'yoast'    => '_yoast_wpseo_opengraph-title',
				'rankmath' => 'rank_math_facebook_title',
				'seopress' => '_seopress_social_fb_title',
				''         => '_unvoro_seo_og_title',
			),
			'og_description'  => array(
				'yoast'    => '_yoast_wpseo_opengraph-description',
				'rankmath' => 'rank_math_facebook_description',
				'seopress' => '_seopress_social_fb_desc',
				''         => '_unvoro_seo_og_description',
			),
			'og_image'        => array(
				'yoast'    => '_yoast_wpseo_opengraph-image',
				'rankmath' => 'rank_math_facebook_image',
				'seopress' => '_seopress_social_fb_img',
				''         => '_unvoro_seo_og_image',
			),
			// Per-page JSON-LD (1.3). Ours whichever SEO plugin is active — SEO
			// plugins have no per-post field for arbitrary schema.
			'schema_jsonld'   => array(
				'yoast'    => Unvoro_Seo::SCHEMA_META,
				'rankmath' => Unvoro_Seo::SCHEMA_META,
				'seopress' => Unvoro_Seo::SCHEMA_META,
				''         => Unvoro_Seo::SCHEMA_META,
			),
		);
		return isset( $map[ $field ][ $plugin ] ) ? $map[ $field ][ $plugin ] : null;
	}

	/** Attachment id from an `attachment_alt:{id}` field, or 0. */
	private static function alt_attachment( $field ) {
		return ( is_string( $field ) && 0 === strpos( $field, 'attachment_alt:' ) ) ? absint( substr( $field, 15 ) ) : 0;
	}

	/**
	 * Current value of one field. Noindex reads as '1' (hidden) or null.
	 *
	 * @return array{0: string|null, 1: string}|WP_Error [value, source]
	 */
	private static function read_field( $post_id, $field ) {
		$plugin = Unvoro_Seo::active_seo_plugin();
		$att    = self::alt_attachment( $field );
		if ( $att ) {
			if ( 'attachment' !== get_post_type( $att ) ) {
				return new WP_Error( 'unvoro_not_found', 'Image not found.' );
			}
			$alt = get_post_meta( $att, '_wp_attachment_image_alt', true );
			return array( is_string( $alt ) && '' !== $alt ? $alt : null, 'core' );
		}
		if ( ! self::fixable_post( $post_id ) ) {
			return new WP_Error( 'unvoro_not_found', 'Post not found or not public.' );
		}
		if ( 'noindex' === $field ) {
			if ( 'yoast' === $plugin ) {
				return array( '1' === (string) get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true ) ? '1' : null, $plugin );
			}
			if ( 'rankmath' === $plugin ) {
				$robots = get_post_meta( $post_id, 'rank_math_robots', true );
				return array( is_array( $robots ) && in_array( 'noindex', $robots, true ) ? '1' : null, $plugin );
			}
			if ( 'seopress' === $plugin ) {
				return array( 'yes' === get_post_meta( $post_id, '_seopress_robots_index', true ) ? '1' : null, $plugin );
			}
			return new WP_Error( 'unvoro_unsupported', 'No SEO plugin controls noindex on this site.' );
		}
		$key = self::field_key( $field, $plugin );
		if ( ! $key ) {
			return new WP_Error( 'unvoro_unsupported', 'Unknown field.' );
		}
		$value = get_post_meta( $post_id, $key, true );
		return array( is_string( $value ) && '' !== $value ? $value : null, '' === $plugin ? 'unvoro' : $plugin );
	}

	/** Write one field (null = unset). */
	private static function write_field( $post_id, $field, $value ) {
		$plugin = Unvoro_Seo::active_seo_plugin();
		$att    = self::alt_attachment( $field );
		if ( $att ) {
			if ( null === $value ) {
				delete_post_meta( $att, '_wp_attachment_image_alt' );
			} else {
				update_post_meta( $att, '_wp_attachment_image_alt', sanitize_text_field( $value ) );
			}
			return true;
		}
		if ( 'noindex' === $field ) {
			$hide = null !== $value;
			if ( 'yoast' === $plugin ) {
				if ( $hide ) {
					update_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', '1' );
				} else {
					delete_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex' );
				}
			} elseif ( 'rankmath' === $plugin ) {
				$robots = get_post_meta( $post_id, 'rank_math_robots', true );
				$robots = is_array( $robots ) ? array_diff( $robots, array( 'noindex', 'index' ) ) : array();
				$robots[] = $hide ? 'noindex' : 'index';
				update_post_meta( $post_id, 'rank_math_robots', array_values( $robots ) );
			} elseif ( 'seopress' === $plugin ) {
				if ( $hide ) {
					update_post_meta( $post_id, '_seopress_robots_index', 'yes' );
				} else {
					delete_post_meta( $post_id, '_seopress_robots_index' );
				}
			} else {
				return new WP_Error( 'unvoro_unsupported', 'No SEO plugin controls noindex on this site.' );
			}
			return true;
		}
		$key = self::field_key( $field, $plugin );
		if ( ! $key ) {
			return new WP_Error( 'unvoro_unsupported', 'Unknown field.' );
		}
		if ( null === $value ) {
			delete_post_meta( $post_id, $key );
		} elseif ( 'schema_jsonld' === $field ) {
			// Printed verbatim in <head>: accept one schema.org JSON object only,
			// and store our own re-encoding of it, never the raw string.
			$json = is_string( $value ) && strlen( $value ) <= 20000 ? json_decode( $value, true ) : null;
			if ( ! is_array( $json ) || empty( $json ) || false === stripos( (string) ( $json['@context'] ?? '' ), 'schema.org' ) ) {
				return new WP_Error( 'unvoro_invalid', 'Structured data must be one schema.org JSON-LD object.' );
			}
			update_post_meta( $post_id, $key, wp_slash( wp_json_encode( $json, JSON_UNESCAPED_SLASHES ) ) );
		} elseif ( 'og_image' === $field ) {
			$url = esc_url_raw( $value, array( 'http', 'https' ) );
			if ( '' === $url ) {
				return new WP_Error( 'unvoro_invalid', 'Share image must be an http(s) URL.' );
			}
			update_post_meta( $post_id, $key, $url );
		} else {
			update_post_meta( $post_id, $key, sanitize_text_field( $value ) );
		}
		return true;
	}

	public function handle_read( $request ) {
		$items = $this->items( $request, 'items' );
		if ( is_wp_error( $items ) ) {
			return $items;
		}
		$out = array();
		foreach ( $items as $item ) {
			$post_id = isset( $item['post_id'] ) ? absint( $item['post_id'] ) : 0;
			$field   = isset( $item['field'] ) ? (string) $item['field'] : '';
			$r       = self::read_field( $post_id, $field );
			$out[]   = is_wp_error( $r )
				? array( 'post_id' => $post_id, 'field' => $field, 'status' => 'error', 'error' => $r->get_error_message() )
				: array( 'post_id' => $post_id, 'field' => $field, 'status' => 'ok', 'value' => $r[0], 'source' => $r[1] );
		}
		return new WP_REST_Response( array( 'items' => $out ), 200 );
	}

	public function handle_write( $request ) {
        global $wpdb;
        if ( ! Unvoro_Recommendations::atomic_storage_available() ) { return new WP_Error( 'unvoro_atomic_storage_required', 'Transactional storage is required for compare-and-set writes.', array( 'status' => 422 ) ); }
		$items = $this->items( $request, 'items' );
		if ( is_wp_error( $items ) ) {
			return $items;
		}
		$out = array();
		foreach ( $items as $item ) {
			$post_id  = isset( $item['post_id'] ) ? absint( $item['post_id'] ) : 0;
			$field    = isset( $item['field'] ) ? (string) $item['field'] : '';
			$value    = array_key_exists( 'value', $item ) && null !== $item['value'] ? (string) $item['value'] : null;
			$expected = isset( $item['expected_hash'] ) ? (string) $item['expected_hash'] : null;
			$base     = array( 'post_id' => $post_id, 'field' => $field );

            $lock_id = self::alt_attachment( $field ) ?: $post_id;
            $wpdb->query( 'START TRANSACTION' );
            try {
                $wpdb->get_results( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $lock_id ) );
                $wpdb->get_results( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d FOR UPDATE", $lock_id ) );
                wp_cache_delete( $lock_id, 'post_meta' );
			$r = self::read_field( $post_id, $field );
			if ( is_wp_error( $r ) ) {
				$out[] = $base + array( 'status' => 'error', 'error' => $r->get_error_message() );
				continue;
			}
			if ( ! self::expectation_holds( $expected, $r[0] ) ) {
				$out[] = $base + array( 'status' => 'conflict', 'previous' => $r[0] );
				continue;
			}
			$w = self::write_field( $post_id, $field, $value );
			if ( is_wp_error( $w ) ) {
				$out[] = $base + array( 'status' => 'error', 'error' => $w->get_error_message() );
				continue;
			}
			$after = self::read_field( $post_id, $field );
			$out[] = $base + array(
				'status'   => 'ok',
				'previous' => $r[0],
				'hash'     => self::value_hash( is_wp_error( $after ) ? $value : $after[0] ),
			);
            $wpdb->query( 'COMMIT' );
            } finally { $wpdb->query( 'ROLLBACK' ); wp_cache_delete( $lock_id, 'post_meta' ); }
		}
		return new WP_REST_Response( array( 'items' => $out ), 200 );
	}

	/**
	 * Media-library images used by each post (content + featured), with alt.
	 * Images not in the media library cannot be fixed and are skipped.
	 */
	public function handle_images( $request ) {
		$ids = $this->items( $request, 'post_ids' );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		$out = array();
		foreach ( $ids as $post_id ) {
			$post = self::fixable_post( $post_id );
			if ( ! $post ) {
				continue;
			}
			$found = array();
			$thumb = get_post_thumbnail_id( $post );
			if ( $thumb ) {
				$found[ $thumb ] = true;
			}
			if ( preg_match_all( '/<img\b[^>]*>/i', (string) $post->post_content, $m ) ) {
				foreach ( $m[0] as $tag ) {
					if ( preg_match( '/wp-image-(\d+)/', $tag, $c ) ) {
						$found[ (int) $c[1] ] = true;
					} elseif ( preg_match( '/\bsrc=["\']([^"\']+)["\']/i', $tag, $s ) ) {
						$att = attachment_url_to_postid( $s[1] );
						if ( $att ) {
							$found[ $att ] = true;
						}
					}
				}
			}
			$images = array();
			foreach ( array_keys( $found ) as $att ) {
				if ( 'attachment' !== get_post_type( $att ) ) {
					continue;
				}
				$alt      = get_post_meta( $att, '_wp_attachment_image_alt', true );
				$images[] = array(
					'attachment_id' => $att,
					'url'           => wp_get_attachment_url( $att ),
					'alt'           => is_string( $alt ) ? $alt : '',
					'title'         => get_the_title( $att ),
				);
			}
			$out[] = array( 'post_id' => $post->ID, 'images' => $images );
		}
		return new WP_REST_Response( array( 'items' => $out ), 200 );
	}

	/**
	 * Block-editor posts store alt INSIDE the post HTML, so fixing the media
	 * library alone would not change pages already written. Fill an empty alt on
	 * render from the attachment's alt text.
	 */
	public function fill_empty_alt( $tag, $context, $attachment_id ) {
		if ( ! $attachment_id || preg_match( '/\balt=["\'][^"\']+["\']/i', $tag ) ) {
			return $tag;
		}
		$alt = get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
		if ( ! is_string( $alt ) || '' === $alt ) {
			return $tag;
		}
		$attr = 'alt="' . esc_attr( $alt ) . '"';
		if ( preg_match( '/\balt=["\']["\']/i', $tag ) ) {
			return preg_replace( '/\balt=["\']["\']/i', $attr, $tag, 1 );
		}
		return preg_replace( '/^<img\b/i', '<img ' . $attr, $tag, 1 );
	}

	// ── Redirects ────────────────────────────────────────────────────────────

	/** Normalized site-relative path ('/a/b', no trailing slash except root). */
	private static function norm_path( $path ) {
		$path = '/' . ltrim( (string) wp_parse_url( (string) $path, PHP_URL_PATH ), '/' );
		return '/' === $path ? '/' : untrailingslashit( $path );
	}

	private static function our_redirects() {
		$r = get_option( self::REDIRECTS_OPTION, array() );
		return is_array( $r ) ? $r : array();
	}

	/** Which other plugin (if any) already redirects this path. */
	private static function foreign_redirect( $path ) {
		global $wpdb;
		$variants = array( $path, trailingslashit( $path ) );
		$table    = $wpdb->prefix . 'redirection_items';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
			$hit = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = 'enabled' AND url IN (%s, %s)", $variants[0], $variants[1] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $hit ) {
				return 'redirection';
			}
		}
		$table = $wpdb->prefix . 'rank_math_redirections';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
			$like = '%' . $wpdb->esc_like( '"' . ltrim( $path, '/' ) . '"' ) . '%';
			$hit  = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = 'active' AND sources LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $hit ) {
				return 'rankmath';
			}
		}
		return null;
	}

	public function handle_redirects_find( $request ) {
		$paths = $this->items( $request, 'paths' );
		if ( is_wp_error( $paths ) ) {
			return $paths;
		}
		$ours = self::our_redirects();
		$out  = array();
		foreach ( $paths as $p ) {
			$path  = self::norm_path( $p );
			$out[] = array(
				'path'       => $path,
				'target'     => isset( $ours[ $path ] ) ? $ours[ $path ] : null,
				'managed_by' => isset( $ours[ $path ] ) ? 'unvoro' : self::foreign_redirect( $path ),
			);
		}
		return new WP_REST_Response( array( 'items' => $out ), 200 );
	}

	/** Absolute same-site or https URL, or a site-relative path. */
	private static function clean_target( $target ) {
		$target = trim( (string) $target );
		if ( '' === $target || 0 === strpos( $target, '//' ) ) {
			return null;
		}
		if ( '/' === $target[0] ) {
			return self::norm_path( $target );
		}
		$url = esc_url_raw( $target, array( 'http', 'https' ) );
		return '' === $url ? null : $url;
	}

	public function handle_redirects_upsert( $request ) {
		$path     = self::norm_path( $request->get_param( 'path' ) );
		$target   = self::clean_target( $request->get_param( 'target' ) );
		$expected = $request->get_param( 'expected_hash' );
		if ( '/' === $path || null === $target || $target === $path ) {
			return new WP_Error( 'unvoro_bad_request', 'Invalid redirect.', array( 'status' => 400 ) );
		}
		$foreign = self::foreign_redirect( $path );
		$ours    = self::our_redirects();
		$live    = isset( $ours[ $path ] ) ? $ours[ $path ] : null;
		if ( null === $live && $foreign ) {
			return new WP_REST_Response( array( 'status' => 'conflict', 'managed_by' => $foreign, 'previous' => null ), 200 );
		}
		if ( ! self::expectation_holds( $expected, $live ) ) {
			return new WP_REST_Response( array( 'status' => 'conflict', 'previous' => $live ), 200 );
		}
		$ours[ $path ] = $target;
		update_option( self::REDIRECTS_OPTION, $ours, false );
		return new WP_REST_Response( array( 'status' => 'ok', 'previous' => $live, 'hash' => self::value_hash( $target ) ), 200 );
	}

	public function handle_redirects_delete( $request ) {
		$path     = self::norm_path( $request->get_param( 'path' ) );
		$expected = $request->get_param( 'expected_hash' );
		$ours     = self::our_redirects();
		$live     = isset( $ours[ $path ] ) ? $ours[ $path ] : null;
		if ( ! self::expectation_holds( $expected, $live ) ) {
			return new WP_REST_Response( array( 'status' => 'conflict', 'previous' => $live ), 200 );
		}
		unset( $ours[ $path ] );
		update_option( self::REDIRECTS_OPTION, $ours, false );
		return new WP_REST_Response( array( 'status' => 'ok', 'previous' => $live ), 200 );
	}

	/** 301 for a request that matches one of our redirects. */
	public function serve_redirect() {
		$ours = self::our_redirects();
		if ( empty( $ours ) || is_admin() ) {
			return;
		}
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$path = self::norm_path( $uri );
		if ( ! isset( $ours[ $path ] ) ) {
			return;
		}
		$target = $ours[ $path ];
		$dest   = '/' === $target[0] ? home_url( $target ) : $target;
		wp_redirect( $dest, 301, 'Unvoro' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- targets are validated on write and may be off-site by the owner's choice.
		exit;
	}

	// ── Site-wide head outputs ───────────────────────────────────────────────

	private static function head_fixes() {
		$h = get_option( self::HEAD_OPTION, array() );
		return is_array( $h ) ? $h : array();
	}

	public function handle_head_read() {
		$roles = array();
		foreach ( self::head_fixes() as $role => $value ) {
			$roles[ $role ] = array( 'value' => $value, 'hash' => self::value_hash( $value ) );
		}
		return new WP_REST_Response(
			array(
				'roles'      => (object) $roles,
				'seo_plugin' => Unvoro_Seo::active_seo_plugin(),
			),
			200
		);
	}

	public function handle_head_write( $request ) {
		$role     = (string) $request->get_param( 'role' );
		$value    = $request->get_param( 'value' );
		$value    = null === $value ? null : (string) $value;
		$expected = $request->get_param( 'expected_hash' );
		if ( ! in_array( $role, self::HEAD_ROLES, true ) ) {
			return new WP_Error( 'unvoro_bad_request', 'Unknown role.', array( 'status' => 400 ) );
		}
		if ( null !== $value && 0 === strpos( $role, 'schema_' ) ) {
			$decoded = json_decode( $value, true );
			if ( ! is_array( $decoded ) ) {
				return new WP_Error( 'unvoro_bad_request', 'Schema must be JSON.', array( 'status' => 400 ) );
			}
			$value = wp_json_encode( $decoded );
		} elseif ( null !== $value ) {
			$value = sanitize_text_field( $value );
		}
		$fixes = self::head_fixes();
		$live  = isset( $fixes[ $role ] ) ? $fixes[ $role ] : null;
		if ( ! self::expectation_holds( $expected, $live ) ) {
			return new WP_REST_Response( array( 'status' => 'conflict', 'previous' => $live ), 200 );
		}
		if ( null === $value ) {
			unset( $fixes[ $role ] );
		} else {
			$fixes[ $role ] = $value;
		}
		update_option( self::HEAD_OPTION, $fixes, false );
		return new WP_REST_Response( array( 'status' => 'ok', 'previous' => $live, 'hash' => self::value_hash( $value ) ), 200 );
	}

	/**
	 * Output the enabled site-wide tags. An active SEO plugin owns the social,
	 * schema and canonical tags, so those stop the moment one is activated —
	 * the viewport tag is never an SEO plugin's job and always renders.
	 */
	public function render_head_fixes() {
		$fixes = self::head_fixes();
		if ( empty( $fixes ) || is_admin() ) {
			return;
		}
		$seo_owned = '' !== Unvoro_Seo::active_seo_plugin();
		$out       = array();

		if ( isset( $fixes['viewport'] ) ) {
			$out[] = '<meta name="viewport" content="' . esc_attr( $fixes['viewport'] ) . '" />';
		}
		if ( ! $seo_owned ) {
			$title = wp_get_document_title();
			$url   = is_singular() ? get_permalink() : home_url( add_query_arg( array() ) );
			$desc  = '';
			if ( is_singular() ) {
				$desc = (string) get_post_meta( get_queried_object_id(), '_unvoro_seo_metadesc', true );
				if ( '' === $desc ) {
					$desc = wp_trim_words( wp_strip_all_tags( get_the_excerpt( get_queried_object_id() ) ), 30, '…' );
				}
			} else {
				$desc = get_bloginfo( 'description' );
			}
			$image = is_singular() && has_post_thumbnail() ? get_the_post_thumbnail_url( null, 'full' ) : get_site_icon_url( 512 );

			if ( isset( $fixes['og_defaults'] ) ) {
				$out[] = '<meta property="og:type" content="' . ( is_singular( 'post' ) ? 'article' : 'website' ) . '" />';
				$out[] = '<meta property="og:title" content="' . esc_attr( $title ) . '" />';
				$out[] = '<meta property="og:url" content="' . esc_url( $url ) . '" />';
				$out[] = '<meta property="og:site_name" content="' . esc_attr( get_bloginfo( 'name' ) ) . '" />';
				if ( '' !== $desc ) {
					$out[] = '<meta property="og:description" content="' . esc_attr( $desc ) . '" />';
				}
				if ( $image ) {
					$out[] = '<meta property="og:image" content="' . esc_url( $image ) . '" />';
				}
			}
			if ( isset( $fixes['twitter_card'] ) ) {
				$out[] = '<meta name="twitter:card" content="' . esc_attr( $fixes['twitter_card'] ) . '" />';
				$out[] = '<meta name="twitter:title" content="' . esc_attr( $title ) . '" />';
				if ( '' !== $desc ) {
					$out[] = '<meta name="twitter:description" content="' . esc_attr( $desc ) . '" />';
				}
				if ( $image ) {
					$out[] = '<meta name="twitter:image" content="' . esc_url( $image ) . '" />';
				}
			}
			if ( isset( $fixes['canonical'] ) && ! has_action( 'wp_head', 'rel_canonical' ) ) {
				$canonical = is_singular() ? wp_get_canonical_url() : ( is_front_page() ? home_url( '/' ) : '' );
				if ( $canonical ) {
					$out[] = '<link rel="canonical" href="' . esc_url( $canonical ) . '" />';
				}
			}
			foreach ( array( 'schema_website', 'schema_organization' ) as $role ) {
				if ( isset( $fixes[ $role ] ) && is_front_page() ) {
					$json = json_decode( $fixes[ $role ], true );
					if ( is_array( $json ) ) {
						$out[] = '<script type="application/ld+json">' . wp_json_encode( $json, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG ) . '</script>';
					}
				}
			}
		}
		if ( ! empty( $out ) ) {
			echo "\n<!-- Unvoro fixes -->\n" . implode( "\n", $out ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each line escaped above.
		}
	}

	// ── IndexNow ─────────────────────────────────────────────────────────────

	/** The site's IndexNow key, created on first use. */
	private static function indexnow_key() {
		$key = get_option( self::INDEXNOW_OPTION, '' );
		if ( ! is_string( $key ) || ! preg_match( '/^[a-f0-9]{32}$/', $key ) ) {
			$key = bin2hex( random_bytes( 16 ) );
			update_option( self::INDEXNOW_OPTION, $key, false );
		}
		return $key;
	}

	/** Serve /{key}.txt — IndexNow verifies ownership by fetching it. */
	public function serve_indexnow_key() {
		$key = get_option( self::INDEXNOW_OPTION, '' );
		if ( ! is_string( $key ) || '' === $key ) {
			return;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( (string) wp_parse_url( $uri, PHP_URL_PATH ) !== '/' . $key . '.txt' ) {
			return;
		}
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html( $key );
		exit;
	}

	/**
	 * Ask IndexNow-enabled engines to re-crawl changed URLs, so a fix shows up
	 * in their results sooner. Google does not take part in IndexNow.
	 */
	public function handle_indexnow( $request ) {
		$urls = $this->items( $request, 'urls' );
		if ( is_wp_error( $urls ) ) {
			return $urls;
		}
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$list = array();
		foreach ( $urls as $url ) {
			$url = is_string( $url ) ? esc_url_raw( $url ) : '';
			if ( $url && wp_parse_url( $url, PHP_URL_HOST ) === $host ) {
				$list[] = $url;
			}
		}
		if ( empty( $list ) ) {
			return new WP_REST_Response( array( 'status' => 'ok', 'submitted' => 0 ), 200 );
		}
		$key = self::indexnow_key();
		$res = wp_remote_post(
			'https://api.indexnow.org/indexnow',
			array(
				'timeout' => 10,
				'headers' => array( 'Content-Type' => 'application/json; charset=utf-8' ),
				'body'    => wp_json_encode(
					array(
						'host'        => $host,
						'key'         => $key,
						'keyLocation' => home_url( '/' . $key . '.txt' ),
						'urlList'     => array_values( array_unique( $list ) ),
					)
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return new WP_REST_Response( array( 'status' => 'error', 'error' => $res->get_error_message() ), 200 );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		return new WP_REST_Response(
			array(
				'status'    => $code >= 200 && $code < 300 ? 'ok' : 'error',
				'submitted' => count( $list ),
				'http_code' => $code,
			),
			200
		);
	}

}
