<?php
/**
 * Settings → Unvoro admin screen: shows the REST endpoint + API key to paste into
 * Unvoro, lets the admin regenerate/revoke the key, and stores publishing defaults.
 *
 * @package Unvoro
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin settings UI + key-management actions.
 */
class Unvoro_Admin {

	const CAP = 'manage_options';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_unvoro_regenerate_key', array( $this, 'handle_regenerate' ) );
		add_action( 'admin_post_unvoro_revoke_key', array( $this, 'handle_revoke' ) );
	}

	/**
	 * Add the screen under Settings.
	 */
	public function add_menu() {
		add_options_page(
			__( 'Unvoro', 'unvoro' ),
			__( 'Unvoro', 'unvoro' ),
			self::CAP,
			'unvoro',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Register the settings bag + its sanitizer.
	 */
	public function register_settings() {
		register_setting(
			'unvoro_settings_group',
			'unvoro_settings',
			array( 'sanitize_callback' => array( $this, 'sanitize_settings' ) )
		);
	}

	/**
	 * Whitelist + coerce the settings bag.
	 *
	 * @param array $input Raw form values.
	 * @return array
	 */
	public function sanitize_settings( $input ) {
		$out                     = array();
		$status                  = isset( $input['default_status'] ) ? sanitize_key( $input['default_status'] ) : 'publish';
		$out['default_status']   = in_array( $status, array( 'publish', 'draft' ), true ) ? $status : 'publish';
		$out['default_author']   = isset( $input['default_author'] ) ? absint( $input['default_author'] ) : 0;
		$out['default_category'] = isset( $input['default_category'] ) ? absint( $input['default_category'] ) : 0;
		$head                    = isset( $input['render_head'] ) ? sanitize_key( $input['render_head'] ) : 'auto';
		$out['render_head']      = in_array( $head, array( 'auto', 'on', 'off' ), true ) ? $head : 'auto';
		return $out;
	}

	/**
	 * Regenerate the API key (nonce + capability protected).
	 */
	public function handle_regenerate() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'unvoro' ) );
		}
		check_admin_referer( 'unvoro_key_action' );
		Unvoro_Auth::generate_key();
		$this->redirect_back( 'regenerated' );
	}

	/**
	 * Revoke the API key (nonce + capability protected).
	 */
	public function handle_revoke() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'unvoro' ) );
		}
		check_admin_referer( 'unvoro_key_action' );
		Unvoro_Auth::revoke_key();
		$this->redirect_back( 'revoked' );
	}

	/**
	 * Redirect back to the settings screen with a status flag.
	 *
	 * @param string $status Notice slug.
	 */
	private function redirect_back( $status ) {
		wp_safe_redirect( add_query_arg( array( 'page' => 'unvoro', 'unvoro_notice' => $status ), admin_url( 'options-general.php' ) ) );
		exit;
	}

	/**
	 * Render the settings screen.
	 */
	public function render_page() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}

		$key      = Unvoro_Auth::get_key();
		$endpoint = rest_url( UNVORO_REST_NAMESPACE . '/publish' );
		$settings = wp_parse_args(
			get_option( 'unvoro_settings', array() ),
			array( 'default_status' => 'publish', 'default_author' => 0, 'default_category' => 0, 'render_head' => 'auto' )
		);
		$notice = isset( $_GET['unvoro_notice'] ) ? sanitize_key( wp_unslash( $_GET['unvoro_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Unvoro', 'unvoro' ); ?></h1>

			<?php if ( 'regenerated' === $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'A new API key was generated. Update it in Unvoro.', 'unvoro' ); ?></p></div>
			<?php elseif ( 'revoked' === $notice ) : ?>
				<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'The API key was revoked. This site is now disconnected from Unvoro.', 'unvoro' ); ?></p></div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Connect this site to Unvoro', 'unvoro' ); ?></h2>
			<p><?php esc_html_e( 'In Unvoro, add a WordPress site with the endpoint and API key below.', 'unvoro' ); ?></p>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="unvoro-endpoint"><?php esc_html_e( 'REST endpoint', 'unvoro' ); ?></label></th>
					<td>
						<input type="text" id="unvoro-endpoint" class="regular-text code" readonly value="<?php echo esc_attr( $endpoint ); ?>" onfocus="this.select();" style="width:32rem;max-width:100%;" />
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="unvoro-key"><?php esc_html_e( 'API key', 'unvoro' ); ?></label></th>
					<td>
						<?php if ( '' === $key ) : ?>
							<p><em><?php esc_html_e( 'No key yet — generate one below.', 'unvoro' ); ?></em></p>
						<?php else : ?>
							<input type="text" id="unvoro-key" class="regular-text code" readonly value="<?php echo esc_attr( $key ); ?>" onfocus="this.select();" style="width:32rem;max-width:100%;" />
							<p class="description"><?php esc_html_e( 'Treat this like a password. Anyone with it can publish posts to this site.', 'unvoro' ); ?></p>
						<?php endif; ?>

						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
							<?php wp_nonce_field( 'unvoro_key_action' ); ?>
							<input type="hidden" name="action" value="unvoro_regenerate_key" />
							<?php submit_button( '' === $key ? __( 'Generate API key', 'unvoro' ) : __( 'Regenerate key', 'unvoro' ), 'secondary', 'submit', false ); ?>
						</form>

						<?php if ( '' !== $key ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;" onsubmit="return confirm('<?php echo esc_js( __( 'Revoke the key and disconnect this site from Unvoro?', 'unvoro' ) ); ?>');">
								<?php wp_nonce_field( 'unvoro_key_action' ); ?>
								<input type="hidden" name="action" value="unvoro_revoke_key" />
								<?php submit_button( __( 'Revoke key', 'unvoro' ), 'delete', 'submit', false ); ?>
							</form>
						<?php endif; ?>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Publishing defaults', 'unvoro' ); ?></h2>
			<form method="post" action="options.php">
				<?php settings_fields( 'unvoro_settings_group' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Default status', 'unvoro' ); ?></th>
						<td>
							<select name="unvoro_settings[default_status]">
								<option value="publish" <?php selected( $settings['default_status'], 'publish' ); ?>><?php esc_html_e( 'Publish (live)', 'unvoro' ); ?></option>
								<option value="draft" <?php selected( $settings['default_status'], 'draft' ); ?>><?php esc_html_e( 'Draft (review first)', 'unvoro' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Used when Unvoro does not specify a status for a post.', 'unvoro' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Default author', 'unvoro' ); ?></th>
						<td>
							<?php
							wp_dropdown_users(
								array(
									'name'             => 'unvoro_settings[default_author]',
									'selected'         => $settings['default_author'],
									'show_option_none' => __( 'First administrator', 'unvoro' ),
									'option_none_value' => 0,
									'who'              => 'authors',
								)
							);
							?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Default category', 'unvoro' ); ?></th>
						<td>
							<?php
							wp_dropdown_categories(
								array(
									'name'             => 'unvoro_settings[default_category]',
									'selected'         => $settings['default_category'],
									'show_option_none' => __( 'Uncategorized', 'unvoro' ),
									'option_none_value' => 0,
									'hide_empty'       => 0,
									'hierarchical'     => 1,
								)
							);
							?>
							<p class="description"><?php esc_html_e( 'Used when Unvoro does not specify a category.', 'unvoro' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'SEO tags in <head>', 'unvoro' ); ?></th>
						<td>
							<select name="unvoro_settings[render_head]">
								<option value="auto" <?php selected( $settings['render_head'], 'auto' ); ?>><?php esc_html_e( 'Auto — only when no SEO plugin is active', 'unvoro' ); ?></option>
								<option value="on" <?php selected( $settings['render_head'], 'on' ); ?>><?php esc_html_e( 'Always render', 'unvoro' ); ?></option>
								<option value="off" <?php selected( $settings['render_head'], 'off' ); ?>><?php esc_html_e( 'Never render', 'unvoro' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'With Yoast, Rank Math or SEOPress active, Unvoro writes into their fields instead — leave this on Auto to avoid duplicate tags.', 'unvoro' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
