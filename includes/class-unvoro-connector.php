<?php
/**
 * Plugin orchestrator: wires the sub-components together. Each component
 * registers its own hooks in its constructor; this class just instantiates them
 * in the right order and exposes shared instances.
 *
 * @package Unvoro
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main plugin bootstrap (singleton).
 */
final class Unvoro_Connector {

	/** @var Unvoro_Connector|null */
	private static $instance = null;

	/** @var Unvoro_Seo */
	public $seo;

	/** @var Unvoro_Publisher */
	public $publisher;

	/** @var Unvoro_Rest */
	public $rest;

	/** @var Unvoro_Admin */
	public $admin;

	/** @var Unvoro_Fixes */
	public $fixes;

	/** @var Unvoro_Landing */
	public $landing;

	/**
	 * Singleton accessor.
	 *
	 * @return Unvoro_Connector
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Instantiate components. SEO first (publisher depends on it), then REST/admin.
	 */
	private function __construct() {
		$this->seo       = new Unvoro_Seo();
		$this->publisher = new Unvoro_Publisher( $this->seo );
		$this->rest      = new Unvoro_Rest( $this->publisher );
		$this->fixes     = new Unvoro_Fixes();
		new Unvoro_Recommendations();
		$this->landing   = new Unvoro_Landing( $this->seo );
		new Unvoro_Theme_Styles();

		if ( is_admin() ) {
			$this->admin = new Unvoro_Admin();
		}
	}
}
