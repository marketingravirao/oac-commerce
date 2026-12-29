<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

final class Admin {
	private const PAGES = array(
		'oac-dashboard' => 'Overview',
		'oac-courses'   => 'Courses',
		'oac-settings'  => 'Settings',
		'oac-students'  => 'Students',
		'oac-enquiries' => 'Enquiries',
		'oac-sessions'  => 'Live Sessions',
		'oac-diagnostics' => 'Diagnostics',
	);
	private static $screens = array();

	private static function legacy(): bool {
		return ( defined( 'OAC_COMMERCE_LEGACY_ADMIN' ) && OAC_COMMERCE_LEGACY_ADMIN )
			|| ! is_file( dirname( PLUGIN_FILE ) . '/build/index.asset.php' )
			|| ! is_file( dirname( PLUGIN_FILE ) . '/build/index.js' )
			|| ! is_file( dirname( PLUGIN_FILE ) . '/build/index.css' );
	}

	public static function register(): void {
		if ( self::legacy() ) {
			Settings::register();
			return;
		}
		self::redirect();
		$callback = array( self::class, 'render' );
		add_menu_page( 'OAC Commerce', 'OAC Commerce', 'manage_options', 'oac-dashboard', $callback, 'dashicons-welcome-learn-more' );
		foreach ( self::PAGES as $slug => $label ) {
			$hook = add_submenu_page( 'oac-dashboard', 'OAC Commerce - ' . $label, $label, 'manage_options', $slug, $callback );
			if ( $hook ) {
				self::$screens[ $hook ] = $slug;
			}
		}
	}

	public static function redirect(): void {
		global $pagenow;
		if ( self::legacy() || 'options-general.php' !== $pagenow || 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' )
			|| ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$old = $_GET['page'] ?? '';
		$links = array( 'oac-commerce' => 'oac-settings', 'oac-courses' => 'oac-courses' );
		if ( is_string( $old ) && isset( $links[ $old ] ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . $links[ $old ] ) );
			exit;
		}
	}

	public static function enqueue( $hook ): void {
		if ( ! isset( self::$screens[ $hook ] ) || ! current_user_can( 'manage_options' ) || ! Config::active() ) {
			return;
		}
		$meta = require dirname( PLUGIN_FILE ) . '/build/index.asset.php';
		$url = plugin_dir_url( PLUGIN_FILE ) . 'build/';
		wp_enqueue_style( 'oac-admin', $url . 'index.css', array( 'wp-components' ), $meta['version'] );
		wp_enqueue_script( 'oac-admin', $url . 'index.js', $meta['dependencies'], $meta['version'], true );
		wp_set_script_translations( 'oac-admin', 'oac-commerce' );
		wp_add_inline_script( 'oac-admin', 'window.oacAdmin=' . wp_json_encode( array(
			'page' => self::$screens[ $hook ],
			'nonce' => wp_create_nonce( 'wp_rest' ),
			'base' => admin_url( 'admin.php?page=oac-' ),
		) ) . ';', 'before' );
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Access denied.', '', array( 'response' => 403 ) );
		}
		if ( ! Config::active() ) {
			echo '<p>OAC Commerce requires HTTPS on the WordPress address of this site (production or staging environment).</p>';
			return;
		}
		echo '<div class="wrap" id="oac-admin"><p>Loading OAC Commerce&hellip;</p></div>';
	}
}
