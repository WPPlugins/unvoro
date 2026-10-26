<?php
/**
 * SEO for Unvoro-published posts. Stores the SEO payload as post meta and either:
 *  - writes it into the active SEO plugin's fields (Yoast / Rank Math / SEOPress),
 *    letting that plugin render the <head>; or
 *  - renders meta description / canonical / Open Graph / Twitter tags itself when
 *    no SEO plugin is active.
 * JSON-LD blocks Unvoro sends are always output (Unvoro decides which blocks to
 * send based on the detected plugin, so there's no duplication).
 *
 * @package Unvoro
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SEO storage + rendering service.
 */
class Unvoro_Seo {

	const JSONLD_META = '_unvoro_seo_jsonld';

	/** Per-page JSON-LD from Unvoro's on-page suggestions (1.3) — kept apart from the publisher's. */
	const SCHEMA_META = '_unvoro_schema_jsonld';

	public function __construct() {
		add_action( 'wp_head', array( $this, 'render' ), 1 );
		add_filter( 'pre_get_document_title', array( $this, 'document_title' ), 20 );
	}

	/**
	 * Use a stored SEO title (set by Unvoro, e.g. a one-click fix) as the page's
	 * <title> — only when no SEO plugin is active; with one, the title lives in
	 * that plugin's own field and it renders it.
	 *
	 * @param string $title Title so far.
	 * @return string
	 */
	public function document_title( $title ) {
		if ( '' !== self::active_seo_plugin() || ! is_singular() ) {
			return $title;
		}
		$stored = get_post_meta( get_queried_object_id(), '_unvoro_seo_title', true );
		return is_string( $stored ) && '' !== $stored ? $stored : $title;
	}

	/**
	 * Which known SEO plugin, if any, owns the <head>.
	 *
	 * @return string 'yoast' | 'rankmath' | 'seopress' | ''.
	 */
	public static function active_seo_plugin() {
		if ( defined( 'WPSEO_VERSION' ) ) {
			return 'yoast';
		}
		if ( class_exists( 'RankMath' ) || defined( 'RANK_MATH_VERSION' ) ) {
			return 'rankmath';
		}
		if ( defined( 'SEOPRESS_VERSION' ) || function_exists( 'seopress_init' ) ) {
			return 'seopress';
		}
		return '';
	}

	/**
	 * Normalize the incoming SEO bag to our canonical field set.
	 *
	 * @param array $seo Raw payload.
	 * @return array
	 */
	private function normalize( $seo ) {
		$get = static function ( $key ) use ( $seo ) {
			return isset( $seo[ $key ] ) && is_string( $seo[ $key ] ) ? trim( $seo[ $key ] ) : '';
		};
		return array(
			'title'               => sanitize_text_field( $get( 'meta_title' ) ),
			'metadesc'            => sanitize_text_field( $get( 'meta_description' ) ),
			'canonical'           => esc_url_raw( $get( 'canonical' ) ),
			'og_title'            => sanitize_text_field( $get( 'og_title' ) ),
			'og_description'      => sanitize_text_field( $get( 'og_description' ) ),
			'og_type'             => sanitize_text_field( $get( 'og_type' ) ),
			'twitter_card'        => sanitize_text_field( $get( 'twitter_card' ) ),
			'twitter_title'       => sanitize_text_field( $get( 'twitter_title' ) ),
			'twitter_description' => sanitize_text_field( $get( 'twitter_description' ) ),
			'focus_keyword'       => sanitize_text_field( $get( 'focus_keyword' ) ),
		);
	}

	/**
	 * Store SEO fields on the post + mirror them into the active SEO plugin.
	 *
	 * @param int   $post_id Post.
	 * @param array $seo     Raw payload.
	 */
	public function apply( $post_id, $seo ) {
		$f = $this->normalize( $seo );

		foreach ( $f as $key => $value ) {
			if ( '' !== $value ) {
				update_post_meta( $post_id, '_unvoro_seo_' . $key, $value );
			} else {
				delete_post_meta( $post_id, '_unvoro_seo_' . $key );
			}
		}

		$plugin = self::active_seo_plugin();
		if ( '' !== $plugin ) {
			$this->write_plugin_fields( $post_id, $plugin, $f );
		}
	}

	/**
	 * Persist Unvoro's JSON-LD blocks (array of JSON strings or objects) as a single
	 * JSON-encoded meta value.
	 *
	 * @param int   $post_id Post.
	 * @param mixed $blocks  Array of blocks.
	 */
	public function set_jsonld( $post_id, $blocks ) {
		if ( ! is_array( $blocks ) ) {
			$blocks = array();
		}
		$clean = array();
		foreach ( $blocks as $block ) {
			$decoded = is_string( $block ) ? json_decode( $block, true ) : $block;
			if ( is_array( $decoded ) && ! empty( $decoded ) ) {
				$clean[] = $decoded;
			}
		}
		if ( empty( $clean ) ) {
			delete_post_meta( $post_id, self::JSONLD_META );
			return;
		}
		update_post_meta( $post_id, self::JSONLD_META, wp_json_encode( $clean ) );
	}

