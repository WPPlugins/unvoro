<?php
/**
 * Lead pages: landing pages Unvoro publishes as WordPress pages under one parent
 * path (e.g. /work/<slug>), each carrying an Unvoro-hosted lead form.
 *
 *   POST /landing-page                 — create or update a landing page (auth).
 *   POST /landing-page/<id>/unpublish  — move a landing page back to draft (auth).
 *   POST /landing-page/<id>/redirect   — 301 an unpublished landing page to its replacement (auth).
 *   POST /indexnow-key                 — set the IndexNow key served at /<key>.txt (auth).
 *
 * An address that already belongs to a page Unvoro did not create is never
 * overwritten and never renamed: the request is refused with a 409 so a person
 * can decide. A page's slug is set once, on creation, and never changed.
 *
 * The form is not stored as HTML: Unvoro's placeholders are swapped for the
 * [unvoro_lead_form] shortcode before the body is sanitised, and the shortcode
 * renders the placeholder from post meta and enqueues the loader script. So the
 * body passes through wp_kses_post like any other content and no script tag is
 * ever written into the page.
 *
 * @package Unvoro
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Landing-page service + REST routes.
 */
class Unvoro_Landing {

	const PAGE_META   = '_unvoro_landing_id';
	const TOKEN_META  = '_unvoro_form_token';
	const LOADER_META = '_unvoro_loader_url';
	const PARENT_META   = '_unvoro_landing_parent';
	const CSS_META      = '_unvoro_landing_css';
	const PATH_META     = '_unvoro_landing_path';
	const REDIRECT_META = '_unvoro_redirect_to';
	const INDEXNOW_OPT  = 'unvoro_indexnow_key';
	const SHORTCODE     = 'unvoro_lead_form';

	/** @var Unvoro_Seo */
	private $seo;

	/**
	 * @param Unvoro_Seo $seo SEO service.
	 */
	public function __construct( $seo ) {
		$this->seo = $seo;
		new Unvoro_Native_Lead();
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_shortcode( self::SHORTCODE, array( $this, 'render_form' ) );
		add_filter( 'the_content', array( $this, 'append_child_links' ) );
		add_action( 'wp_head', array( $this, 'print_css' ), 20 );
		add_action( 'template_redirect', array( $this, 'maybe_redirect' ) );
		add_action( 'parse_request', array( $this, 'maybe_serve_indexnow_key' ), 1 );
	}

	/**
	 * Register the landing-page routes.
	 */
	public function register_routes() {
		register_rest_route(
			UNVORO_REST_NAMESPACE,
			'/landing-page',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => array( 'Unvoro_Auth', 'verify_request' ),
				'callback'            => array( $this, 'handle_publish' ),
				'args'                => array(
					'page_id'    => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'title'      => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'content'    => array(
						'type'     => 'string',
						'required' => true,
					),
					'slug'       => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_title',
					),
					'base_path'  => array(
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => static function ( $value ) {
							return is_string( $value ) && preg_match( '#^[a-z0-9]+(?:[-/][a-z0-9]+)*$#D', trim( $value, '/' ) );
						},
					),
					'form_token' => array(
						'type'     => 'string',
						'required' => true,
					),
					'loader_url' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			UNVORO_REST_NAMESPACE,
			'/landing-page/(?P<id>\d+)/unpublish',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => array( 'Unvoro_Auth', 'verify_request' ),
				'callback'            => array( $this, 'handle_unpublish' ),
			)
		);

