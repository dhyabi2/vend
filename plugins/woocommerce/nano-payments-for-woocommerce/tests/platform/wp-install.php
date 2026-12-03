<?php
// Install WordPress into the database named by wp-config.php (for the platform test).
// Usage: NANO_WP_DIR=/path/to/wordpress php wp-install.php
define( 'WP_INSTALLING', true );
$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['REQUEST_URI'] = '/';
$wp_dir = rtrim( (string) getenv( 'NANO_WP_DIR' ), '/' );
if ( '' === $wp_dir || ! is_file( $wp_dir . '/wp-load.php' ) ) {
	fwrite( STDERR, "set NANO_WP_DIR to a WordPress directory\n" );
	exit( 2 );
}
require $wp_dir . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
if ( ! is_blog_installed() ) {
	$r = wp_install( 'nano-platform-test', 'admin', 'admin@example.invalid', false, '', wp_generate_password( 24 ) );
	echo 'installed user ', $r['user_id'], "\n";
}
echo 'wp ', get_bloginfo( 'version' ), ' db ', $GLOBALS['wpdb']->db_server_info(), "\n";