	/**
	 * Map + write the SEO fields into a specific plugin's post meta.
	 *
	 * @param int    $post_id Post.
	 * @param string $plugin  Plugin slug.
	 * @param array  $f       Normalized fields.
	 */
	private function write_plugin_fields( $post_id, $plugin, $f ) {
		$maps = array(
			'yoast'    => array(
				'title'               => '_yoast_wpseo_title',
				'metadesc'            => '_yoast_wpseo_metadesc',
				'focus_keyword'       => '_yoast_wpseo_focuskw',
				'canonical'           => '_yoast_wpseo_canonical',
				'og_title'            => '_yoast_wpseo_opengraph-title',
				'og_description'      => '_yoast_wpseo_opengraph-description',
				'twitter_title'       => '_yoast_wpseo_twitter-title',
				'twitter_description' => '_yoast_wpseo_twitter-description',
			),
			'rankmath' => array(
				'title'               => 'rank_math_title',
				'metadesc'            => 'rank_math_description',
				'focus_keyword'       => 'rank_math_focus_keyword',
				'canonical'           => 'rank_math_canonical_url',
				'og_title'            => 'rank_math_facebook_title',
				'og_description'      => 'rank_math_facebook_description',
				'twitter_title'       => 'rank_math_twitter_title',
				'twitter_description' => 'rank_math_twitter_description',
			),
			'seopress' => array(
				'title'               => '_seopress_titles_title',
				'metadesc'            => '_seopress_titles_desc',
				'focus_keyword'       => '_seopress_analysis_target_kw',
				'canonical'           => '_seopress_robots_canonical',
				'og_title'            => '_seopress_social_fb_title',
				'og_description'      => '_seopress_social_fb_desc',
				'twitter_title'       => '_seopress_social_twitter_title',
				'twitter_description' => '_seopress_social_twitter_desc',
			),
		);

		if ( empty( $maps[ $plugin ] ) ) {
			return;
		}
		foreach ( $maps[ $plugin ] as $field => $meta_key ) {
			if ( ! empty( $f[ $field ] ) ) {
				update_post_meta( $post_id, $meta_key, $f[ $field ] );
			}
		}
	}

	/**
	 * Whether we should render head meta tags ourselves.
	 *
	 * @return bool
	 */
	private function should_render_head() {
		$settings = wp_parse_args( get_option( 'unvoro_settings', array() ), array( 'render_head' => 'auto' ) );
		switch ( $settings['render_head'] ) {
			case 'off':
				return false;
			case 'on':
				return true;
			case 'auto':
			default:
				return '' === self::active_seo_plugin();
		}
	}

	/**
	 * Output meta tags + JSON-LD for an Unvoro-managed singular post.
	 */
	public function render() {
		// Any singular page, not only posts: one-click fixes also write SEO
		// fields onto pages and products. Only stored `_unvoro_seo_*` values are
		// output, so pages Unvoro never touched are unaffected.
		if ( ! is_singular() ) {
			return;
		}
		$post_id = get_queried_object_id();
		if ( ! $post_id ) {
			return;
		}

		$this->render_head_meta( $post_id );
		$this->render_jsonld( $post_id );
		$this->render_page_schema( $post_id );
	}

	/**
	 * Output the page's suggested structured data. Unvoro only suggests types the
	 * page is missing, so this renders alongside an SEO plugin's own graph.
	 *
	 * @param int $post_id Post.
	 */
	private function render_page_schema( $post_id ) {
		$raw = get_post_meta( $post_id, self::SCHEMA_META, true );
		$json = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;
		if ( ! is_array( $json ) || empty( $json ) ) {
			return;
		}
		$out = wp_json_encode( $json, JSON_HEX_TAG );
		if ( false !== $out ) {
			echo "\n" . '<script type="application/ld+json">' . $out . '</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON_HEX_TAG escapes < and >.
		}
	}

