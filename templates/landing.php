<?php
/** Standalone shell used exclusively for explicitly opted-in, owned pages. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
if ( ! function_exists( 'unvoro_standalone_menu' ) ) {
	/** The first of the given theme menu locations that has a menu assigned, or ''. */
	function unvoro_standalone_menu( $candidates ) {
		$locations = get_nav_menu_locations();
		foreach ( $candidates as $location ) {
			if ( ! empty( $locations[ $location ] ) ) { return $location; }
		}
		return '';
	}
}
while ( have_posts() ) : the_post();
	$brand = get_post_meta( get_the_ID(), Unvoro_Native_Lead::BRAND_META, true );
	if ( ! $brand ) { $brand = get_bloginfo( 'name' ); }
	$identity = Unvoro_Native_Lead::identity( get_post_meta( get_the_ID(), Unvoro_Native_Lead::IDENTITY_META, true ) );
	$brand_home = ! empty( $identity['homeUrl'] ) ? $identity['homeUrl'] : home_url( '/' );
	$content = apply_filters( 'the_content', get_the_content() );
	// A renderer may supply the hero headline. Preserve it; never add a second
	// page title. Extra H1s are section headings, so demote them consistently.
	$count = 0;
	$content = preg_replace_callback( '#<h1\b([^>]*)>(.*?)</h1\s*>#is', static function ( $match ) use ( &$count ) {
		$count++;
		return 1 === $count ? $match[0] : '<h2' . $match[1] . '>' . $match[2] . '</h2>';
	}, $content );
	// The content renderer leaves the H1 to its host. Put it in the hero's
	// copy column when present, keeping the eyebrow above and summary below.
	if ( 0 === $count ) {
		$headline = '<h1>' . esc_html( get_the_title() ) . '</h1>';
		$injected = 0;
		$content = preg_replace_callback(
			'#(<div\b[^>]*class=["\'][^"\']*\bunvoro-lp__hero-copy\b[^"\']*["\'][^>]*>)(.*?)(<p\b[^>]*class=["\'][^"\']*\bunvoro-lp__summary\b[^"\']*["\'][^>]*>)#is',
			static function ( $match ) use ( $headline ) { return $match[1] . $match[2] . $headline . $match[3]; },
			$content, 1, $injected
		);
		if ( $injected ) { $count = 1; }
	}
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width,initial-scale=1">
<?php if ( ! current_theme_supports( 'title-tag' ) ) : ?><title><?php echo esc_html( wp_get_document_title() ); ?></title><?php endif; ?>
<?php wp_head(); ?>
<?php if ( ! empty( $identity['fontStylesheetUrl'] ) ) : ?><link rel="stylesheet" href="<?php echo esc_url( $identity['fontStylesheetUrl'] ); ?>"><?php endif; ?>
<style id="unvoro-standalone-layout">
/* Structure only. Colours, type scale, buttons and the form come from the page's brand stylesheet. */
body.unvoro-standalone{margin:0;background:var(--ulp-background,#fff);color:var(--ulp-text,#17212b);font-family:var(--ulp-body-font,system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif);line-height:var(--ulp-line-height,1.6)}
.unvoro-standalone *{box-sizing:border-box}
.unvoro-site-header,.unvoro-page-title,.unvoro-site-footer{width:100%;max-width:var(--ulp-container,1100px);margin-inline:auto;padding:20px clamp(16px,3vw,32px)}
.unvoro-site-header{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;border-bottom:1px solid var(--ulp-border,#e5e7eb);gap:12px 24px}
.unvoro-site-header a{color:inherit;text-decoration:none}
.unvoro-site-header .unvoro-brand{display:inline-flex;align-items:center;gap:10px;font-family:var(--ulp-heading-font,inherit);font-weight:var(--ulp-heading-weight,700);font-size:1.15rem}
.unvoro-brand img{display:block;height:var(--ulp-logo-height,36px);width:auto;max-width:200px;object-fit:contain}
.unvoro-site-nav ul{display:flex;flex-wrap:wrap;gap:8px 20px;list-style:none;margin:0;padding:0;font-size:.95rem}
.unvoro-site-nav .sub-menu,.unvoro-site-nav .children{display:none}
.unvoro-site-header .unvoro-header-contact{font-weight:600}
.unvoro-page-title h1{margin:24px 0}
.unvoro-standalone .unvoro-lp{margin-block:32px}
.unvoro-site-footer{display:flex;flex-wrap:wrap;justify-content:space-between;gap:12px 24px;font-size:.85rem;color:var(--ulp-muted,#64748b);border-top:1px solid var(--ulp-border,#e5e7eb);margin-top:48px}
.unvoro-site-footer ul{display:flex;flex-wrap:wrap;gap:8px 16px;list-style:none;margin:0;padding:0}.unvoro-site-footer a{color:inherit}
@media(max-width:600px){.unvoro-site-nav{display:none}.unvoro-standalone .unvoro-lp__hero,.unvoro-standalone .unvoro-lp__cards{grid-template-columns:minmax(0,1fr)}}
</style>
</head>
<body class="unvoro-standalone">
<?php wp_body_open(); ?>
<header class="unvoro-site-header"><a class="unvoro-brand" href="<?php echo esc_url( $brand_home ); ?>"><?php if ( ! empty( $identity['logoUrl'] ) ) : ?><img src="<?php echo esc_url( $identity['logoUrl'] ); ?>" alt="<?php echo esc_attr( $identity['logoAlt'] ?: $brand ); ?>"><?php else : ?><?php echo esc_html( $brand ); ?><?php endif; ?></a>
<?php $primary_menu = unvoro_standalone_menu( array( 'primary', 'main', 'header', 'menu-1', 'top' ) ); if ( $primary_menu ) : ?><nav class="unvoro-site-nav" aria-label="<?php esc_attr_e( 'Main', 'unvoro' ); ?>"><?php wp_nav_menu( array( 'theme_location' => $primary_menu, 'container' => false, 'depth' => 1, 'fallback_cb' => false ) ); ?></nav><?php endif; ?>
<?php if ( false !== strpos( $content, 'id="unvoro-lp-form"' ) ) : ?><a class="unvoro-header-contact" href="#unvoro-lp-form"><?php esc_html_e( 'Contact', 'unvoro' ); ?></a><?php endif; ?></header>
<main id="main-content">
<?php if ( 0 === $count ) : ?><div class="unvoro-page-title"><h1><?php the_title(); ?></h1></div><?php endif; ?>
<?php echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Stored content passed through WordPress content filters. ?>
</main>
<footer class="unvoro-site-footer"><span>&copy; <?php echo esc_html( wp_date( 'Y' ) . ' ' . $brand ); ?></span><?php $footer_menu = unvoro_standalone_menu( array( 'footer', 'footer-menu', 'menu-2', 'secondary', 'legal' ) ); if ( $footer_menu ) : ?><nav aria-label="<?php esc_attr_e( 'Footer', 'unvoro' ); ?>"><?php wp_nav_menu( array( 'theme_location' => $footer_menu, 'container' => false, 'depth' => 1, 'fallback_cb' => false ) ); ?></nav><?php endif; ?></footer>
<?php wp_footer(); ?>
</body>
</html>
<?php endwhile; ?>
