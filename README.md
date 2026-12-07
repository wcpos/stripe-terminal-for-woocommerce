## Stripe Terminal for WooCommerce

### Instructions

1. Check [releases](https://github.com/wcpos/stripe-terminal-for-woocommerce/releases) for the latest version of the plugin.
2. Download the **stripe-terminal-for-woocommerce.zip** file.
3. Install & activate the plugin via `WP Admin > Plugins > Add New > Upload Plugin`.
<img width="909" alt="Gateway Settings" src="https://github.com/user-attachments/assets/ef6858f6-79a2-4436-8411-8bf80a617437" />

4. Go to `WP Admin > WooCommerce > Settings > Payments > Stripe Terminal` and enter your [Stripe secret key](https://docs.stripe.com/keys). The plugin requires WooCommerce POS Pro 2.0.0 or newer. The gateway is enabled for the POS in the next step.
<img width="901" alt="Screenshot 2024-12-25 at 7 48 08 PM" src="https://github.com/user-attachments/assets/18465660-4a74-42f6-bd3a-5485628d6d7e" />

5. Go to `WP Admin > WooCommerce POS > Settings > Checkout > enable` the Stripe Terminal gateway.
<img width="739" alt="Enable in POS" src="https://github.com/user-attachments/assets/cadf6c97-27c7-4197-8783-2ba05ffee9ad" />

### WooCommerce POS 2.0 checkout

WooCommerce POS Pro 2.0.0 adds a native Stripe Terminal checkout tile for smart readers: WisePOS E, S700, S710 and P400 (plus simulated readers).
An administrator saves the Stripe Terminal gateway settings with a Stripe key to auto-register `wcpos/v2/payments/webhook?provider=stripe` and store its separate signing secret for the selected test/live mode.
The gateway settings show the POS webhook URL and whether its signing secret is stored; the legacy webhook is not replaced.
Dashboard-configured on-reader tips are recorded by POS as a Tip order fee.
The POS Legacy tab (the order-pay page) runs through Pro's shared order-pay panel, so a payment taken there is a ledger row like a keypad payment: it refunds from the till, counts in reports and drives the customer display. With **Phone Order** (MOTO) enabled, Stripe's own order-pay panel stays, because keyed entry has no home in the shared panel yet.
Bluetooth readers (Stripe Reader M2, WisePad 3) and Tap to Pay on iPhone and Android are driven by the WooCommerce POS 2.0 mobile app through the app-side `device` mode.
The **POS connections** checkboxes on the gateway page let an administrator tick the kinds of reader the store allows: smart readers, Bluetooth readers and Tap to Pay, or both. Each till pays with the reader it selects in the app. Web and desktop tills use smart readers; the mobile apps can also use Bluetooth readers and Tap to Pay. An upgrade keeps the saved **POS connection**, or smart readers if only a **Default terminal** was saved; a new install allows both. A store that allows only Bluetooth readers and Tap to Pay shows the Stripe tile as unavailable in the web and desktop apps, with a line naming this setting. Unticking a connection only affects which readers tills may pay with: webhooks, refunds of earlier payments on either kind of reader and the Legacy tab keep working.
Bluetooth readers and Tap to Pay need a Terminal **Location** chosen in the gateway settings for the selected test/live mode; without one the till reports `stripe_location_missing` when it connects a reader.
A Bluetooth reader queues payments taken offline and forwards them when the connection returns; Tap to Pay needs a connection.
Tap to Pay on iPhone also asks the merchant to sign in with an Apple ID and accept Apple's terms in the app, once per Stripe account.

### Screenshots

1. Selecting the Stripe Terminal gateway will allow you to connect a reader, or use a simulator if you don't have hardware.
<img width="629" alt="Screenshot 2024-12-25 at 7 49 54 PM" src="https://github.com/user-attachments/assets/6aa4e96f-3a86-4019-b8ee-1d81223912f1" />

2. Using the simulator you can test various payment methods.
<img width="631" alt="Screenshot 2024-12-25 at 7 50 14 PM" src="https://github.com/user-attachments/assets/be242993-e6df-4bbb-af48-d060e4962a1e" />

### Developer hook: stwc_server_payment_intent_params

Use `apply_filters( 'stwc_server_payment_intent_params', $params, $context )` to customize the PaymentIntent create request for POS 2.0 smart readers, POS 2.0 app readers and Tap to Pay, or the Legacy tab order-pay panel. Register a callback that accepts both arrays and returns the params to send to Stripe.

| Context key | Value |
| --- | --- |
| `order_id` | Integer WooCommerce order ID, or `0` if unknown. |
| `order` | Loaded `WC_Order` on the smart reader and legacy paths; `null` on the app path. |
| `metadata` | The plugin's metadata before filtering. |
| `idempotency_key` | POS ledger key, or `null` on the legacy path. Informational only; the key is not filterable. |
| `path` | `pos_reader`, `pos_device`, or `legacy`. |

The plugin preserves `amount`, `currency`, `capture_method`, and `allowed_payment_method_types`. Legacy MOTO payments carry `card` in `allowed_payment_method_types`. The plugin removes a callback-added `capture_method` on the legacy path. On all paths it removes callback-added `idempotency_key`, `transfer_data`, `application_fee_amount`, `on_behalf_of`, and any `capture_method` inside `payment_method_options`. It restores its own metadata keys (`order_id` and keys starting with `wcpos_`), removes those keys where it did not set them, and keeps other metadata. It ignores a non-array return or a callback that throws; POS replays then reuse those unfiltered params. Each change is logged.

While a callback remains registered, POS replays reuse the first filtered params for the key for 24 hours, with the current protected values restored. If Stripe refuses the request as invalid, the next attempt runs the filter again; a rate-limit (429) response keeps the snapshot. The snapshot is best-effort: an object-cache flush or two simultaneous first attempts can run the callback twice, so callbacks should return the same params for the same order.

```php
add_filter(
	'stwc_server_payment_intent_params',
	function ( array $params, array $context ) {
		$order       = $context['order'] ?: wc_get_order( $context['order_id'] );
		$customer_id = $order ? $order->get_meta( '_my_stripe_customer_id' ) : '';
		if ( $customer_id ) {
			$params['customer']                     = $customer_id;
			$params['setup_future_usage']           = 'off_session';
			$params['metadata']['membership_plan'] = 'monthly';
		}
		return $params;
	},
	10,
	2
);
```

### Developer hook: stwc_process_payment_intent_config

`stwc_process_payment_intent_config` receives the `process_config` array sent to `terminal/readers/{id}/process_payment_intent` on smart-reader and Legacy-panel dispatches, followed by the PaymentIntent ID, the reader ID, and the `WC_Order` (or `null` when unknown). When the intent has `setup_future_usage` and the config has no `allow_redisplay`, the plugin sends `allow_redisplay => 'limited'`: Stripe requires `always` or `limited` when Terminal saves a card. Use `'always'` only if the customer agreed to see the saved card offered at future checkouts; that decision belongs to the site. If a callback throws or returns a non-array, the plugin ignores it and sends the unfiltered config. The filter runs once per dispatch request, even if the plugin retries the reader internally.

```php
add_filter( 'stwc_process_payment_intent_config', function ( array $config ) {
	$config['allow_redisplay'] = 'always'; // only where the customer agreed to future redisplay
	return $config;
} );
```
