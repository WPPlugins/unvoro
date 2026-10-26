<?php
/**
 * Fired when the plugin is deleted from the WordPress admin. Removes the plugin's
 * options and all post meta it created, leaving no orphaned data behind.
 *
 * @package Unvoro
 */

// Only run from WordPress' uninstall flow.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Options.
delete_option( 'unvoro_api_key' );
delete_option( 'unvoro_settings' );
delete_option( 'unvoro_redirects' );
delete_option( 'unvoro_head_fixes' );
delete_option( 'unvoro_indexnow_key' );

// Post meta created by the plugin.
$unvoro_meta_keys = array(
	'_unvoro_entry_id',
	'_unvoro_featured_src',
	'_unvoro_seo_jsonld',
	'_unvoro_schema_jsonld',
	'_unvoro_seo_title',
	'_unvoro_seo_metadesc',
	'_unvoro_seo_canonical',
	'_unvoro_seo_og_title',
	'_unvoro_seo_og_description',
	'_unvoro_seo_og_type',
	'_unvoro_seo_twitter_card',
	'_unvoro_seo_twitter_title',
	'_unvoro_seo_twitter_description',
	'_unvoro_seo_focus_keyword',
);

foreach ( $unvoro_meta_keys as $unvoro_meta_key ) {
	delete_post_meta_by_key( $unvoro_meta_key );
}
