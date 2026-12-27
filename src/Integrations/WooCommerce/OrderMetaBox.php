<?php
/**
 * WooCommerce order admin meta box — shows issued license keys and subscription link.
 *
 * @package WPLM\Integrations\WooCommerce
 */

namespace WPLM\Integrations\WooCommerce;

defined( 'ABSPATH' ) || exit;

use WPLM\Admin\KeyReveal;
use WPLM\Repositories\LicenseRepository;

/**
 * Adds a "Licence keys" box to the WooCommerce order screen (posts storage and HPOS): every licence
 * issued for the order — found by the licence's `order_id`, not the order's meta, so a key issued or
 * re-pointed outside fulfilment is listed too — masked, with Show / Copy ({@see KeyReveal}), its status,
 * and Edit / Revoke / Resend; and the subscription each line opened.
 *
 * Administrators only (WPLM's manage capability, {@see KeyReveal::CAPABILITY}): a shop manager who can
 * edit orders sees no box and no key.
 */
class OrderMetaBox {

	/** @var LicenseRepository */
	private LicenseRepository $license_repo;

	/**
	 * @param LicenseRepository $license_repo
	 */
	public function __construct( LicenseRepository $license_repo ) {
		$this->license_repo = $license_repo;
	}

	/** Register hooks. */
	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );

		// Quick revoke action.
		add_action( 'admin_post_wplm_revoke_order_license', array( $this, 'handle_revoke' ) );
		// Quick resend action.
		add_action( 'admin_post_wplm_resend_order_license', array( $this, 'handle_resend' ) );
	}

	// -------------------------------------------------------------------------
	// Meta box registration
	// -------------------------------------------------------------------------

	/** Register the box on the order screen: posts storage, and HPOS when WooCommerce has it. */
	public function add_meta_box(): void {
		if ( ! current_user_can( KeyReveal::CAPABILITY ) ) {
			return;
		}
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}

		foreach ( array_unique( $screens ) as $screen ) {
			add_meta_box(
				'wplm-order-licenses',
				__( 'Licence keys', 'wp-license-manager' ),
				array( $this, 'render' ),
				$screen,
				'side',
				'high'
			);
		}
	}

	// -------------------------------------------------------------------------
	// Render
	// -------------------------------------------------------------------------

	/**
	 * Render callback: a WP_Post (posts storage) or a WC_Order (HPOS).
	 *
	 * @param \WP_Post|\WC_Order $post_or_order
	 */
	public function render( $post_or_order ): void {
		$order = $post_or_order instanceof \WC_Order
			? $post_or_order
			: wc_get_order( $post_or_order->ID );

		if ( ! $order instanceof \WC_Order || ! current_user_can( KeyReveal::CAPABILITY ) ) {
			return;
		}

		$this->render_content( $order );
	}

	/**
	 * The licences issued for an order (by their `order_id`).
	 *
	 * @param int $order_id Order id.
	 * @return \WPLM\Models\License[]
	 */
	public function licences_for( int $order_id ): array {
		if ( $order_id <= 0 ) {
			return array();
		}
		$result = $this->license_repo->get_list(
			array(
				'order_id' => $order_id,
				'per_page' => 100,
				'orderby'  => 'id',
				'order'    => 'ASC',
			)
		);
		return $result['items'];
	}

	/**
	 * The box's content.
	 *
	 * @param \WC_Order $order
	 */
	private function render_content( \WC_Order $order ): void {
		$order_id = $order->get_id();

		foreach ( $order->get_items() as $item ) {
			$sub_id = (int) $item->get_meta( '_wplm_subscription_id' );
			if ( $sub_id > 0 ) {
				printf(
					'<p><a href="%s">%s</a></p>',
					esc_url( admin_url( 'admin.php?page=wplm-subscriptions&action=edit&id=' . $sub_id ) ),
					/* translators: 1: subscription ID, 2: product name */
					esc_html( sprintf( __( 'Subscription #%1$d (%2$s)', 'wp-license-manager' ), $sub_id, $item->get_name() ) )
				);
			}
		}

		$licences = $this->licences_for( $order_id );
		if ( array() === $licences ) {
			echo '<p>' . esc_html__( 'No licence keys issued for this order.', 'wp-license-manager' ) . '</p>';
			return;
		}

		$status_map = array(
			0 => array( __( 'Pending', 'wp-license-manager' ), '#c3c4c7', '#000' ),
			1 => array( __( 'Active', 'wp-license-manager' ), '#00a32a', '#fff' ),
			2 => array( __( 'Inactive', 'wp-license-manager' ), '#72777c', '#fff' ),
			3 => array( __( 'Expired', 'wp-license-manager' ), '#d63638', '#fff' ),
			4 => array( __( 'Suspended', 'wp-license-manager' ), '#dba617', '#fff' ),
			5 => array( __( 'Revoked', 'wp-license-manager' ), '#d63638', '#fff' ),
			6 => array( __( 'Terminated', 'wp-license-manager' ), '#000', '#fff' ),
		);

		foreach ( $licences as $license ) {
			$license_id  = (int) $license->id;
			$status_info = $status_map[ $license->status ] ?? array( __( 'Unknown', 'wp-license-manager' ), '#c3c4c7', '#000' );
			$revoke_url  = wp_nonce_url(
				admin_url( 'admin-post.php?action=wplm_revoke_order_license&license_id=' . $license_id . '&order_id=' . $order_id ),
				'wplm_revoke_order_license_' . $license_id
			);
			$resend_url  = wp_nonce_url(
				admin_url( 'admin-post.php?action=wplm_resend_order_license&license_id=' . $license_id . '&order_id=' . $order_id ),
				'wplm_resend_order_license_' . $license_id
			);
			$edit_url    = admin_url( 'admin.php?page=wplm-licenses&action=edit&id=' . $license_id );

			echo '<div class="wplm-order-licence" style="margin-bottom:8px;padding:6px 8px;border:1px solid #ddd;border-radius:3px;">';
			echo '<div>' . KeyReveal::html( (string) $license->license_key ) . ' '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by KeyReveal.
			printf(
				'<span style="display:inline-block;padding:1px 6px;border-radius:3px;background:%s;color:%s;font-size:11px;">%s</span>',
				esc_attr( $status_info[1] ),
				esc_attr( $status_info[2] ),
				esc_html( $status_info[0] )
			);
			echo '</div><div style="margin-top:4px;font-size:12px;">';
			printf( '<a href="%s">%s</a> | ', esc_url( $edit_url ), esc_html__( 'Edit', 'wp-license-manager' ) );
			if ( 5 !== $license->status && 6 !== $license->status ) {
				printf(
					'<a href="%s" onclick="return confirm(\'%s\');" style="color:#d63638;">%s</a> | ',
					esc_url( $revoke_url ),
					esc_js( __( 'Revoke this license key?', 'wp-license-manager' ) ),
					esc_html__( 'Revoke', 'wp-license-manager' )
				);
			}
			printf( '<a href="%s">%s</a>', esc_url( $resend_url ), esc_html__( 'Resend', 'wp-license-manager' ) );
			echo '</div></div>';
		}
	}

	// -------------------------------------------------------------------------
	// Action handlers
	// -------------------------------------------------------------------------

	/** Revoke a license from the order meta box quick action. */
	public function handle_revoke(): void {
		$license_id = absint( $_GET['license_id'] ?? 0 );
		$order_id   = absint( $_GET['order_id'] ?? 0 );

		check_admin_referer( 'wplm_revoke_order_license_' . $license_id );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'wp-license-manager' ) );
		}

		if ( $license_id ) {
			$license = $this->license_repo->find_by_id( $license_id );
			if ( $license ) {
				wplm_revoke_license( $license->license_key );
			}
		}

		$redirect = $order_id
			? get_edit_post_link( $order_id, 'raw' ) ?? admin_url( 'post.php?post=' . $order_id . '&action=edit' )
			: admin_url( 'edit.php?post_type=shop_order' );

		wp_safe_redirect( $redirect );
		exit;
	}

	/** Resend license delivery email from the order meta box quick action. */
	public function handle_resend(): void {
		$license_id = absint( $_GET['license_id'] ?? 0 );
		$order_id   = absint( $_GET['order_id'] ?? 0 );

		check_admin_referer( 'wplm_resend_order_license_' . $license_id );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'wp-license-manager' ) );
		}

		if ( $license_id && $order_id ) {
			$order   = wc_get_order( $order_id );
			$license = $this->license_repo->find_by_id( $license_id );

			if ( $order instanceof \WC_Order && $license ) {
				// Reuse the CheckoutHandler email logic by firing the action.
				do_action( 'wplm_order_licenses_issued', $order_id, array( $license ) );

				// Simple direct email fallback.
				wp_mail(
					$order->get_billing_email(),
					__( 'Your License Key (Resent)', 'wp-license-manager' ),
					apply_filters(
						'wplm_email_license_keys',
						$license->license_key,
						$order,
						array( $license )
					)
				);
			}
		}

		$redirect = $order_id
			? get_edit_post_link( $order_id, 'raw' ) ?? admin_url( 'post.php?post=' . $order_id . '&action=edit' )
			: admin_url( 'edit.php?post_type=shop_order' );

		wp_safe_redirect( add_query_arg( 'wplm_resent', '1', $redirect ) );
		exit;
	}
}
