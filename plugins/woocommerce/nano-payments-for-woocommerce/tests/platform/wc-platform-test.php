<?php
// Drives the gateway inside a real WordPress + WooCommerce (run 2026-12-03 on WordPress 6.8.3, WooCommerce 10.3.5,
// sqlite-database-integration as the db drop-in). Each phase is its own PHP process, so "restart" is a real restart.
// Usage: NANO_WP_DIR=/path/to/wordpress php wc-platform-test.php activate|first|restart
// The node is a stub on pre_http_request; nothing leaves the machine. Test-only data: no key, no seed.
$phase = $argv[1] ?? '';
$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['REQUEST_URI'] = '/';
$wp_dir = rtrim( (string) getenv( 'NANO_WP_DIR' ), '/' );
if ( '' === $wp_dir || ! is_file( $wp_dir . '/wp-load.php' ) ) {
	fwrite( STDERR, "set NANO_WP_DIR to a WordPress directory with WooCommerce and this plugin in wp-content/plugins\n" );
	exit( 2 );
}
require $wp_dir . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

const PAY_TO = 'nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3';
const BURN   = 'nano_1111111111111111111111111111111111111111111111111111hifc8npp';
const HASH   = '991CF190094C00F0B68E2E5F75F6BEE95A2E0BD93CEAA4A6734DB9F19B728948';
const HASH2  = '0000000000000000000000000000000000000000000000000000000000000ABC';
define( 'STATE', $wp_dir . '/wp-content/nano-platform-test-state.json' );

$pass = 0; $fail = 0;
function check( string $name, bool $ok, string $detail = '' ): void {
	global $pass, $fail;
	if ( $ok ) { $pass++; echo "ok   $name\n"; } else { $fail++; echo "FAIL $name $detail\n"; }
}
class Redirected extends Exception {}
class Died extends Exception {}

if ( 'activate' === $phase ) {
	foreach ( array( 'woocommerce/woocommerce.php', 'nano-payments-for-woocommerce/nano-payments-for-woocommerce.php' ) as $p ) {
		$r = activate_plugin( $p );
		echo $p, ' -> ', is_wp_error( $r ) ? $r->get_error_message() : 'active', "\n";
	}
	update_option( 'woocommerce_currency', 'EUR' );
	update_option( 'woocommerce_price_num_decimals', '2' );
	update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
	update_option(
		'woocommerce_nano_settings',
		array(
			'enabled'  => 'yes',
			'title'    => 'Nano (XNO)',
			'pay_to'   => PAY_TO,
			'node_url' => 'http://localhost:7076',
			'rates'    => "EUR 0.8\nUSD 1",
		)
	);
	exit( 0 );
}

// ---- shared harness ----
// No mail: WooCommerce's email templates hit a LIMIT the SQLite drop-in rejects, and there is no MTA here.
add_filter( 'woocommerce_email_classes', static fn () => array() );
add_filter( 'pre_wp_mail', '__return_true' );
$GLOBALS['node_reads'] = 0;
$GLOBALS['node_reply'] = null; // array: hash => block_info
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( 'http://localhost:7076' !== $url ) {
			return new WP_Error( 'blocked', 'only the stub node' );
		}
		$GLOBALS['node_reads']++;
		$req  = json_decode( $args['body'], true );
		$body = $GLOBALS['node_reply'][ $req['hash'] ] ?? array( 'error' => 'Block not found' );
		return array( 'headers' => array(), 'body' => wp_json_encode( $body ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array() );
	},
	10,
	3
);
add_filter( 'wp_redirect', static function ( $loc ) { throw new Redirected( (string) $loc ); } );
add_filter( 'wp_die_handler', static fn () => static function ( $msg, $title = '', $args = array() ) { throw new Died( (string) ( $args['response'] ?? '' ) ); } );

