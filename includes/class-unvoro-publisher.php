<?php
/**
 * Turns an Unvoro publish payload into a WordPress post: idempotent create/update,
 * category + author, featured-image sideload, and SEO delegation.
 *
 * @package Unvoro
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Publishing service.
 */
class Unvoro_Publisher {

	const ENTRY_META = '_unvoro_entry_id';
	const FEATURED_SRC_META = '_unvoro_featured_src';

	/** @var Unvoro_Seo */
	private $seo;

	/**
	 * @param Unvoro_Seo $seo SEO service.
	 */
	public function __construct( $seo ) {
		$this->seo = $seo;
	}

	/**
	 * Create or update a post from the payload.
	 *
	 * @param array $data Request params.
	 * @return array|WP_Error { id, url, status, updated } on success.
	 */
	public function publish( $data ) {
		$entry_id = isset( $data['entry_id'] ) ? sanitize_text_field( $data['entry_id'] ) : '';
		$title    = isset( $data['title'] ) ? sanitize_text_field( $data['title'] ) : '';
		$content  = isset( $data['content'] ) ? (string) $data['content'] : '';

		if ( '' === $entry_id || '' === $title || '' === $content ) {
			return new WP_Error(
				'unvoro_bad_payload',
				__( 'entry_id, title and content are required.', 'unvoro' ),
				array( 'status' => 400 )
			);
		}

		$settings = $this->settings();
		$existing = $this->find_existing( $data, $entry_id );

		// Status: explicit → default. On update, keep the current status unless told.
		$status = isset( $data['status'] ) && in_array( $data['status'], array( 'publish', 'draft' ), true )
			? $data['status']
			: ( $existing ? get_post_status( $existing ) : $settings['default_status'] );

		$postarr = array(
			'post_type'    => 'post',
			'post_title'   => $title,
			'post_content' => wp_slash( wp_kses_post( $content ) ),
			'post_status'  => $status,
			'post_author'  => $this->resolve_author( $data, $settings ),
		);

		if ( ! empty( $data['excerpt'] ) ) {
			$postarr['post_excerpt'] = sanitize_text_field( $data['excerpt'] );
		}
		if ( ! empty( $data['slug'] ) ) {
			$postarr['post_name'] = sanitize_title( $data['slug'] );
		}

		if ( $existing ) {
			$postarr['ID'] = $existing;
			$post_id       = wp_update_post( $postarr, true );
		} else {
			$post_id = wp_insert_post( $postarr, true );
		}

		if ( is_wp_error( $post_id ) ) {
			return new WP_Error( 'unvoro_save_failed', $post_id->get_error_message(), array( 'status' => 500 ) );
		}

		update_post_meta( $post_id, self::ENTRY_META, $entry_id );
		$this->assign_category( $post_id, $data, $settings );
		$this->maybe_set_featured_image( $post_id, $data );

		// SEO: store fields + JSON-LD; the SEO service decides head vs plugin fields.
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
	 * Merged settings bag with defaults.
	 *
	 * @return array
	 */
	private function settings() {
		return wp_parse_args(
			get_option( 'unvoro_settings', array() ),
			array( 'default_status' => 'publish', 'default_author' => 0, 'default_category' => 0, 'render_head' => 'auto' )
		);
	}

	/**
	 * Locate the post to update: explicit external id, else the entry-id marker.
	 *
	 * @param array  $data     Payload.
	 * @param string $entry_id Unvoro entry id.
	 * @return int|null Post ID or null to create.
	 */
	private function find_existing( $data, $entry_id ) {
		if ( ! empty( $data['external_post_id'] ) ) {
			$pid  = absint( $data['external_post_id'] );
			$post = $pid ? get_post( $pid ) : null;
			if ( $post && 'post' === $post->post_type ) {
				return $pid;
			}
		}

		$found = get_posts(
			array(
				'post_type'        => 'post',
				'post_status'      => 'any',
				'meta_key'         => self::ENTRY_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'       => $entry_id,          // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'posts_per_page'   => 1,
				'fields'           => 'ids',
				'suppress_filters' => false,
			)
		);
		return ! empty( $found ) ? (int) $found[0] : null;
	}

	/**
	 * Resolve the post author: payload id (if able to publish) → configured default
	 * → first administrator.
	 *
	 * @param array $data     Payload.
	 * @param array $settings Settings bag.
	 * @return int
	 */
	private function resolve_author( $data, $settings ) {
		$candidates = array();
		if ( ! empty( $data['author_id'] ) ) {
			$candidates[] = absint( $data['author_id'] );
		}
		if ( ! empty( $settings['default_author'] ) ) {
			$candidates[] = absint( $settings['default_author'] );
		}

		foreach ( $candidates as $uid ) {
			if ( $uid && user_can( $uid, 'publish_posts' ) ) {
				return $uid;
			}
		}

		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		return ! empty( $admins ) ? (int) $admins[0] : 0;
	}

	/**
	 * Assign the post category from the payload or the configured default.
	 *
	 * @param int   $post_id  Post.
	 * @param array $data     Payload.
	 * @param array $settings Settings bag.
	 */
	private function assign_category( $post_id, $data, $settings ) {
		$cat = 0;
		if ( ! empty( $data['category_id'] ) ) {
			$cat = absint( $data['category_id'] );
		} elseif ( ! empty( $settings['default_category'] ) ) {
			$cat = absint( $settings['default_category'] );
		}
		if ( $cat && term_exists( $cat, 'category' ) ) {
			wp_set_post_categories( $post_id, array( $cat ), false );
		}
	}

	/**
	 * Sideload a featured image from a URL — but only when the source changed, so
	 * re-publishing an existing post doesn't duplicate the attachment.
	 *
	 * @param int   $post_id Post.
	 * @param array $data    Payload.
	 */
	private function maybe_set_featured_image( $post_id, $data ) {
		if ( empty( $data['featured_image']['url'] ) ) {
			return;
		}
		$url = esc_url_raw( $data['featured_image']['url'] );
		if ( '' === $url ) {
			return;
		}

		$prev = get_post_meta( $post_id, self::FEATURED_SRC_META, true );
		if ( $prev === $url && has_post_thumbnail( $post_id ) ) {
			return; // Unchanged — nothing to do.
		}

		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$alt        = isset( $data['featured_image']['alt'] ) ? sanitize_text_field( $data['featured_image']['alt'] ) : '';
		$attachment = media_sideload_image( $url, $post_id, $alt, 'id' );
		if ( is_wp_error( $attachment ) ) {
			return; // Non-fatal: the post is already saved.
		}

		set_post_thumbnail( $post_id, $attachment );
		if ( '' !== $alt ) {
			update_post_meta( $attachment, '_wp_attachment_image_alt', $alt );
		}
		update_post_meta( $post_id, self::FEATURED_SRC_META, $url );
	}
}