	/**
	 * Render meta description / canonical / OG / Twitter tags from stored meta.
	 *
	 * @param int $post_id Post.
	 */
	private function render_head_meta( $post_id ) {
		if ( ! $this->should_render_head() ) {
			return;
		}

		$get = static function ( $key ) use ( $post_id ) {
			$v = get_post_meta( $post_id, '_unvoro_seo_' . $key, true );
			return is_string( $v ) ? $v : '';
		};

		$desc      = $get( 'metadesc' );
		$canonical = $get( 'canonical' );
		$og_title  = $get( 'og_title' );
		$og_desc   = $get( 'og_description' );
		$og_type   = $get( 'og_type' );
		$tw_card   = $get( 'twitter_card' );
		$tw_title  = $get( 'twitter_title' );
		$tw_desc   = $get( 'twitter_description' );

		$out = array();
		if ( '' !== $desc ) {
			$out[] = '<meta name="description" content="' . esc_attr( $desc ) . '" />';
		}
		if ( '' !== $canonical ) {
			// Own the canonical so WP core's rel_canonical doesn't duplicate it.
			remove_action( 'wp_head', 'rel_canonical' );
			$out[] = '<link rel="canonical" href="' . esc_url( $canonical ) . '" />';
			$out[] = '<meta property="og:url" content="' . esc_url( $canonical ) . '" />';
		}
		if ( '' !== $og_title ) {
			$out[] = '<meta property="og:title" content="' . esc_attr( $og_title ) . '" />';
		}
		if ( '' !== $og_desc ) {
			$out[] = '<meta property="og:description" content="' . esc_attr( $og_desc ) . '" />';
		}
		if ( '' !== $og_type ) {
			$out[] = '<meta property="og:type" content="' . esc_attr( $og_type ) . '" />';
		}
		if ( '' !== $tw_card ) {
			$out[] = '<meta name="twitter:card" content="' . esc_attr( $tw_card ) . '" />';
		}
		if ( '' !== $tw_title ) {
			$out[] = '<meta name="twitter:title" content="' . esc_attr( $tw_title ) . '" />';
		}
		if ( '' !== $tw_desc ) {
			$out[] = '<meta name="twitter:description" content="' . esc_attr( $tw_desc ) . '" />';
		}

		// og:image / twitter:image from the post's featured image (when set). Only
		// runs on the self-render path, so a SEO plugin's own image tags win when
		// one is active. Full size — Unvoro's stock sideloads are ~1880px wide,
		// comfortably over the 1200×630 social minimum.
		$thumb = $get( 'og_image' );
		if ( '' === $thumb ) {
			$thumb = has_post_thumbnail( $post_id ) ? get_the_post_thumbnail_url( $post_id, 'full' ) : '';
		}
		if ( is_string( $thumb ) && '' !== $thumb ) {
			$out[] = '<meta property="og:image" content="' . esc_url( $thumb ) . '" />';
			$out[] = '<meta name="twitter:image" content="' . esc_url( $thumb ) . '" />';
			// A large-image card needs an image; set the card type if none was sent.
			if ( '' === $tw_card ) {
				$out[] = '<meta name="twitter:card" content="summary_large_image" />';
			}
		}

		if ( ! empty( $out ) ) {
			// Each line is individually escaped above.
			echo "\n<!-- Unvoro SEO -->\n" . implode( "\n", $out ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	/**
	 * Whether a JSON-LD block is an article type that should carry an `image`.
	 *
	 * @param array $block Decoded JSON-LD block.
	 * @return bool
	 */
	private function is_article_block( $block ) {
		$type  = isset( $block['@type'] ) ? $block['@type'] : '';
		$types = is_array( $type ) ? $type : array( $type );
		foreach ( $types as $t ) {
			if ( in_array( $t, array( 'BlogPosting', 'Article', 'NewsArticle' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Output stored JSON-LD blocks as ld+json script tags. Re-encoding validates
	 * the JSON and escapes slashes (so a block can't break out of the script tag).
	 *
	 * @param int $post_id Post.
	 */
	private function render_jsonld( $post_id ) {
		$raw = get_post_meta( $post_id, self::JSONLD_META, true );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return;
		}
		$blocks = json_decode( $raw, true );
		if ( ! is_array( $blocks ) ) {
			return;
		}
		// Backfill the article image from the featured image: Unvoro builds the
		// JSON-LD before the post (and its image) exist, so a BlogPosting block
		// otherwise ships without the `image` Google recommends for rich results.
		$thumb = has_post_thumbnail( $post_id ) ? get_the_post_thumbnail_url( $post_id, 'full' ) : '';
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) || empty( $block ) ) {
				continue;
			}
			if ( '' !== $thumb && empty( $block['image'] ) && $this->is_article_block( $block ) ) {
				$block['image'] = $thumb;
			}
			$json = wp_json_encode( $block );
			if ( false === $json ) {
				continue;
			}
			// wp_json_encode escapes "/" as "\/", so "</script>" cannot appear.
			echo "\n" . '<script type="application/ld+json">' . $json . '</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}
}