		register_rest_route(
			UNVORO_REST_NAMESPACE,
			'/landing-page/(?P<id>\d+)/redirect',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => array( 'Unvoro_Auth', 'verify_request' ),
				'callback'            => array( $this, 'handle_redirect' ),
				'args'                => array(
					'to' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			UNVORO_REST_NAMESPACE,
			'/indexnow-key',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => array( 'Unvoro_Auth', 'verify_request' ),
				'callback'            => array( $this, 'handle_indexnow_key' ),
				'args'                => array(
					'key' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * POST /landing-page/<id>/redirect handler. Only for pages Unvoro created,
	 * and only to an address on this site.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_redirect( $request ) {
		$post_id = absint( $request['id'] );
		if ( ! $post_id || '' === (string) get_post_meta( $post_id, self::PAGE_META, true ) ) {
			return new WP_Error(
				'unvoro_not_found',
				__( 'That page is not an Unvoro landing page.', 'unvoro' ),
				array( 'status' => 404 )
			);
		}
		$to        = esc_url_raw( (string) $request['to'], array( 'https', 'http' ) );
		$to_host   = strtolower( (string) wp_parse_url( $to, PHP_URL_HOST ) );
		$site_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$strip     = static function ( $host ) {
			return preg_replace( '/^www\./', '', $host );
		};
		if ( '' === $to || '' === $to_host || $strip( $to_host ) !== $strip( $site_host ) ) {
			return new WP_Error(
				'unvoro_bad_payload',
				__( 'The redirect target must be an address on this site.', 'unvoro' ),
				array( 'status' => 400 )
			);
		}
		update_post_meta( $post_id, self::REDIRECT_META, $to );
		return new WP_REST_Response(
			array(
				'ok' => true,
				'id' => $post_id,
				'to' => $to,
			),
			200
		);
	}

	/**
	 * POST /indexnow-key handler. Stores the key this site serves at /<key>.txt.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_indexnow_key( $request ) {
		$key = (string) $request['key'];
		if ( ! preg_match( '/^[A-Za-z0-9-]{8,128}$/', $key ) ) {
			return new WP_Error(
				'unvoro_bad_payload',
				__( 'The IndexNow key must be 8 to 128 letters, digits or dashes.', 'unvoro' ),
				array( 'status' => 400 )
			);
		}
		update_option( self::INDEXNOW_OPT, $key, false );
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * Serve the IndexNow key file at the site root, before WordPress routes the
	 * request. Nothing else is ever served from here.
	 */
	public function maybe_serve_indexnow_key() {
		$key = (string) get_option( self::INDEXNOW_OPT, '' );
		if ( '' === $key || empty( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		$path = (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		if ( rtrim( $home, '/' ) . '/' . $key . '.txt' !== $path ) {
			return;
		}
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html( $key );
		exit;
	}

	/**
	 * A landing page that was merged into another returns 404 once it is a
	 * draft. Send that address to its replacement instead.
	 */
	public function maybe_redirect() {
		if ( ! is_404() || empty( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		$path = (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
		$path = untrailingslashit( $path );
		if ( '' === $path ) {
			return;
		}
		$found = get_posts(
			array(
				'post_type'        => 'page',
				'post_status'      => array( 'draft', 'private', 'pending' ),
				'meta_key'         => self::PATH_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'       => $path,           // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'posts_per_page'   => 1,
				'fields'           => 'ids',
				'suppress_filters' => false,
			)
		);
		if ( empty( $found ) ) {
			return;
		}
		$to = (string) get_post_meta( (int) $found[0], self::REDIRECT_META, true );
		if ( '' !== $to ) {
			wp_safe_redirect( $to, 301, 'Unvoro' );
			exit;
		}
	}

	/**
	 * Print the landing page's scoped stylesheet. Stored as text only and
	 * re-checked here, so it can never close the style element or load anything.
	 */
	public function print_css() {
		if ( ! is_page() ) {
			return;
		}
		$post_id = get_queried_object_id();
		$css     = $post_id ? (string) get_post_meta( $post_id, self::CSS_META, true ) : '';
		if ( '' === $css ) {
			return;
		}
		echo '<style id="unvoro-landing-css">' . self::sanitize_css( $css ) . "</style>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Keep a stylesheet to plain rules: no markup, no imports, no remote or
	 * script-bearing values.
	 *
	 * @param string $css Raw CSS.
	 * @return string
	 */
	private static function sanitize_css( $css ) {
		$css = wp_strip_all_tags( (string) $css );
		// A quoted font URL can contain semicolons (Google Fonts weight lists).
		// Remove the complete import, not just the prefix before its first weight.
		$import_pattern = <<<'REGEX'
~@import\b(?:[^;"']|"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*')*;?~i
REGEX;
		$css = preg_replace( $import_pattern, '', $css );
		$css = preg_replace( '/(expression\s*\(|javascript:|behavior\s*:|url\s*\()[^;}]*/i', '', $css );
		return str_replace( array( '<', '>' ), '', $css );
	}

	/**
	 * POST /landing-page handler.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_publish( $request ) {
		$result = $this->publish( $request->get_params() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * POST /landing-page/<id>/unpublish handler.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_unpublish( $request ) {
		$post_id = absint( $request['id'] );
		// Only ever touch pages Unvoro created.
		if ( ! $post_id || '' === (string) get_post_meta( $post_id, self::PAGE_META, true ) ) {
			return new WP_Error(
				'unvoro_not_found',
				__( 'That page is not an Unvoro landing page.', 'unvoro' ),
				array( 'status' => 404 )
			);
		}
		$updated = wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			),
			true
		);
		if ( is_wp_error( $updated ) ) {
			return new WP_Error( 'unvoro_save_failed', $updated->get_error_message(), array( 'status' => 500 ) );
		}
		return new WP_REST_Response(
			array(
				'ok'     => true,
				'id'     => $post_id,
				'status' => 'draft',
			),
			200
		);
	}

	/**
	 * Create or update a landing page from the payload.
	 *
	 * @param array $data Request params.
	 * @return array|WP_Error { id, url, status, updated } on success.
	 */
	public function publish( $data ) {
		$page_id   = isset( $data['page_id'] ) ? sanitize_text_field( $data['page_id'] ) : '';
		$title     = isset( $data['title'] ) ? sanitize_text_field( $data['title'] ) : '';
		$content   = isset( $data['content'] ) ? (string) $data['content'] : '';
		$slug      = isset( $data['slug'] ) ? sanitize_title( $data['slug'] ) : '';
		$base_path = isset( $data['base_path'] ) ? trim( $data['base_path'], '/' ) : '';
		$token     = isset( $data['form_token'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $data['form_token'] ) : '';
		$loader    = isset( $data['loader_url'] ) ? esc_url_raw( (string) $data['loader_url'], array( 'https' ) ) : '';

		if ( '' === $page_id || '' === $title || '' === $content || '' === $slug || '' === $base_path ) {
			return new WP_Error(
				'unvoro_bad_payload',
				__( 'page_id, title, content, slug and base_path are required.', 'unvoro' ),
				array( 'status' => 400 )
			);
		}
		$native = isset( $data['form_mode'] ) && 'wordpress' === $data['form_mode'];
		$form = $native ? Unvoro_Native_Lead::config( isset( $data['native_form'] ) ? $data['native_form'] : null ) : null;
		if ( is_wp_error( $form ) ) { return $form; }
		if ( '' === $token || ( ! $native && '' === $loader ) ) {
			return new WP_Error(
				'unvoro_bad_payload',
				__( 'form_token and an https loader_url are required.', 'unvoro' ),
				array( 'status' => 400 )
			);
		}

		// WordPress page parents are relative to the public home URL.
		$home_path = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( '' !== $home_path ) {
			if ( 0 !== strpos( $base_path . '/', $home_path . '/' ) ) {
				return new WP_Error( 'unvoro_bad_folder', sprintf( __( 'Use a public folder under /%s/ for this WordPress site.', 'unvoro' ), $home_path ), array( 'status' => 400 ) );
			}
			$base_path = ltrim( substr( $base_path, strlen( $home_path ) ), '/' );
		}

		$existing = $this->find_existing( $data, $page_id );

		// A new page must not take an address that belongs to other content.
		// Checked before the parent is created so a refusal changes nothing.
		if ( ! $existing ) {
			$occupant = get_page_by_path( $base_path . '/' . $slug, OBJECT, array( 'page', 'post' ) );
			if ( $occupant && get_post_meta( $occupant->ID, self::PAGE_META, true ) !== $page_id ) {
				return new WP_Error(
					'unvoro_slug_conflict',
					/* translators: %s: URL path */
					sprintf( __( 'unvoro_slug_conflict: a page already exists at /%s.', 'unvoro' ), $base_path . '/' . $slug ),
					array( 'status' => 409 )
				);
			}
		}

		$parent_id = 0;
		$parent_path = '';
		foreach ( '' === $base_path ? array() : explode( '/', $base_path ) as $segment ) {
			$parent_path = ltrim( $parent_path . '/' . $segment, '/' );
			$parent_id = $this->ensure_parent( $parent_path, $segment, $parent_id );
			if ( is_wp_error( $parent_id ) ) {
				return $parent_id;
			}
		}

		// Swap Unvoro's form placeholders for the shortcode BEFORE sanitising, so
		// the form never depends on what wp_kses_post lets through.
		$content = preg_replace(
			'#<div\s+data-unvoro-form="[^"]*"\s*>\s*</div>#i',
			'[' . self::SHORTCODE . ']',
			$content
		);

		$postarr = array(
			'post_type'    => 'page',
			'post_title'   => $title,
			'post_name'    => $slug,
			'post_parent'  => $parent_id,
			'post_content' => wp_slash( wp_kses_post( $content ) ),
			'post_status'  => 'publish',
			'post_author'  => $this->resolve_author(),
		);

		if ( $existing ) {
			$postarr['ID'] = $existing;
			// Keep whoever owns the page now; only set an author on create. The
			// address is fixed at creation too: a published URL never changes.
			unset( $postarr['post_author'], $postarr['post_name'] );
			$post_id = wp_update_post( $postarr, true );
		} else {
			$post_id = wp_insert_post( $postarr, true );
		}
		if ( is_wp_error( $post_id ) ) {
			return new WP_Error( 'unvoro_save_failed', $post_id->get_error_message(), array( 'status' => 500 ) );
		}

		// WordPress renames a colliding slug on its own. If that happened despite
		// the check above, undo the page rather than publish at a silent "-2".
		if ( ! $existing && get_post_field( 'post_name', $post_id ) !== $slug ) {
			wp_delete_post( $post_id, true );
			return new WP_Error(
				'unvoro_slug_conflict',
				/* translators: %s: URL path */
				sprintf( __( 'unvoro_slug_conflict: the address /%s is already in use.', 'unvoro' ), $base_path . '/' . $slug ),
				array( 'status' => 409 )
			);
		}

		$css = isset( $data['css'] ) ? self::sanitize_css( (string) $data['css'] ) : '';
		if ( '' !== $css ) {
			update_post_meta( $post_id, self::CSS_META, wp_slash( $css ) );
		} else {
			delete_post_meta( $post_id, self::CSS_META );
		}
		// Republishing a page clears any redirect left from an earlier merge.
		delete_post_meta( $post_id, self::REDIRECT_META );
		$path = untrailingslashit( (string) wp_parse_url( get_permalink( $post_id ), PHP_URL_PATH ) );
		if ( '' !== $path ) {
			update_post_meta( $post_id, self::PATH_META, $path );
		}

		update_post_meta( $post_id, self::PAGE_META, $page_id );
		update_post_meta( $post_id, self::TOKEN_META, $token );
		update_post_meta( $post_id, self::LOADER_META, $native ? '' : $loader );
		update_post_meta( $post_id, Unvoro_Native_Lead::MODE_META, $native ? 'wordpress' : 'iframe' );
		update_post_meta( $post_id, Unvoro_Native_Lead::STANDALONE_META, ! empty( $data['standalone'] ) ? '1' : '' );
		update_post_meta( $post_id, Unvoro_Native_Lead::BRAND_META, isset( $data['brand_name'] ) && is_string( $data['brand_name'] ) ? sanitize_text_field( $data['brand_name'] ) : '' );
		update_post_meta( $post_id, Unvoro_Native_Lead::IDENTITY_META, Unvoro_Native_Lead::identity( isset( $data['brand_identity'] ) ? $data['brand_identity'] : null ) );
		if ( $native ) { update_post_meta( $post_id, Unvoro_Native_Lead::FORM_META, $form ); } else { delete_post_meta( $post_id, Unvoro_Native_Lead::FORM_META ); }

		$this->seo->apply( $post_id, isset( $data['seo'] ) && is_array( $data['seo'] ) ? $data['seo'] : array() );
		$this->seo->set_jsonld( $post_id, isset( $data['json_ld'] ) ? $data['json_ld'] : array() );

		return array(
			'id'      => (int) $post_id,
			'url'     => get_permalink( $post_id ),
			'status'  => get_post_status( $post_id ),
			'updated' => (bool) $existing,
		);
	}

	/**
	 * Find (or create) the parent page that gives landing pages their base path.
	 *
	 * An existing page at that path is reused as-is — Unvoro never edits a page it
	 * did not create. A parent Unvoro creates is marked, and lists its landing
	 * pages (see append_child_links) so it is not an empty page.
	 *
	 * @param string $base_path Full WordPress page path relative to home.
	 * @param string $segment Leaf slug.
	 * @param int $ancestor_id Parent of this folder.
	 * @return int|WP_Error Parent page ID.
	 */
	private function ensure_parent( $base_path, $segment, $ancestor_id ) {
		$parent = get_page_by_path( $base_path, OBJECT, 'page' );
		if ( $parent ) {
			if ( 'trash' === $parent->post_status ) {
				return new WP_Error(
					'unvoro_parent_trashed',
					/* translators: %s: URL path segment */
					sprintf( __( 'The page at /%s is in the trash. Restore or permanently delete it, then retry.', 'unvoro' ), $base_path ),
					array( 'status' => 409 )
				);
			}
			return (int) $parent->ID;
		}

		$parent_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_title'   => ucwords( str_replace( '-', ' ', $segment ) ),
				'post_name'    => $segment,
				'post_parent'  => $ancestor_id,
				'post_content' => '',
				'post_status'  => 'publish',
				'post_author'  => $this->resolve_author(),
			),
			true
		);
		if ( is_wp_error( $parent_id ) ) {
			return new WP_Error( 'unvoro_save_failed', $parent_id->get_error_message(), array( 'status' => 500 ) );
		}
		update_post_meta( $parent_id, self::PARENT_META, '1' );
		return (int) $parent_id;
	}

	/**
	 * Locate the page to update: explicit external id, else the Unvoro id marker.
	 *
	 * @param array  $data    Payload.
	 * @param string $page_id Unvoro landing-page id.
	 * @return int|null Post ID or null to create.
	 */
	private function find_existing( $data, $page_id ) {
		if ( ! empty( $data['external_post_id'] ) ) {
			$pid  = absint( $data['external_post_id'] );
			$post = $pid ? get_post( $pid ) : null;
			if ( $post && 'page' === $post->post_type && get_post_meta( $pid, self::PAGE_META, true ) === $page_id ) {
				return $pid;
			}
		}

		$found = get_posts(
			array(
				'post_type'        => 'page',
				'post_status'      => 'any',
				'meta_key'         => self::PAGE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'       => $page_id,          // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'posts_per_page'   => 1,
				'fields'           => 'ids',
				'suppress_filters' => false,
			)
		);
		return ! empty( $found ) ? (int) $found[0] : null;
	}

	/**
	 * Author for new pages: the configured default, else the first administrator.
	 *
	 * @return int
	 */
	private function resolve_author() {
		$settings = get_option( 'unvoro_settings', array() );
		$default  = isset( $settings['default_author'] ) ? absint( $settings['default_author'] ) : 0;
		if ( $default && user_can( $default, 'publish_pages' ) ) {
			return $default;
		}
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		return ! empty( $admins ) ? (int) $admins[0] : 0;
	}

	/**
	 * [unvoro_lead_form] — the form placeholder for the current landing page,
	 * plus the loader script (once per page, in the footer).
	 *
	 * @return string
	 */
	public function render_form() {
		$post_id = get_the_ID();
		if ( $post_id && 'wordpress' === get_post_meta( $post_id, Unvoro_Native_Lead::MODE_META, true ) ) { return Unvoro_Native_Lead::render( $post_id ); }
		$token   = $post_id ? (string) get_post_meta( $post_id, self::TOKEN_META, true ) : '';
		$loader  = $post_id ? (string) get_post_meta( $post_id, self::LOADER_META, true ) : '';
		if ( '' === $token || '' === $loader ) {
			return '';
		}
		wp_enqueue_script( 'unvoro-lead-form', $loader, array(), UNVORO_VERSION, array( 'in_footer' => true, 'strategy' => 'async' ) );
		return '<div data-unvoro-form="' . esc_attr( $token ) . '"></div>';
	}

	/**
	 * On a parent page Unvoro created, list its published landing pages so the
	 * page has content and every landing page is linked from somewhere crawlable.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public function append_child_links( $content ) {
		if ( ! is_page() || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		$post_id = get_the_ID();
		if ( ! $post_id || '1' !== (string) get_post_meta( $post_id, self::PARENT_META, true ) ) {
			return $content;
		}
		$children = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'post_parent'    => $post_id,
				'meta_key'       => self::PAGE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'posts_per_page' => 200,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		if ( empty( $children ) ) {
			return $content;
		}
		$items = '';
		foreach ( $children as $child ) {
			$items .= '<li><a href="' . esc_url( get_permalink( $child ) ) . '">' . esc_html( get_the_title( $child ) ) . '</a></li>';
		}
		return $content . '<ul class="unvoro-landing-pages">' . $items . '</ul>';
	}
}
