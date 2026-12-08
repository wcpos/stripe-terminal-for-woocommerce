<?php
/**
 * TipReconciler Utility Class.
 *
 * Writes on-reader tips from a Stripe Payment Intent back to the WooCommerce order.
 *
 * @package WCPOS\WooCommercePOS\StripeTerminal\Utils
 */

namespace WCPOS\WooCommercePOS\StripeTerminal\Utils;

use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\StripeTerminal\PaymentLock;

/**
 * TipReconciler class.
 */
class TipReconciler {
	/**
	 * Add an on-reader tip from an authoritative Payment Intent to the order.
	 *
	 * The Payment Intent must come from Stripe directly (retrieved with the
	 * store's own key, or delivered by a verified webhook), never from
	 * client-supplied request data.
	 *
	 * @param \WC_Order $order          The WooCommerce order.
	 * @param object    $payment_intent The server-retrieved Payment Intent.
	 * @throws TipClaimBusyException When another request holds the tip claim.
	 */
	public static function maybe_add_tip_to_order( &$order, $payment_intent ): void {
		if ( ( $payment_intent->amount_details->tip->amount ?? 0 ) <= 0 ) {
			return;
		}
		$order_id = $order->get_id();
		if ( ! PaymentLock::acquire( $order_id, 'reconcile_tip' ) ) {
			throw new TipClaimBusyException( esc_html__( 'Payment is processing, please try again.', 'stripe-terminal-for-woocommerce' ) );
		}
		try {
			// Storage's copy, past this request's caches. Free throws for an order it cannot read; the
			// callers' catches answer it, and the tip claim is released below.
			$order = Ledger::instance()->fresh( $order_id );
			self::add_tip_under_lock( $order, $payment_intent );
		} finally {
			PaymentLock::release( $order_id, 'reconcile_tip' );
		}
	}

	/**
	 * Reconcile only after acquiring the tip claim and reloading the order.
	 *
	 * @param \WC_Order $order          Fresh order.
	 * @param object    $payment_intent Authoritative Payment Intent.
	 */
	private static function add_tip_under_lock( $order, $payment_intent ): void {
		$tip = $payment_intent->amount_details->tip->amount ?? 0;
		if ( $tip <= 0 || $payment_intent->id === $order->get_meta( '_stripe_terminal_tip_payment_intent_id' ) ) {
			return;
		}

		$tip_amount = CurrencyConverter::convert_from_stripe_amount( $tip, $payment_intent->currency );
		$fee        = new \WC_Order_Item_Fee();
		$fee->set_name( __( 'Tip', 'stripe-terminal-for-woocommerce' ) );
		$fee->set_amount( $tip_amount );
		$fee->set_total( $tip_amount );
		$fee->set_tax_status( 'none' );
		$order->add_item( $fee );
		$order->update_meta_data( '_stripe_terminal_tip_amount', $tip_amount );
		$order->update_meta_data( '_stripe_terminal_tip_payment_intent_id', $payment_intent->id );
		$order->calculate_totals( false );
		$order->save();

		$order->add_order_note(
			\sprintf(
				/* translators: 1: tip amount, 2: payment currency, 3: Payment Intent ID. */
				__( 'Stripe Terminal: on-reader tip of %1$s %2$s added (Payment Intent %3$s).', 'stripe-terminal-for-woocommerce' ),
				number_format( $tip_amount, CurrencyConverter::get_decimal_places( $payment_intent->currency ) ),
				strtoupper( $payment_intent->currency ),
				$payment_intent->id
			)
		);
	}
}
