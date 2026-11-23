<?php
/** WordPress-owned forms and isolated landing templates. @package Unvoro */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class Unvoro_Native_Lead {
	const MODE_META = '_unvoro_form_mode';
	const FORM_META = '_unvoro_native_form';
	const STANDALONE_META = '_unvoro_standalone';
	const BRAND_META = '_unvoro_brand_name';
	const IDENTITY_META = '_unvoro_brand_identity';

	public function __construct() {
		add_action( 'init', array( $this, 'register_leads' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'admin_post_unvoro_native_lead', array( $this, 'submit' ) );
		add_action( 'admin_post_nopriv_unvoro_native_lead', array( $this, 'submit' ) );
		add_filter( 'template_include', array( $this, 'template' ), 99 );
		add_filter( 'body_class', array( $this, 'body_class' ) );
		add_filter( 'the_content', array( $this, 'align_in_theme' ), 20 );
		add_action( 'wp_head', array( $this, 'print_theme_fit' ), 30 );
	}

	/** Theme layout and the theme supports wide content: the page renders at the wide width. */
	private static function is_wide_in_theme( $id ) {
		if ( ! $id || get_post_meta( $id, self::STANDALONE_META, true ) ) { return false; }
		return ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) || current_theme_supports( 'align-wide' );
	}

	/**
	 * A block theme prints the page title in its narrow reading column; the
	 * landing page below it is wide. Give the title the same width so the two
	 * line up. Classic themes size their own title and wide content alike.
	 */
	public function print_theme_fit() {
		if ( ! self::is_wide_in_theme( self::landing_id() ) || ! function_exists( 'wp_is_block_theme' ) || ! wp_is_block_theme() ) { return; }
		echo '<style id="unvoro-theme-fit">body.unvoro-in-theme .wp-block-post-title{max-width:var(--wp--style--global--wide-size);margin-inline:auto}</style>' . "\n";
	}

	/** A published Unvoro landing page being viewed, or 0. */
	private static function landing_id() {
		$id = get_queried_object_id();
		return $id && is_page() && 'publish' === get_post_status( $id ) && get_post_meta( $id, Unvoro_Landing::PAGE_META, true ) ? $id : 0;
	}

	/**
	 * A landing page rendered inside the site's theme takes its typography,
	 * colours and (where the theme defines them) buttons from the theme. The
	 * page stylesheet keys off these classes.
	 */
	public function body_class( $classes ) {
		$id = self::landing_id();
		if ( $id && ! get_post_meta( $id, self::STANDALONE_META, true ) ) {
			$classes[] = 'unvoro-in-theme';
			if ( Unvoro_Theme_Styles::has_theme_json() ) { $classes[] = 'unvoro-theme-json'; }
		}
		return $classes;
	}

	/**
	 * Block themes constrain post content to the narrow reading width; mark the
	 * landing page wide so its hero and card grids use the theme's wide width.
	 */
	public function align_in_theme( $content ) {
		$id = self::landing_id();
		if ( ! $id || get_the_ID() !== $id ) { return $content; }
		return self::is_wide_in_theme( $id ) ? preg_replace( '/class="unvoro-lp(?=[\s"])/', 'class="unvoro-lp alignwide', $content, 1 ) : $content;
	}

	public function register_routes() {
		register_rest_route( UNVORO_REST_NAMESPACE, '/landing-leads', array(
			'methods' => WP_REST_Server::READABLE,
			'permission_callback' => array( 'Unvoro_Auth', 'verify_request' ),
			'callback' => array( $this, 'list_leads' ),
			'args' => array(
				'unvoro_page_id' => array( 'type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
				'after_id' => array( 'type' => 'integer', 'default' => 0, 'minimum' => 0 ),
				'limit' => array( 'type' => 'integer', 'default' => 100, 'minimum' => 1, 'maximum' => 100 ),
			),
		) );
	}

	public function list_leads( $request ) {
		global $wpdb;
		$page_ids = get_posts( array( 'post_type' => 'page', 'post_status' => array( 'publish', 'draft', 'private', 'pending', 'trash' ), 'meta_key' => Unvoro_Landing::PAGE_META, 'meta_value' => $request['unvoro_page_id'], 'fields' => 'ids', 'posts_per_page' => 1 ) );
		if ( ! $page_ids ) { return new WP_Error( 'unvoro_not_found', 'Landing page not found.', array( 'status' => 404 ) ); }
		$page_id = (int) $page_ids[0];
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id=p.ID AND m.meta_key='_unvoro_page_id' WHERE p.post_type='unvoro_lead' AND p.post_status='private' AND m.meta_value=%s AND p.ID>%d ORDER BY p.ID ASC LIMIT %d",
			(string) $page_id, absint( $request['after_id'] ), min( 100, max( 1, (int) $request['limit'] ) )
		) );
		$leads = array();
		foreach ( $ids as $id ) {
			$answers = json_decode( get_post_field( 'post_content', $id ), true );
			$email = (string) get_post_meta( $id, '_unvoro_email', true );
			$tracking = get_post_meta( $id, '_unvoro_attribution', true );
			$leads[] = array( 'attribution' => is_array( $tracking ) ? $tracking : array(), 'referrer' => is_array( $tracking ) && isset( $tracking['referrer'] ) ? $tracking['referrer'] : null, 'isTest' => '1' === get_post_meta( $id, '_unvoro_is_test', true ), 'isSpam' => false, 'id' => (int) $id, 'pageId' => (string) $request['unvoro_page_id'], 'wpPageId' => $page_id, 'answers' => is_array( $answers ) ? $answers : array(), 'email' => $email ?: null, 'consentGiven' => '1' === get_post_meta( $id, '_unvoro_consent', true ), 'createdAt' => get_post_time( 'c', true, $id ) );
		}
		return new WP_REST_Response( array( 'leads' => $leads ), 200 );
	}

	public function register_leads() {
		register_post_type( 'unvoro_lead', array(
			'labels' => array( 'name' => __( 'Landing page leads', 'unvoro' ), 'singular_name' => __( 'Landing page lead', 'unvoro' ) ),
			'public' => false, 'publicly_queryable' => false, 'exclude_from_search' => true,
			'show_ui' => true, 'show_in_rest' => false, 'rewrite' => false, 'query_var' => false,
			'supports' => array( 'title', 'editor' ), 'map_meta_cap' => false,
			'capabilities' => array_fill_keys( array( 'edit_post', 'read_post', 'delete_post', 'edit_posts', 'edit_others_posts', 'publish_posts', 'read_private_posts', 'delete_posts', 'delete_private_posts', 'delete_published_posts', 'delete_others_posts', 'edit_private_posts', 'edit_published_posts' ), 'manage_options' ) + array( 'create_posts' => 'do_not_allow' ),
		) );
	}

	/** Only explicit HTTPS identity assets; CSS providers are narrowly allowlisted. */
	public static function identity( $raw ) {
		if ( ! is_array( $raw ) ) { return array(); }
		$out = array();
		foreach ( array( 'homeUrl', 'logoUrl', 'fontStylesheetUrl' ) as $key ) {
			$value = isset( $raw[ $key ] ) && is_string( $raw[ $key ] ) ? $raw[ $key ] : '';
			$parts = wp_parse_url( $value );
			if ( ! $parts || ! isset( $parts['scheme'], $parts['host'] ) || 'https' !== strtolower( $parts['scheme'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) { continue; }
			if ( 'fontStylesheetUrl' === $key && ( 'fonts.googleapis.com' !== strtolower( $parts['host'] ) || isset( $parts['port'] ) || isset( $parts['fragment'] ) || ! in_array( isset( $parts['path'] ) ? $parts['path'] : '', array( '/css', '/css2' ), true ) ) ) { continue; }
			$out[ $key ] = esc_url_raw( $value, array( 'https' ) );
		}
		$out['logoAlt'] = isset( $raw['logoAlt'] ) && is_string( $raw['logoAlt'] ) ? sanitize_text_field( $raw['logoAlt'] ) : '';
		return $out;
	}

	/** Validate at publish time; malformed configuration never creates a page. */
	public static function config( $raw ) {
		if ( null === $raw ) { $raw = array(); }
		if ( ! is_array( $raw ) ) { return new WP_Error( 'unvoro_bad_form', 'native_form must be an object.', array( 'status' => 400 ) ); }
		$defaults = array(
			array( 'key' => 'name', 'label' => 'First name', 'type' => 'text', 'required' => true ),
			array( 'key' => 'email', 'label' => 'Work email', 'type' => 'email', 'required' => true ),
			array( 'key' => 'company', 'label' => 'Company', 'type' => 'text', 'required' => true ),
			array( 'key' => 'phone', 'label' => 'Phone', 'type' => 'tel', 'required' => false ),
			array( 'key' => 'message', 'label' => 'Message', 'type' => 'textarea', 'required' => false ),
		);
		$fields = isset( $raw['fields'] ) ? $raw['fields'] : $defaults;
		if ( ! is_array( $fields ) || ! count( $fields ) || count( $fields ) > 12 ) { return new WP_Error( 'unvoro_bad_form', 'Supply between 1 and 12 fields.', array( 'status' => 400 ) ); }
		$clean = array(); $keys = array();
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) { return new WP_Error( 'unvoro_bad_form', 'Each form field must be an object.', array( 'status' => 400 ) ); }
			$key = isset( $field['key'] ) && is_string( $field['key'] ) ? $field['key'] : '';
			$type = isset( $field['type'] ) ? $field['type'] : 'text';
			if ( ! preg_match( '/^[a-zA-Z][a-zA-Z0-9_]{0,49}$/', $key ) || in_array( $key, array( 'action', 'page_id', 'website', 'consent' ), true ) || 0 === strpos( $key, 'unvoro_' ) || isset( $keys[ $key ] ) || ! in_array( $type, array( 'text', 'email', 'tel', 'textarea', 'select' ), true ) || empty( $field['label'] ) || ! is_string( $field['label'] ) ) {
				return new WP_Error( 'unvoro_bad_form', 'Invalid or duplicate form field.', array( 'status' => 400 ) );
			}
			$keys[ $key ] = true;
			$item = array( 'key' => $key, 'label' => substr( sanitize_text_field( $field['label'] ), 0, 200 ), 'type' => $type, 'required' => ! empty( $field['required'] ) );
			if ( 'select' === $type ) {
				if ( empty( $field['options'] ) || ! is_array( $field['options'] ) || count( $field['options'] ) > 20 ) { return new WP_Error( 'unvoro_bad_form', 'Select fields need options.', array( 'status' => 400 ) ); }
				$item['options'] = array();
				foreach ( $field['options'] as $option ) {
					if ( ! is_string( $option ) || '' === trim( $option ) ) { return new WP_Error( 'unvoro_bad_form', 'Invalid select option.', array( 'status' => 400 ) ); }
					$item['options'][] = substr( sanitize_text_field( $option ), 0, 200 );
				}
			}
			$clean[] = $item;
		}
		$has_email = false;
		foreach ( $clean as $field ) { if ( 'email' === $field['type'] && $field['required'] ) { $has_email = true; } }
		if ( ! $has_email ) { return new WP_Error( 'unvoro_bad_form', 'A required email field is needed.', array( 'status' => 400 ) ); }
		$result = array( 'fields' => $clean, 'requireConsent' => ! empty( $raw['requireConsent'] ) );
		foreach ( array( 'headline' => 'Tell us what you need', 'buttonText' => 'Send enquiry', 'successMessage' => 'Thank you. Your enquiry has been received.', 'consentText' => 'I agree to be contacted about my enquiry.' ) as $key => $fallback ) {
			$result[ $key ] = isset( $raw[ $key ] ) && is_string( $raw[ $key ] ) && '' !== trim( $raw[ $key ] ) ? substr( sanitize_text_field( $raw[ $key ] ), 0, 500 ) : $fallback;
		}
		$result['clusterId'] = isset( $raw['clusterId'] ) && is_string( $raw['clusterId'] ) ? substr( sanitize_text_field( $raw['clusterId'] ), 0, 100 ) : '';
		$result['privacyUrl'] = isset( $raw['privacyUrl'] ) && is_string( $raw['privacyUrl'] ) ? esc_url_raw( $raw['privacyUrl'], array( 'https' ) ) : '';
		return $result;
	}

	/** Attribution deliberately discards URL queries/fragments except allowlisted campaign ids. */
	private static function path_url( $value ) {
		if ( ! is_string( $value ) ) { return ''; }
		$parts = wp_parse_url( $value );
		if ( ! $parts || empty( $parts['host'] ) || empty( $parts['scheme'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) { return ''; }
		return substr( esc_url_raw( $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . ( isset( $parts['path'] ) ? $parts['path'] : '/' ) ), 0, 500 );
	}

	private static function campaign_keys() {
		return array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'gclid', 'gbraid', 'wbraid', 'fbclid', 'msclkid', 'ttclid', 'li_fat_id', 'twclid' );
	}

	public static function attribution( $id, $config, $input, $referrer = '' ) {
		$out = array( 'pageId' => (string) get_post_meta( $id, Unvoro_Landing::PAGE_META, true ), 'clusterId' => $config['clusterId'], 'landingUrl' => self::path_url( get_permalink( $id ) ), 'referrer' => self::path_url( $referrer ), 'utm' => array(), 'clickIds' => array() );
		foreach ( self::campaign_keys() as $key ) {
			$value = isset( $input[ $key ] ) && is_string( $input[ $key ] ) ? substr( trim( wp_unslash( $input[ $key ] ) ), 0, 200 ) : '';
			if ( '' !== $value && preg_match( '/^[a-zA-Z0-9_ .:+\/|~%\-]+$/', $value ) ) { $out[ 0 === strpos( $key, 'utm_' ) ? 'utm' : 'clickIds' ][ $key ] = $value; }
		}
		return $out;
	}

	public function template( $template ) {
		$id = self::landing_id();
		if ( ! $id ) { return $template; }
		// Native form nonces must not be cached past their lifetime, whichever template renders the page.
		if ( 'wordpress' === get_post_meta( $id, self::MODE_META, true ) ) { nocache_headers(); }
		return get_post_meta( $id, self::STANDALONE_META, true ) ? UNVORO_DIR . 'templates/landing.php' : $template;
	}

	public static function render( $id ) {
		if ( 'publish' !== get_post_status( $id ) || ! get_post_meta( $id, Unvoro_Landing::PAGE_META, true ) ) { return ''; }
		$config = self::config( get_post_meta( $id, self::FORM_META, true ) );
		if ( is_wp_error( $config ) ) { return ''; }
		if ( isset( $_GET['unvoro_submitted'] ) && '1' === $_GET['unvoro_submitted'] ) { return '<div class="unvoro-native-success" role="status">' . esc_html( $config['successMessage'] ) . '</div>'; }
		$prefix = wp_unique_id( 'unvoro-form-' );
		$html = '<form class="unvoro-native-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><h2>' . esc_html( $config['headline'] ) . '</h2>';
		$html .= '<input type="hidden" name="action" value="unvoro_native_lead"><input type="hidden" name="page_id" value="' . esc_attr( $id ) . '">';
		$tracking = self::attribution( $id, $config, $_GET, isset( $_SERVER['HTTP_REFERER'] ) ? $_SERVER['HTTP_REFERER'] : '' );
		foreach ( array( 'pageId' => 'page_id', 'clusterId' => 'cluster_id', 'landingUrl' => 'landing_url', 'referrer' => 'referrer' ) as $key => $field ) {
			$html .= '<input type="hidden" name="unvoro_' . esc_attr( $field ) . '" value="' . esc_attr( $tracking[ $key ] ) . '">';
		}
		foreach ( array_merge( $tracking['utm'], $tracking['clickIds'] ) as $key => $value ) {
			$html .= '<input type="hidden" name="unvoro_' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '">';
		}
		$html .= wp_nonce_field( 'unvoro_native_lead_' . $id, '_wpnonce', false, false );
		$html .= '<div class="unvoro-native-trap" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden"><label>Leave this field empty<input name="website" type="text" tabindex="-1" autocomplete="off"></label></div>';
		foreach ( $config['fields'] as $field ) {
			$input_id = $prefix . '-' . $field['key'];
			$attrs = ' id="' . esc_attr( $input_id ) . '" name="' . esc_attr( $field['key'] ) . '"' . ( $field['required'] ? ' required' : '' );
			$html .= '<div class="unvoro-native-field"><label for="' . esc_attr( $input_id ) . '">' . esc_html( $field['label'] ) . ( $field['required'] ? ' <span aria-hidden="true">*</span>' : '' ) . '</label>';
			if ( 'textarea' === $field['type'] ) { $html .= '<textarea' . $attrs . ' rows="4" maxlength="5000"></textarea>'; }
			elseif ( 'select' === $field['type'] ) {
				$html .= '<select' . $attrs . '><option value="">Choose an option</option>';
				foreach ( $field['options'] as $option ) { $html .= '<option value="' . esc_attr( $option ) . '">' . esc_html( $option ) . '</option>'; }
				$html .= '</select>';
			} else { $html .= '<input' . $attrs . ' type="' . esc_attr( $field['type'] ) . '" maxlength="300">'; }
			$html .= '</div>';
		}
		if ( $config['requireConsent'] ) { $html .= '<label class="unvoro-native-consent"><input type="checkbox" name="consent" value="1" required> <span>' . esc_html( $config['consentText'] ) . '</span></label>'; }
		if ( $config['privacyUrl'] ) { $html .= '<p><a href="' . esc_url( $config['privacyUrl'] ) . '">Privacy policy</a></p>'; }
		return $html . '<button class="unvoro-lp__button wp-block-button__link wp-element-button" type="submit">' . esc_html( $config['buttonText'] ) . '</button></form>';
	}

	public function submit() {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) ) { wp_die( 'Method not allowed.', '', array( 'response' => 405 ) ); }
		$id = isset( $_POST['page_id'] ) && is_scalar( $_POST['page_id'] ) ? absint( $_POST['page_id'] ) : 0;
		if ( ! $id || 'page' !== get_post_type( $id ) || 'publish' !== get_post_status( $id ) || ! get_post_meta( $id, Unvoro_Landing::PAGE_META, true ) || 'wordpress' !== get_post_meta( $id, self::MODE_META, true ) ) { wp_die( 'Page not found.', '', array( 'response' => 404 ) ); }
		$nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'unvoro_native_lead_' . $id ) ) { wp_die( 'Your form has expired. Reload the page and try again.', '', array( 'response' => 403 ) ); }
		$redirect = add_query_arg( 'unvoro_submitted', '1', get_permalink( $id ) );
		if ( ! empty( $_POST['website'] ) ) { wp_safe_redirect( $redirect, 303 ); exit; }
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : 'unknown';
		$limit_key = 'unvoro_lead_' . hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) );
		$attempts = (int) get_transient( $limit_key );
		if ( $attempts >= 10 ) { wp_die( 'Too many attempts. Please try again later.', '', array( 'response' => 429 ) ); }
		set_transient( $limit_key, $attempts + 1, 15 * MINUTE_IN_SECONDS );
		$config = self::config( get_post_meta( $id, self::FORM_META, true ) );
		if ( is_wp_error( $config ) ) { wp_die( 'Form unavailable.', '', array( 'response' => 503 ) ); }
		$answers = array();
		$email = '';
		foreach ( $config['fields'] as $field ) {
			$value = isset( $_POST[ $field['key'] ] ) && is_string( $_POST[ $field['key'] ] ) ? trim( wp_unslash( $_POST[ $field['key'] ] ) ) : '';
			$clean_value = 'textarea' === $field['type'] ? sanitize_textarea_field( $value ) : sanitize_text_field( $value );
			if ( ( $field['required'] && '' === trim( $clean_value ) ) || strlen( $value ) > ( 'textarea' === $field['type'] ? 5000 : 300 ) || ( '' !== $value && 'email' === $field['type'] && ! is_email( $value ) ) || ( '' !== $value && 'select' === $field['type'] && ! in_array( $value, $field['options'], true ) ) ) { wp_die( 'Please provide a valid value for ' . esc_html( $field['label'] ) . '.', '', array( 'response' => 400 ) ); }
			if ( 'email' === $field['type'] && '' !== $value && '' === $email ) { $email = sanitize_email( $value ); }
			$answers[ $field['key'] ] = $clean_value;
		}
		if ( $config['requireConsent'] && ( ! isset( $_POST['consent'] ) || '1' !== $_POST['consent'] ) ) { wp_die( 'Consent is required.', '', array( 'response' => 400 ) ); }
		$campaign = array();
		foreach ( self::campaign_keys() as $key ) { if ( isset( $_POST[ 'unvoro_' . $key ] ) ) { $campaign[ $key ] = $_POST[ 'unvoro_' . $key ]; } }
		// Page, cluster and landing URL are derived from saved configuration, never hidden inputs.
		$tracking = self::attribution( $id, $config, $campaign, isset( $_POST['unvoro_referrer'] ) ? $_POST['unvoro_referrer'] : '' );
		$lead = wp_insert_post( array(
			'post_type' => 'unvoro_lead', 'post_status' => 'private', 'post_title' => sprintf( 'Enquiry: %s — %s', get_the_title( $id ), current_time( 'mysql' ) ),
			'post_content' => wp_slash( wp_json_encode( $answers, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) ),
			'meta_input' => array( '_unvoro_attribution' => $tracking, '_unvoro_page_id' => $id, '_unvoro_email' => $email, '_unvoro_consent' => $config['requireConsent'] ? '1' : '0', '_unvoro_consent_text' => $config['requireConsent'] ? $config['consentText'] : '' ),
		), true );
		if ( is_wp_error( $lead ) ) { wp_die( 'Your enquiry could not be saved. Please try again.', '', array( 'response' => 500 ) ); }
		wp_safe_redirect( $redirect, 303 ); exit;
	}
}
