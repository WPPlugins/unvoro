<?php
/**
 * REST API surface under /wp-json/unvoro/v1.
 *
 *   POST /publish  — create or update a post from an Unvoro payload (auth).
 *   GET  /status   — verify the key + report site capabilities (auth).
 *   GET  /ping     — unauthenticated discovery (plugin + version only).
 *
 * @package Unvoro
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and handles the Unvoro REST routes.
 */
class Unvoro_Rest {

	/** @var Unvoro_Publisher */
	private $publisher;

	/**
	 * @param Unvoro_Publisher $publisher Publishing service.
	 */
	public function __construct( $publisher ) {
		$this->publisher = $publisher;
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register all routes.
	 */
	public function register_routes() {
		register_rest_route(
			UNVORO_REST_NAMESPACE,
			'/publish',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => array( 'Unvoro_Auth', 'verify_request' ),
				'callback'            => array( $this, 'handle_publish' ),
				'args'                => $this->publish_args(),
			)
		);

		register_rest_route(
			UNVORO_REST_NAMESPACE,
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => array( 'Unvoro_Auth', 'verify_request' ),
				'callback'            => array( $this, 'handle_status' ),
			)
		);

		register_rest_route(
			UNVORO_REST_NAMESPACE,
			'/ping',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => '__return_true',
				'callback'            => array( $this, 'handle_ping' ),
			)
		);
	}

	/**
	 * Argument schema for /publish. Nested `seo` / `json_ld` are validated in the
	 * publisher; here we enforce the essentials.
	 *
	 * @return array
	 */
	private function publish_args() {
		return array(
			'entry_id' => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
				'description'       => __( 'Stable Unvoro identifier for idempotent re-publish.', 'unvoro' ),
			),
			'title'    => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'content'  => array(
				'type'     => 'string',
				'required' => true,
			),
			'status'   => array(
				'type'              => 'string',
				'enum'              => array( 'publish', 'draft' ),
				'sanitize_callback' => 'sanitize_key',
			),
		);
	}

	/**
	 * POST /publish handler.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_publish( $request ) {
		$result = $this->publisher->publish( $request->get_params() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * GET /status handler.
	 *
	 * @return WP_REST_Response
	 */
	public function handle_status() {
		return new WP_REST_Response(
			array(
				'ok'         => true,
				'plugin'     => 'unvoro',
				'version'    => UNVORO_VERSION,
				'wp_version' => get_bloginfo( 'version' ),
				'site_url'   => home_url(),
				'seo_plugin'   => Unvoro_Seo::active_seo_plugin(),
				'capabilities' => array_merge( Unvoro_Fixes::capabilities(), Unvoro_Recommendations::capabilities() ),
				'front_page'   => array(
					'type'    => 'page' === get_option( 'show_on_front' ) ? 'page' : 'posts',
					'page_id' => (int) get_option( 'page_on_front' ),
				),
			),
			200
		);
	}

	/**
	 * GET /ping handler (no auth) — lets Unvoro detect the plugin is installed.
	 *
	 * @return WP_REST_Response
	 */
	public function handle_ping() {
		return new WP_REST_Response(
			array(
				'ok'      => true,
				'plugin'  => 'unvoro',
				'version' => UNVORO_VERSION,
			),
			200
		);
	}
}
