<?php
/**
 * The active theme's design system, read from WordPress itself.
 *
 *   GET /theme-styles (auth) — global settings and styles (theme.json), the
 *   site's identity, and whether the theme is a block theme.
 *
 * Unvoro uses this as its most trusted brand source for this site: exact
 * presets instead of colours guessed from rendered CSS. Values are returned as
 * WordPress stores them (preset references included); Unvoro resolves them.
 *
 * @package Unvoro
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Theme styles REST route.
 */
class Unvoro_Theme_Styles {

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes() {
		register_rest_route(
			UNVORO_REST_NAMESPACE,
			'/theme-styles',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => array( 'Unvoro_Auth', 'verify_request' ),
				'callback'            => array( $this, 'handle' ),
			)
		);
	}

	/**
	 * Does the active theme ship global styles (theme.json)?
	 *
	 * @return bool
	 */
	public static function has_theme_json() {
		if ( function_exists( 'wp_theme_has_theme_json' ) ) {
			return (bool) wp_theme_has_theme_json();
		}
		return function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();
	}

	/**
	 * @return WP_REST_Response
	 */
	public function handle() {
		$theme    = wp_get_theme();
		$settings = function_exists( 'wp_get_global_settings' ) ? wp_get_global_settings() : array();
		$styles   = function_exists( 'wp_get_global_styles' ) ? wp_get_global_styles() : array();

		$logo_id  = (int) get_theme_mod( 'custom_logo' );
		$logo     = $logo_id ? wp_get_attachment_image_src( $logo_id, 'full' ) : false;
		$icon     = function_exists( 'get_site_icon_url' ) ? get_site_icon_url( 192 ) : '';

		return new WP_REST_Response(
			array(
				'theme'        => array(
					'name'         => $theme->get( 'Name' ),
					'stylesheet'   => get_stylesheet(),
					'isBlockTheme' => function_exists( 'wp_is_block_theme' ) && wp_is_block_theme(),
					'hasThemeJson' => self::has_theme_json(),
				),
				'identity'     => array(
					'siteName' => get_bloginfo( 'name' ),
					'homeUrl'  => home_url( '/' ),
					'logoUrl'  => $logo ? $logo[0] : '',
					'logoAlt'  => $logo_id ? (string) get_post_meta( $logo_id, '_wp_attachment_image_alt', true ) : '',
					'favicon'  => $icon ? $icon : '',
				),
				'settings'     => array(
					'color'      => array(
						'palette' => self::presets( $settings, array( 'color', 'palette' ) ),
					),
					'typography' => array(
						'fontFamilies' => self::presets( $settings, array( 'typography', 'fontFamilies' ) ),
						'fontSizes'    => self::presets( $settings, array( 'typography', 'fontSizes' ) ),
					),
					'spacing'    => array(
						'spacingSizes' => self::presets( $settings, array( 'spacing', 'spacingSizes' ) ),
					),
					'layout'     => isset( $settings['layout'] ) && is_array( $settings['layout'] ) ? array_intersect_key( $settings['layout'], array_flip( array( 'contentSize', 'wideSize' ) ) ) : array(),
				),
				'styles'       => self::styles_subset( is_array( $styles ) ? $styles : array() ),
			),
			200
		);
	}

	/**
	 * Theme presets win over default ones with the same slug; custom (user) presets win over both.
	 *
	 * @param array $settings Global settings.
	 * @param array $path     Path to an origin-keyed preset list.
	 * @return array
	 */
	private static function presets( $settings, $path ) {
		$node = $settings;
		foreach ( $path as $key ) {
			if ( ! is_array( $node ) || ! isset( $node[ $key ] ) ) {
				return array();
			}
			$node = $node[ $key ];
		}
		if ( ! is_array( $node ) ) {
			return array();
		}
		// Older WordPress returns a flat list rather than one list per origin.
		$origins = isset( $node[0] ) ? array( 'flat' => $node ) : $node;
		$out     = array();
		foreach ( array( 'flat', 'default', 'theme', 'custom' ) as $origin ) {
			if ( empty( $origins[ $origin ] ) || ! is_array( $origins[ $origin ] ) ) {
				continue;
			}
			foreach ( $origins[ $origin ] as $preset ) {
				if ( ! is_array( $preset ) || empty( $preset['slug'] ) ) {
					continue;
				}
				$value = null;
				foreach ( array( 'color', 'fontFamily', 'size' ) as $field ) {
					if ( isset( $preset[ $field ] ) && is_scalar( $preset[ $field ] ) ) {
						$value = (string) $preset[ $field ];
					}
				}
				// Font sizes as the theme renders them: fluid sizes become the same clamp() WordPress prints.
				if ( isset( $preset['size'] ) && function_exists( 'wp_get_typography_font_size_value' ) ) {
					$fluid = wp_get_typography_font_size_value( $preset );
					if ( is_string( $fluid ) && '' !== $fluid ) {
						$value = $fluid;
					}
				}
				if ( null !== $value ) {
					$out[ sanitize_key( $preset['slug'] ) ] = substr( $value, 0, 300 );
				}
			}
		}
		return $out;
	}

	/**
	 * Only the parts of global styles a landing page uses.
	 *
	 * @param array $styles Global styles.
	 * @return array
	 */
	private static function styles_subset( $styles ) {
		$pick = static function ( $node ) {
			if ( ! is_array( $node ) ) {
				return array();
			}
			return array_intersect_key( $node, array_flip( array( 'color', 'typography', 'border', 'spacing', 'shadow' ) ) );
		};
		$out = array(
			'root'     => $pick( $styles ),
			'elements' => array(),
			'blocks'   => array(),
		);
		foreach ( array( 'button', 'link', 'heading', 'h1', 'h2', 'h3' ) as $element ) {
			if ( isset( $styles['elements'][ $element ] ) ) {
				$out['elements'][ $element ] = $pick( $styles['elements'][ $element ] );
			}
		}
		foreach ( array( 'core/button', 'core/group', 'core/table', 'core/details' ) as $block ) {
			if ( isset( $styles['blocks'][ $block ] ) ) {
				$out['blocks'][ $block ] = $pick( $styles['blocks'][ $block ] );
			}
		}
		return $out;
	}
}
