<?php
/**
 * API-key authentication. Unvoro authenticates to this site with a key generated
 * here (Settings → Unvoro) and sent as `Authorization: Bearer <key>` or the
 * `X-Unvoro-Key` header — never the WordPress user password.
 *
 * @package Unvoro
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Generates, stores and verifies the connection API key.
 */
class Unvoro_Auth {

	const OPTION = 'unvoro_api_key';

	/**
	 * Current API key (empty string if none yet).
	 *
	 * @return string
	 */
	public static function get_key() {
		$key = get_option( self::OPTION, '' );
		return is_string( $key ) ? $key : '';
	}

	/**
	 * Generate a fresh key (48 url-safe chars) and store it, replacing any prior
	 * key. Stored non-autoloaded — it's only read on REST requests, not page loads.
	 *
	 * @return string The new key.
	 */
	public static function generate_key() {
		$key = wp_generate_password( 48, false, false );
		update_option( self::OPTION, $key, false );
		return $key;
	}

	/**
	 * Create a key only if one doesn't already exist (used on activation).
	 *
	 * @return string
	 */
	public static function maybe_generate_key() {
		$key = self::get_key();
		return '' === $key ? self::generate_key() : $key;
	}

	/**
	 * Delete the key, disconnecting the site.
	 */
	public static function revoke_key() {
		delete_option( self::OPTION );
	}

	/**
	 * Pull the presented key out of the request headers.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return string
	 */
	private static function presented_key( $request ) {
		$header = $request->get_header( 'x_unvoro_key' );
		if ( is_string( $header ) && '' !== trim( $header ) ) {
			return trim( $header );
		}

		$auth = $request->get_header( 'authorization' );
		if ( is_string( $auth ) && preg_match( '/^Bearer\s+(.+)$/i', trim( $auth ), $m ) ) {
			return trim( $m[1] );
		}

		return '';
	}

	/**
	 * REST permission callback: constant-time compare of the presented key against
	 * the stored one.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return true|WP_Error
	 */
	public static function verify_request( $request ) {
		$stored = self::get_key();
		if ( '' === $stored ) {
			return new WP_Error(
				'unvoro_not_connected',
				__( 'This site has no Unvoro API key. Generate one under Settings → Unvoro.', 'unvoro' ),
				array( 'status' => 503 )
			);
		}

		$presented = self::presented_key( $request );
		if ( '' === $presented || ! hash_equals( $stored, $presented ) ) {
			return new WP_Error(
				'unvoro_forbidden',
				__( 'Invalid or missing Unvoro API key.', 'unvoro' ),
				array( 'status' => 401 )
			);
		}

		return true;
	}
}
