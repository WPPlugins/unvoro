<?php
/** Exact, idempotent new-content operations for the v4.1 workflow. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
class Unvoro_Recommendations {
	const RECEIPT_META = '_unvoro_recommendation_receipt';
    public static function atomic_storage_available() {
        global $wpdb;
        $engines = $wpdb->get_col( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s, %s)', $wpdb->posts, $wpdb->postmeta, $wpdb->term_relationships ) );
        return count( $engines ) === 3 && count( array_filter( $engines, static function( $engine ) { return strtoupper( $engine ) === 'INNODB'; } ) ) === 3;
    }
    public static function capabilities() {
        return array_merge( array( 'recommendation:inventory:v1' ), self::atomic_storage_available() ? array( 'recommendation:content:v1', 'recommendation:atomic_storage:v1' ) : array() );
    }

	public function __construct() { add_action( 'rest_api_init', array( $this, 'routes' ) ); }
	public function routes() {
		foreach ( array( 'inventory' => 'GET', 'plan' => 'POST', 'apply' => 'POST', 'snapshot' => 'POST', 'receipt' => 'POST', 'rollback' => 'POST' ) as $name => $method ) {
			register_rest_route( UNVORO_REST_NAMESPACE, '/recommendation/' . $name, array( 'methods' => $method, 'permission_callback' => array( 'Unvoro_Auth', 'verify_request' ), 'callback' => array( $this, $name ) ) );
		}
	}
	public function inventory() {
		$types = array_values( array_diff( get_post_types( array( 'public' => true ), 'names' ), array( 'attachment' ) ) );
        $query = new WP_Query( array( 'post_type' => $types, 'post_status' => array( 'publish', 'draft', 'pending', 'future', 'private' ), 'posts_per_page' => 501, 'orderby' => 'ID', 'order' => 'ASC' ) );
		$items = array();
		foreach ( array_slice( $query->posts, 0, 500 ) as $post ) {
			$items[] = array( 'id' => $post->ID, 'url' => get_permalink( $post ), 'title' => $post->post_title, 'status' => $post->post_status, 'type' => $post->post_type, 'modified_at' => $post->post_modified_gmt, 'editor' => get_post_meta( $post->ID, '_elementor_edit_mode', true ) ? 'elementor' : 'wordpress', 'content_complete' => strlen( wp_strip_all_tags( $post->post_content ) ) <= 10000, 'excerpt' => substr( wp_strip_all_tags( $post->post_content ), 0, 10000 ) );
		}
		return array( 'items' => $items, 'complete' => $query->found_posts <= 500, 'operation_version' => '1', 'blog_permalink' => get_option( 'permalink_structure' ) );
	}
	private function fail( $message, $status = 409 ) { return new WP_Error( 'unvoro_recommendation_conflict', $message, array( 'status' => $status ) ); }
	private function target( $data ) {
		$type = isset( $data['post_type'] ) ? $data['post_type'] : '';
		$slug = isset( $data['slug'] ) ? $data['slug'] : '';
		if ( ! in_array( $type, array( 'post', 'page' ), true ) || ! is_string( $slug ) || ! preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug ) ) { return $this->fail( 'Unsupported type or slug.', 400 ); }
		$pattern = 'page' === $type ? '/%postname%/' : get_option( 'permalink_structure' );
		if ( ! preg_match( '#^/[a-zA-Z0-9/_-]*%postname%/?$#', $pattern ) ) { return $this->fail( 'This permalink structure requires a manual publication plan.', 422 ); }
		$url = home_url( str_replace( '%postname%', $slug, $pattern ) );
		$existing = get_posts( array( 'post_type' => $type, 'post_status' => 'any', 'name' => $slug, 'posts_per_page' => 1 ) );
		if ( ! empty( $existing ) || url_to_postid( $url ) ) { return $this->fail( 'The approved address is already owned by existing content.' ); }
		return array( 'url' => $url, 'slug' => $slug, 'post_type' => $type );
	}
	public function plan( $request ) {
		$target = $this->target( $request->get_json_params() );
		if ( is_wp_error( $target ) ) { return $target; }
		return array_merge( $target, array( 'before_hash' => 'empty', 'before_value' => null, 'writer' => 'wordpress:new_content:v1', 'operation_version' => '1', 'rollback' => 'unpublish_if_owned' ) );
	}
	private function value( $post ) {
        $meta = get_post_meta( $post->ID );
        foreach ( array_keys( $meta ) as $key ) { if ( 0 === strpos( $key, '_unvoro_recommendation_' ) || '_edit_lock' === $key || '_edit_last' === $key ) { unset( $meta[$key] ); } }
        ksort( $meta );
        $terms = wp_get_object_terms( $post->ID, get_object_taxonomies( $post->post_type ), array( 'fields' => 'ids', 'orderby' => 'term_id' ) );
        if ( is_wp_error( $terms ) ) { throw new RuntimeException( 'Cannot snapshot taxonomy ownership safely.' ); }
        sort( $terms );
		return wp_json_encode( array( 'content' => $post->post_content, 'excerpt' => $post->post_excerpt, 'slug' => $post->post_name, 'status' => $post->post_status, 'title' => $post->post_title, 'type' => $post->post_type, 'meta' => $meta, 'terms' => $terms, 'modified_gmt' => $post->post_modified_gmt ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
	public function snapshot( $request ) {
		$id = absint( $request->get_param( 'post_id' ) ); $post = get_post( $id );
		if ( ! $post || ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) { return $this->fail( 'Post not found.', 404 ); }
		$value = $this->value( $post );
		return array( 'post_id' => $id, 'url' => get_permalink( $post ), 'value' => $value, 'hash' => hash( 'sha256', $value ), 'status' => $post->post_status );
	}
    public function receipt( $request ) {
        $entry = (string) $request->get_param( 'entry_id' );
        if ( ! preg_match( '/^[a-zA-Z0-9-]{1,120}$/', $entry ) ) { return $this->fail( 'Invalid receipt identity.', 400 ); }
        $posts = get_posts( array( 'post_type' => array( 'post', 'page' ), 'post_status' => 'any', 'meta_key' => self::RECEIPT_META, 'meta_value' => $entry, 'posts_per_page' => 2 ) );
        if ( count( $posts ) !== 1 ) { return $this->fail( 'No unique owned publication receipt was found.', 404 ); }
        $post = $posts[0]; $hash = hash( 'sha256', $this->value( $post ) );
        if ( ! hash_equals( (string) get_post_meta( $post->ID, '_unvoro_recommendation_applied', true ), $hash ) ) { return $this->fail( 'Owned publication changed; manual recovery is required.' ); }
        return array( 'post_id' => $post->ID, 'url' => get_permalink( $post ), 'hash' => $hash, 'payload_hash' => get_post_meta( $post->ID, '_unvoro_recommendation_hash', true ), 'status' => $post->post_status );
    }

	public function apply( $request ) {
		global $wpdb;
		$data = $request->get_json_params();
        if ( ! self::atomic_storage_available() ) { return $this->fail( 'Transactional storage is required for exact publication.', 422 ); }
		if ( empty( $data['entry_id'] ) || empty( $data['value'] ) || empty( $data['payload_hash'] ) || 'empty' !== ( $data['expected_hash'] ?? '' ) || ! hash_equals( hash( 'sha256', $data['value'] ), $data['payload_hash'] ) ) { return $this->fail( 'Invalid exact payload.', 400 ); }
		$entry = sanitize_text_field( $data['entry_id'] );
		$lock = 'unvoro_rec_' . substr( hash( 'sha256', (string) ( $data['target_url'] ?? '' ) ), 0, 40 );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) { return $this->fail( 'Another publication owns this lock.' ); }
        $wpdb->query( 'START TRANSACTION' );
		try {
			$owned = get_posts( array( 'post_type' => array( 'post', 'page' ), 'post_status' => 'any', 'meta_key' => self::RECEIPT_META, 'meta_value' => $entry, 'posts_per_page' => 1 ) );
			if ( $owned ) {
				$post = $owned[0]; $receipt = get_post_meta( $post->ID, '_unvoro_recommendation_hash', true );
				if ( ! hash_equals( $receipt, $data['payload_hash'] ) ) { return $this->fail( 'This identity already published another payload.' ); }
				$value = $this->value( $post );
				if ( ! hash_equals( (string) get_post_meta( $post->ID, '_unvoro_recommendation_applied', true ), hash( 'sha256', $value ) ) ) { return $this->fail( 'The published content has changed.' ); }
				return array( 'post_id' => $post->ID, 'url' => get_permalink( $post ), 'hash' => hash( 'sha256', $value ), 'value' => $value, 'reused' => true );
			}
			$body = json_decode( $data['value'], true );
			if ( ! is_array( $body ) || count( array_diff( array_keys( $body ), array( 'title', 'html', 'excerpt', 'slug', 'post_type', 'meta_title', 'meta_description' ) ) ) || empty( $body['title'] ) || empty( $body['html'] ) ) { return $this->fail( 'Invalid content bundle.', 400 ); }
            $wpdb->get_results( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s FOR UPDATE", $body['slug'] ?? '' ) );
            $wpdb->get_results( "SELECT option_id FROM {$wpdb->options} WHERE option_name IN ('permalink_structure', 'home', 'siteurl') FOR UPDATE" );
            wp_cache_delete( 'alloptions', 'options' );
            foreach ( array( 'permalink_structure', 'home', 'siteurl' ) as $option ) { wp_cache_delete( $option, 'options' ); }
			$target = $this->target( $body ); if ( is_wp_error( $target ) ) { return $target; }
			if ( $target['url'] !== ( $data['target_url'] ?? '' ) ) { return $this->fail( 'The target address changed.' ); }
            if ( sanitize_text_field( $body['title'] ) !== $body['title'] || wp_kses_post( $body['html'] ) !== $body['html'] ) { return $this->fail( 'The approved content requires sanitization; revise and approve it again.', 422 ); }
			$id = wp_insert_post( array( 'post_title' => sanitize_text_field( $body['title'] ), 'post_content' => wp_kses_post( $body['html'] ), 'post_excerpt' => sanitize_text_field( $body['excerpt'] ?? '' ), 'post_name' => $target['slug'], 'post_type' => $target['post_type'], 'post_status' => 'draft', 'meta_input' => array( self::RECEIPT_META => $entry, '_unvoro_recommendation_hash' => $data['payload_hash'] ) ), true );
			if ( is_wp_error( $id ) ) { return $id; }
            if ( get_post_field( 'post_name', $id ) !== $target['slug'] ) { wp_delete_post( $id, true ); return $this->fail( 'A concurrent publication took the approved address.' ); }
			Unvoro_Connector::instance()->seo->apply( $id, array( 'meta_title' => $body['meta_title'] ?? $body['title'], 'meta_description' => $body['meta_description'] ?? '' ) );
			$published = wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ), true );
            if ( is_wp_error( $published ) ) { return $published; }
            if ( get_permalink( $id ) !== $target['url'] ) { wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) ); return $this->fail( 'The live permalink differs from the approved address; the owned post was left unpublished.' ); }
			$post = get_post( $id ); $value = $this->value( $post ); $hash = hash( 'sha256', $value );
			update_post_meta( $id, '_unvoro_recommendation_applied', $hash );
            $wpdb->query( 'COMMIT' );
			return array( 'post_id' => $id, 'url' => get_permalink( $post ), 'hash' => $hash, 'value' => $value, 'reused' => false );
		} finally { $wpdb->query( 'ROLLBACK' ); if ( isset( $id ) ) { clean_post_cache( $id ); } $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); }
	}
	public function rollback( $request ) {
		global $wpdb;
		$id = absint( $request->get_param( 'post_id' ) );
        if ( ! self::atomic_storage_available() ) { return $this->fail( 'Transactional storage is required for exact restoration.', 422 ); }
		$lock = 'unvoro_rec_rollback_' . $id;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) { return $this->fail( 'Content is locked.' ); }
        $wpdb->query( 'START TRANSACTION' );
		try {
            $wpdb->get_results( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $id ) );
            $wpdb->get_results( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d FOR UPDATE", $id ) );
            $wpdb->get_results( $wpdb->prepare( "SELECT object_id FROM {$wpdb->term_relationships} WHERE object_id = %d FOR UPDATE", $id ) );
            clean_post_cache( $id );
			$post = get_post( $id );
			if ( ! $post || get_post_meta( $id, self::RECEIPT_META, true ) !== $request->get_param( 'entry_id' ) || ! hash_equals( hash( 'sha256', $this->value( $post ) ), (string) $request->get_param( 'expected_hash' ) ) ) { return $this->fail( 'Concurrent edit prevents restoration.' ); }
			$result = wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ), true );
			if ( is_wp_error( $result ) ) { return $result; }
			$wpdb->query( 'COMMIT' );
            return array( 'status' => get_post_status( $id ), 'post_id' => $id );
		} finally { $wpdb->query( 'ROLLBACK' ); clean_post_cache( $id ); $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); }
	}
}
