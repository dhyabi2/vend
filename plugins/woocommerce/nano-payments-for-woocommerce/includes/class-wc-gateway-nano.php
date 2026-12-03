<?php
/**
 * The Nano (XNO) payment gateway.
 *
 * @package NanoPaymentsWC
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

use NanoPaymentsWC\Address;
use NanoPaymentsWC\Binding;
use NanoPaymentsWC\Settlement;
use NanoPaymentsWC\Verifier;

/**
 * Off-site in the BACS shape: the order goes on hold with payment instructions, the buyer sends XNO from their own
 * wallet and submits the send block's hash, and the store completes the order only after reading that block from
 * the node it configured. The plugin holds no key and sends nothing.
 */
class WC_Gateway_Nano extends WC_Payment_Gateway {
	/** Order meta keys of the quote fixed at checkout. */
	private const META_PAY_TO = '_nano_pay_to';
	private const META_RAW    = '_nano_raw';
	private const META_REP    = '_nano_representative';

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = 'nano';
		$this->has_fields         = false;
		$this->method_title       = __( 'Nano (XNO)', 'nano-payments-for-woocommerce' );
		$this->method_description = __( 'Buyers pay in XNO from their own wallet. Each payment is read from the Nano node set below and must be confirmed, to your account, of the full amount and bound to its order. A block pays one order only.', 'nano-payments-for-woocommerce' );
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'thankyou_page' ) );
		add_action( 'woocommerce_view_order', array( $this, 'view_order_page' ), 5 );
		add_action( 'woocommerce_email_before_order_table', array( $this, 'email_instructions' ), 10, 3 );
		add_action( 'woocommerce_api_wc_gateway_nano', array( $this, 'handle_submission' ) );
	}

	/**
	 * Settings.
	 *
	 * @return void
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'     => array(
				'title'   => __( 'Enable/Disable', 'nano-payments-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable Nano (XNO) payments', 'nano-payments-for-woocommerce' ),
				'default' => 'no',
			),
			'title'       => array(
				'title'   => __( 'Title', 'nano-payments-for-woocommerce' ),
				'type'    => 'safe_text',
				'default' => __( 'Nano (XNO)', 'nano-payments-for-woocommerce' ),
			),
			'description' => array(
				'title'   => __( 'Description', 'nano-payments-for-woocommerce' ),
				'type'    => 'textarea',
				'default' => __( 'Pay with XNO from your own Nano wallet. The amount and account are shown after you place the order.', 'nano-payments-for-woocommerce' ),
			),
			'pay_to'      => array(
				'title'       => __( 'Receiving account', 'nano-payments-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'The nano_ account that receives payments. Its checksum is verified.', 'nano-payments-for-woocommerce' ),
				'default'     => '',
			),
			'node_url'    => array(
				'title'       => __( 'Node RPC URL', 'nano-payments-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'A Nano node RPC endpoint (https, or http on localhost). The store sends it block_info requests only, and none before this is set.', 'nano-payments-for-woocommerce' ),
				'default'     => '',
			),
			'rates'       => array(
				'title'       => __( 'XNO rates', 'nano-payments-for-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'One line per store currency: "EUR 1.25" means 1.25 XNO for one euro. The amount owed is fixed when the order is placed.', 'nano-payments-for-woocommerce' ),
				'default'     => '',
			),
		);
	}

	/**
	 * Save settings, refusing to enable the gateway while any of the three Nano settings is invalid.
	 *
	 * @return bool
	 */
	public function process_admin_options() {
		$saved = parent::process_admin_options();
		$error = $this->config_error();
		if ( 'yes' === $this->get_option( 'enabled' ) && '' !== $error ) {
			$this->update_option( 'enabled', 'no' );
			WC_Admin_Settings::add_error( $error );
		}

		return $saved;
	}

	/**
	 * Why the settings cannot take payments, or ''.
	 *
	 * @return string
	 */
	private function config_error(): string {
		if ( ! Address::is_valid( (string) $this->get_option( 'pay_to' ) ) ) {
			return __( 'Nano: the receiving account is not a valid nano_ address.', 'nano-payments-for-woocommerce' );
		}
		if ( ! Binding::is_node_url( (string) $this->get_option( 'node_url' ) ) ) {
			return __( 'Nano: the node RPC URL must be https (or http on localhost).', 'nano-payments-for-woocommerce' );
		}
		try {
			if ( array() === Binding::parse_rates( (string) $this->get_option( 'rates' ) ) ) {
				return __( 'Nano: add at least one rate line.', 'nano-payments-for-woocommerce' );
			}
		} catch ( \InvalidArgumentException $e ) {
			/* translators: %s: the rate parse error. */
			return sprintf( __( 'Nano: %s', 'nano-payments-for-woocommerce' ), $e->getMessage() );
		}

		return '';
	}

	/**
	 * Offered only when configured and the store currency has a rate.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( ! parent::is_available() || '' !== $this->config_error() ) {
			return false;
		}
		$rates = Binding::parse_rates( (string) $this->get_option( 'rates' ) );

		return isset( $rates[ get_woocommerce_currency() ] );
	}

	/**
	 * Fix the quote on the order and put it on hold.
	 *
	 * @param int $order_id Order id.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		try {
			$quote = Binding::quote(
				wc_format_decimal( $order->get_total(), wc_get_price_decimals() ),
				$order->get_currency(),
				(string) $this->get_option( 'rates' ),
				(string) $this->get_option( 'pay_to' ),
				Binding::order_key( $order->get_id(), $order->get_order_key() )
			);
		} catch ( \InvalidArgumentException $e ) {
			wc_add_notice( __( 'Nano payment is not available for this order.', 'nano-payments-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$order->update_meta_data( self::META_PAY_TO, $quote['pay_to'] );
		$order->update_meta_data( self::META_RAW, $quote['raw'] );
		$order->update_meta_data( self::META_REP, $quote['representative'] );
		$order->update_status( 'on-hold', __( 'Awaiting Nano payment.', 'nano-payments-for-woocommerce' ) );
		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	/**
	 * The quote stored on an order.
	 *
	 * @param WC_Order $order The order.
	 * @return array
	 */
	private function stored_quote( WC_Order $order ): array {
		return array(
			'pay_to'         => (string) $order->get_meta( self::META_PAY_TO ),
			'raw'            => (string) $order->get_meta( self::META_RAW ),
			'representative' => (string) $order->get_meta( self::META_REP ),
		);
	}

	/**
	 * Thank-you page.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public function thankyou_page( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order ) {
			$this->render_instructions( $order, true );
		}
	}

	/**
	 * My account, view order.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public function view_order_page( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order && $this->id === $order->get_payment_method() ) {
			$this->render_instructions( $order, true );
		}
	}

	/**
	 * Instructions in the on-hold email (no form).
	 *
	 * @param WC_Order $order Order.
	 * @param bool     $sent_to_admin Whether to the admin.
	 * @param bool     $plain_text Plain text email.
	 * @return void
	 */
	public function email_instructions( $order, $sent_to_admin, $plain_text = false ) {
		if ( ! $sent_to_admin && $this->id === $order->get_payment_method() && $order->has_status( 'on-hold' ) ) {
			$this->render_instructions( $order, false, (bool) $plain_text );
		}
	}

	/**
	 * What to send, where, with which representative; and, on the site, the form for the block hash.
	 *
	 * @param WC_Order $order Order.
	 * @param bool     $with_form Show the submit form.
	 * @param bool     $plain_text Plain text.
	 * @return void
	 */
	private function render_instructions( WC_Order $order, bool $with_form, bool $plain_text = false ): void {
		$quote = $this->stored_quote( $order );
		if ( '' === $quote['raw'] || ! $order->has_status( 'on-hold' ) ) {
			return;
		}
		$xno = \NanoPaymentsWC\Amount::raw_to_xno( $quote['raw'] );

		if ( $plain_text ) {
			/* translators: 1: XNO amount, 2: raw amount, 3: account, 4: representative. */
			echo esc_html( sprintf( __( "Send %1\$s XNO (%2\$s raw) to %3\$s.\nSet the send's representative to %4\$s - it binds the payment to this order.\nThen submit the block hash on your order page.", 'nano-payments-for-woocommerce' ), $xno, $quote['raw'], $quote['pay_to'], $quote['representative'] ) ) . "\n\n";
			return;
		}

		echo '<section class="nano-payment-instructions"><h2>' . esc_html__( 'Pay with Nano', 'nano-payments-for-woocommerce' ) . '</h2><ul>';
		echo '<li>' . esc_html__( 'Amount:', 'nano-payments-for-woocommerce' ) . ' <strong>' . esc_html( $xno ) . ' XNO</strong> (<code>' . esc_html( $quote['raw'] ) . '</code> raw)</li>';
		echo '<li>' . esc_html__( 'To account:', 'nano-payments-for-woocommerce' ) . ' <code>' . esc_html( $quote['pay_to'] ) . '</code></li>';
		echo '<li>' . esc_html__( 'Representative of the send (binds it to this order):', 'nano-payments-for-woocommerce' ) . ' <code>' . esc_html( $quote['representative'] ) . '</code></li>';
		echo '</ul>';

		if ( $with_form ) {
			echo '<form method="post" action="' . esc_url( WC()->api_request_url( 'wc_gateway_nano' ) ) . '">';
			echo '<input type="hidden" name="order_id" value="' . esc_attr( (string) $order->get_id() ) . '" />';
			echo '<input type="hidden" name="key" value="' . esc_attr( $order->get_order_key() ) . '" />';
			wp_nonce_field( 'nano_submit_' . $order->get_id(), 'nano_nonce' );
			echo '<p><label for="nano_block_hash">' . esc_html__( 'Send block hash', 'nano-payments-for-woocommerce' ) . '</label> ';
			echo '<input type="text" id="nano_block_hash" name="block_hash" pattern="[0-9A-Fa-f]{64}" required size="66" /></p>';
			echo '<p><button type="submit" class="button">' . esc_html__( 'Check payment', 'nano-payments-for-woocommerce' ) . '</button></p>';
			echo '</form>';
		}
		echo '</section>';
	}

	/**
	 * The submitted hash: authorize by order key, re-check on the node, claim once, complete.
	 *
	 * @return void
	 */
	public function handle_submission(): void {
		$order_id = absint( wp_unslash( $_POST['order_id'] ?? 0 ) );
		$key      = sanitize_text_field( wp_unslash( $_POST['key'] ?? '' ) );
		$hash     = sanitize_text_field( wp_unslash( $_POST['block_hash'] ?? '' ) );
		$nonce    = sanitize_text_field( wp_unslash( $_POST['nano_nonce'] ?? '' ) );
		$order    = $order_id ? wc_get_order( $order_id ) : false;

		if ( ! $order || ! hash_equals( $order->get_order_key(), $key ) || ! wp_verify_nonce( $nonce, 'nano_submit_' . $order_id )
			|| $this->id !== $order->get_payment_method() ) {
			wp_die( esc_html__( 'This order cannot be paid here.', 'nano-payments-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		$back = $this->get_return_url( $order );
		if ( $order->is_paid() ) {
			wc_add_notice( __( 'This order is already paid.', 'nano-payments-for-woocommerce' ) );
			wp_safe_redirect( $back );
			exit;
		}
		if ( ! $order->has_status( 'on-hold' ) ) {
			wc_add_notice( __( 'This order is not awaiting a Nano payment.', 'nano-payments-for-woocommerce' ), 'error' );
			wp_safe_redirect( $back );
			exit;
		}

		// One check per order at a time: a second submission (double click, two tabs) waits here and then reads the
		// claim as done, so a claim left by a crash still resumes but two live requests never both complete it.
		if ( ! self::lock_order( $order->get_id() ) ) {
			wc_add_notice( __( 'This payment is being checked already. Try again in a moment.', 'nano-payments-for-woocommerce' ), 'error' );
			wp_safe_redirect( $back );
			exit;
		}

		$store      = new Nano_Claim_Table();
		$node_url   = (string) $this->get_option( 'node_url' );
		$settlement = new Settlement( $store, static fn ( string $h ): ?array => self::read_block( $node_url, $h ) );
		$result     = $settlement->settle(
			$order->get_id(),
			Binding::order_key( $order->get_id(), $order->get_order_key() ),
			$this->stored_quote( $order ),
			$hash
		);

		if ( 'paid' === $result['status'] ) {
			$order->payment_complete( $result['hash'] );
			$order->add_order_note( sprintf( 'Nano payment verified: block %s.', $result['hash'] ) );
			$store->mark_done( $result['hash'] );
		}
		self::unlock_order( $order->get_id() );

		if ( 'paid' === $result['status'] ) {
			wc_add_notice( __( 'Payment received. Thank you.', 'nano-payments-for-woocommerce' ) );
		} elseif ( 'repeat' === $result['status'] && 'in_progress' === $result['reason'] ) {
			wc_add_notice( __( 'This payment is already being processed.', 'nano-payments-for-woocommerce' ) );
		} elseif ( 'repeat' === $result['status'] ) {
			wc_add_notice( __( 'This payment was already processed.', 'nano-payments-for-woocommerce' ) );
		} else {
			wc_add_notice( self::refusal_text( $result['reason'] ), 'error' );
		}

		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * Read one block from the configured node. Read only: no key, no send.
	 *
	 * @param string $node_url The node RPC URL.
	 * @param string $hash Block hash.
	 * @return array|null
	 */
	private static function read_block( string $node_url, string $hash ): ?array {
		if ( ! Binding::is_node_url( $node_url ) ) {
			return null;
		}
		$response = wp_remote_post(
			$node_url,
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'action'     => 'block_info',
						'json_block' => 'true',
						'hash'       => $hash,
					)
				),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		return Verifier::parse_block_info( (string) wp_remote_retrieve_body( $response ) );
	}

	/**
	 * The named-lock key for one order (MySQL caps lock names at 64 characters).
	 *
	 * @param int $order_id The order id.
	 * @return string
	 */
	private static function lock_name( int $order_id ): string {
		global $wpdb;
		return substr( $wpdb->prefix . 'nano_order_' . $order_id, 0, 64 );
	}

	/**
	 * Take the database's named lock for one order; MySQL releases it if the request dies.
	 *
	 * @param int $order_id The order id.
	 * A database without named locks (the SQLite drop-in that WordPress Playground uses) answers NULL; the request
	 * then goes on without the wait, because the claim table's one conditional UPDATE in take() already lets only
	 * one request complete the order. Only a timeout ('0') turns the buyer away.
	 *
	 * @return bool False only when another request holds the lock past the wait.
	 */
	private static function lock_order( int $order_id ): bool {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a named lock, no table.
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lock_name( $order_id ), 10 ) );
		$wpdb->suppress_errors( $suppress );

		return '0' !== (string) $got;
	}

	/**
	 * Release the order's named lock.
	 *
	 * @param int $order_id The order id.
	 * @return void
	 */
	private static function unlock_order( int $order_id ): void {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a named lock, no table.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $order_id ) ) );
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Buyer-facing text for a refusal code.
	 *
	 * @param string $reason Code from Settlement.
	 * @return string
	 */
	private static function refusal_text( string $reason ): string {
		$texts = array(
			'bad_hash'      => __( 'That is not a block hash (64 hexadecimal characters).', 'nano-payments-for-woocommerce' ),
			'bad_quote'     => __( 'This order has no valid Nano quote. Please contact the store.', 'nano-payments-for-woocommerce' ),
			'used'          => __( 'That block already paid another order.', 'nano-payments-for-woocommerce' ),
			'no_block'      => __( 'The node does not know that block yet. Try again in a moment.', 'nano-payments-for-woocommerce' ),
			'unconfirmed'   => __( 'That block is not confirmed yet. Try again in a moment.', 'nano-payments-for-woocommerce' ),
			'not_send'      => __( 'That block is not a send.', 'nano-payments-for-woocommerce' ),
			'bad_amount'    => __( 'The node returned no usable amount for that block.', 'nano-payments-for-woocommerce' ),
			'wrong_account' => __( 'That block does not send to the store account.', 'nano-payments-for-woocommerce' ),
			'underpaid'     => __( 'That block sends less than the amount owed.', 'nano-payments-for-woocommerce' ),
			'not_bound'     => __( "That block's representative is not this order's. Use the representative shown above.", 'nano-payments-for-woocommerce' ),
		);

		return $texts[ $reason ] ?? __( 'The payment could not be verified.', 'nano-payments-for-woocommerce' );
	}
}