function gateway(): WC_Gateway_Nano {
	return WC()->payment_gateways()->payment_gateways()['nano'];
}
function new_order(): WC_Order {
	$p = new WC_Product_Simple();
	$p->set_name( 'Course seat' );
	$p->set_regular_price( '12.50' );
	$p->save();
	$o = wc_create_order();
	$o->set_currency( 'EUR' );
	$o->add_product( $p, 1 );
	$o->set_payment_method( 'nano' );
	$o->calculate_totals( false );
	$o->save();
	return $o;
}
function block_for( WC_Order $o, array $change = array() ): array {
	$b = array(
		'block_account' => BURN,
		'amount'        => (string) $o->get_meta( '_nano_raw' ),
		'confirmed'     => 'true',
		'subtype'       => 'send',
		'contents'      => array( 'type' => 'state', 'link_as_account' => PAY_TO, 'representative' => (string) $o->get_meta( '_nano_representative' ) ),
	);
	foreach ( $change as $k => $v ) { $b[ $k ] = is_array( $v ) ? array_merge( $b[ $k ], $v ) : $v; }
	return $b;
}
function submit( WC_Order $o, string $hash, ?string $key = null ): string {
	$_POST = array(
		'order_id'   => (string) $o->get_id(),
		'key'        => $key ?? $o->get_order_key(),
		'block_hash' => $hash,
		'nano_nonce' => wp_create_nonce( 'nano_submit_' . $o->get_id() ),
	);
	wc_clear_notices();
	try {
		gateway()->handle_submission();
		return 'returned';
	} catch ( Redirected $e ) {
		$n = wc_get_notices();
		$all = array();
		foreach ( $n as $type => $list ) { foreach ( $list as $item ) { $all[] = $type . ':' . wp_strip_all_tags( $item['notice'] ); } }
		return implode( ' | ', $all );
	} catch ( Died $e ) {
		return 'died:' . $e->getMessage();
	}
}
function claim_row( string $hash ): ?array {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( "SELECT order_id, done FROM {$wpdb->prefix}nano_payment_claims WHERE block_hash = %s", $hash ), ARRAY_A );
}

// The meta key names come from the gateway class constants.
$rc   = new ReflectionClass( 'WC_Gateway_Nano' );
$KRAW = $rc->getConstant( 'META_RAW' );
$KREP = $rc->getConstant( 'META_REP' );
$KPAY = $rc->getConstant( 'META_PAY_TO' );

if ( 'first' === $phase ) {
	check( 'gateway registered and available for EUR', isset( WC()->payment_gateways()->payment_gateways()['nano'] ) && gateway()->is_available() );
	check( 'HPOS order storage on', \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() );

	$a = new_order();
	check( 'order total 12.50 EUR', '12.50' === wc_format_decimal( $a->get_total(), 2 ), $a->get_total() );
	$res = gateway()->process_payment( $a->get_id() );
	$a   = wc_get_order( $a->get_id() );
	check( 'process_payment succeeds and holds the order', 'success' === $res['result'] && $a->has_status( 'on-hold' ), $a->get_status() );
	// 12.50 EUR at 0.8 XNO per EUR = 10 XNO; 1 XNO = 10^30 raw, so 10^31 raw, derived here as a string.
	$expected_raw = '1' . str_repeat( '0', 31 );
	check( 'raw derived 10^31 and stored on the order', $expected_raw === (string) $a->get_meta( $KRAW ), (string) $a->get_meta( $KRAW ) );
	check( 'pay_to stored', PAY_TO === (string) $a->get_meta( $KPAY ) );
	$rep = \NanoPaymentsWC\Binding::representative( \NanoPaymentsWC\Binding::order_key( $a->get_id(), $a->get_order_key() ), PAY_TO, $expected_raw );
	check( 'binding representative stored and recomputed', $rep === (string) $a->get_meta( $KREP ) && \NanoPaymentsWC\Address::is_valid( $rep ) );

	// Wrong key never reaches the node.
	$GLOBALS['node_reply'] = array( HASH => block_for( $a ) );
	$out = submit( $a, HASH, 'wc_order_wrongkey' );
	check( 'wrong order key is refused with 403 and no node read', 'died:403' === $out && 0 === $GLOBALS['node_reads'], $out . ' reads=' . $GLOBALS['node_reads'] );

	// A block bound to another order (other representative) is refused.
	$GLOBALS['node_reply'] = array( HASH2 => block_for( $a, array( 'contents' => array( 'representative' => BURN ) ) ) );
	$out = submit( $a, HASH2 );
	$a   = wc_get_order( $a->get_id() );
	check( 'unbound block refused, order stays on hold', $a->has_status( 'on-hold' ) && str_contains( $out, 'error:' ), $out );

	// One short raw is refused.
	$GLOBALS['node_reply'] = array( HASH2 => block_for( $a, array( 'amount' => '9999999999999999999999999999999' ) ) );
	$out = submit( $a, HASH2 );
	$a   = wc_get_order( $a->get_id() );
	check( 'amount one raw short of 10 XNO refused', $a->has_status( 'on-hold' ) && str_contains( $out, 'error:' ), $out );

	// The bound confirmed send pays.
	$GLOBALS['node_reply'] = array( HASH => block_for( $a ) );
	$GLOBALS['node_reads'] = 0;
	$out = submit( $a, HASH );
	$a   = wc_get_order( $a->get_id() );
	check( 'bound confirmed send completes the order', $a->is_paid() && HASH === $a->get_transaction_id(), $out . ' status=' . $a->get_status() );
	$row = claim_row( HASH );
	check( 'claim row written and done', is_array( $row ) && (int) $row['order_id'] === $a->get_id() && 1 === (int) $row['done'], wp_json_encode( $row ) );
	check( 'one node read for the payment', 1 === $GLOBALS['node_reads'], (string) $GLOBALS['node_reads'] );

	// Same block again, same order: already paid, no node read, one payment note.
	$GLOBALS['node_reads'] = 0;
	$out = submit( $a, HASH );
	check( 'resubmit to the paid order: no node read', 0 === $GLOBALS['node_reads'] && str_contains( $out, 'already paid' ), $out );

	// Same block for a second order: refused before the node is read.
	$b = new_order();
	gateway()->process_payment( $b->get_id() );
	$b = wc_get_order( $b->get_id() );
	$GLOBALS['node_reply'] = array( HASH => block_for( $b ) );
	$GLOBALS['node_reads'] = 0;
	$out = submit( $b, HASH );
	$b   = wc_get_order( $b->get_id() );
	check( 'block that paid order A is refused for order B', $b->has_status( 'on-hold' ) && 0 === $GLOBALS['node_reads'] && str_contains( $out, 'error:' ), $out . ' reads=' . $GLOBALS['node_reads'] );
	file_put_contents( STATE, wp_json_encode( array( 'a' => $a->get_id(), 'b' => $b->get_id() ) ) );
}

if ( 'restart' === $phase ) {
	$st = json_decode( file_get_contents( STATE ), true );
	$a  = wc_get_order( $st['a'] );
	check( 'after restart: order A still paid with the block as transaction id', $a->is_paid() && HASH === $a->get_transaction_id() );
	$c = new_order();
	gateway()->process_payment( $c->get_id() );
	$c = wc_get_order( $c->get_id() );
	check( 'after restart: order C quote differs from A', (string) $c->get_meta( $KREP ) !== (string) $a->get_meta( $KREP ) );
	$GLOBALS['node_reply'] = array( HASH => block_for( $c ) );
	$GLOBALS['node_reads'] = 0;
	$out = submit( $c, HASH );
	$c   = wc_get_order( $c->get_id() );
	check( 'after restart: replay of the paid block refused for order C', $c->has_status( 'on-hold' ) && 0 === $GLOBALS['node_reads'] && str_contains( $out, 'error:' ), $out );
	$notes = wc_get_order_notes( array( 'order_id' => $a->get_id() ) );
	$n     = 0;
	foreach ( $notes as $note ) { if ( str_contains( $note->content, 'Nano payment verified' ) ) { $n++; } }
	check( 'order A has exactly one verified note', 1 === $n, (string) $n );
}

echo "PASS $pass FAIL $fail\n";
exit( $fail ? 1 : 0 );
