# Changelog

## 2.0.4

### Added

- New developer filter `stwc_process_payment_intent_config`, applied last to the `process_config` the plugin sends when it hands a PaymentIntent to a smart reader (the POS and the Legacy tab order-pay panel). Its context is the PaymentIntent ID, the reader ID and the order. A store can use it to send `allow_redisplay => 'always'` where the customer agreed to see the saved card offered at future checkouts. A callback that throws or returns something other than an array is ignored. The README has an example. (#258)

### Fixed

- A PaymentIntent that saves the card (`setup_future_usage` added through `stwc_server_payment_intent_params`) no longer fails on smart readers with "You must specify allow_redisplay as always or limited". The plugin now sends `allow_redisplay => 'limited'` for such an intent unless the store sets its own value. Payments that do not save a card send exactly what they sent in 2.0.3. (#258)

## 2.0.3

### Added

- New developer filter `stwc_server_payment_intent_params`, applied before every PaymentIntent the plugin creates for a POS sale: smart readers, the app's Bluetooth readers and Tap to Pay, and the Legacy tab order-pay panel (Phone Order included). A store can use it to add Stripe parameters such as `customer` and `setup_future_usage`, for example to sign a customer up to a membership at the till. The filter cannot change the charge: the plugin keeps its own amount, currency, capture method, payment method types and metadata keys, removes `transfer_data`, `application_fee_amount`, `on_behalf_of` and `idempotency_key` if a callback adds them, and logs each change. A callback that throws or returns something other than an array is ignored. A POS retry reuses the first filtered parameters for 24 hours. The README has the details and an example. (#250)

### Changed

- When Stripe refuses a refund from the POS and its answer proves no money went back (for example, the payment is not found, the card was declined or the request is invalid), the refund error now carries Stripe's own HTTP status, so WooCommerce POS Pro can offer the cashier a refund by another method. Answers that leave any doubt carry no status: an idempotency or rate-limit error, a lock timeout, or a refusal because the charge was already refunded or is disputed. The refund still fails as before, and a refund Stripe did not answer still stays pending and is asked again. Until Pro offers that fallback, nothing changes at the till. (#256)

## 2.0.2

### Fixed

- On some hosts the plugin could switch a live store to Test Mode by itself when an admin page loaded without HTTPS, and nothing was logged. It no longer changes the mode. If the site address is not https://, live payments are refused with the message "Stripe Terminal live mode needs an HTTPS site address" and a line in the WooCommerce log. If Test Mode was turned on without you, untick it and save. A store behind a proxy whose WordPress Address still says http:// must change it to https:// before taking live payments. (#241)
- The WooCommerce log no longer fills with "No API key found in settings" on every request when the current mode has no key. The line is logged only when a Stripe action is attempted. (#239)
- When Stripe definitely refuses to start a smart-reader payment (for example, the reader is offline or busy with another payment), the till now shows Stripe's message straight away. Before, it showed "Can't reach the store" and kept retrying for five minutes. A payment that may still be live on the reader is handled as before. (#235)

### Changed

- The reader actions behind the order-pay page are tied to the order on screen: Cancel and Confirm act only on a payment Stripe has recorded for that order, Cancel clears a reader only when it is working on that same payment, and reading a reader's status without an order needs the store-management permission. Nothing changes for cashiers. (#229)

## 2.0.1

### Changed

- The **Phone Orders (MOTO)** setting now says where the Phone Order checkbox is in WooCommerce POS 2.0: on the checkout's Legacy tab, with Stripe Terminal chosen and an S700, S710 or WisePOS E reader connected. The checkout opens on the Payments tab, whose Stripe Terminal tile has no keyed entry.

### Fixed

- Upgrading the plugin in place with "upload and replace" no longer stops with a fatal error (`Call to undefined method ... Settings::get_wcpos_connections()`). In the upload request the old version's classes are still loaded while the new files are on disk, so the gateway now stays unregistered for that one request and logs why; it registers normally from the next request. (wcpos/roadmap#586)

## 2.0.0

### Changed

- The release zip ships its own prefixed copy of the Stripe PHP SDK, so another plugin that bundles a different `stripe/stripe-php` no longer causes a fatal error or mixed Stripe classes. (#65)
- A store can now run smart readers and the app's Bluetooth readers and Tap to Pay at once, with the matching WooCommerce POS and Pro 2.0 release. The POS connection select on the gateway page is now two checkboxes, and each till pays with the reader it selects in the app. Saved settings keep their meaning. (wcpos/roadmap#523)
- A Bluetooth or Tap to Pay payment taken offline that Stripe's webhook captured before the till's own capture now has its PaymentIntent and its test/live mode on the ledger row: the webhook writes them, and the free plugin 2.0 merges them into the row instead of replacing the till's own references. Such a payment can be refunded from the POS where before it reported "No Stripe payment found for refund". (wcpos/roadmap#426)
- A POS payment whose create Stripe did not answer (a dropped connection or timeout) now stays pending and resumes on the same PaymentIntent when the till retries or the sweeper runs; before, the leg was dropped while the intent could already be on the reader.
- A decline Stripe reports by webhook fails the POS leg the way polling does, after a fresh read of the intent: a retry already on the reader is left to polling, a paid intent reports its money, and a confirmed decline is retired so nothing can charge it again. A stale decline arriving after the payment was captured reports the capture; a provider record that contradicts captured money is refused and logged instead of ignored.
- A replayed POS payment whose reader has moved on, or whose retry picked another reader, is no longer failed while the intent may be live or paid: the intent is read first, and an idempotency conflict keeps the leg pending.
- A refund from the POS of an order paid on the previous order-pay panel finds the Stripe payment by the order's transaction id, charge ids included (Canadian orders check the charge for Interac).
- The previous panel's Retry no longer puts an intent back on a reader once the POS has adopted it.
- With Phone Order on, submitting the order-pay form no longer marks a partly paid order as paid from a POS keypad payment, and a refund on such a mixed order no longer targets the keypad payment on the old path.
- A refund of a Stripe payment the plugin has no test/live mode on record for (one a Stripe webhook captured before the till's own capture, or an order paid on the previous order-pay panel) now records on the refund the mode it was made in, so switching the gateway between test and live while that refund is pending no longer leaves it unconfirmed for thirty days: the sweep reads it under the key it was made with.
- A smart-reader or keypad refund whose request Stripe did not answer (the connection dropped, or Stripe returned a server error) no longer fails with an error that deletes the refund record and lets a retry refund the customer twice. The refund stays pending, the same request is sent again under the same idempotency key and the key of the mode the sale was made in, after one, five and thirty minutes and only within the time Stripe keeps the key, and Pro's refund sweep then records the one refund Stripe made. If Stripe refuses the re-sent request itself (not the key, and not for load), the refund is recorded as failed with Stripe's reason on the order, and the money is returned another way. Bluetooth and Tap to Pay refunds take the same path, now that Pro's refund sweep reads those rows too (Pro 2.0). A Bluetooth or Tap to Pay payment that a Stripe webhook captured before the till's own capture can be refunded: the refund finds the payment under the reference Pro kept for it, where before it reported "No Stripe payment found for refund". Such a payment records no test/live mode of its own; the refund records the mode it was made in (see above).
- Pro's refund sweep is driven end to end against the real Stripe adapter in CI over a scripted Stripe: a refund Stripe leaves pending is confirmed or rejected on the order by the sweep, found by its metadata when Stripe's answer to the create carried no id, and read under the key of the mode it was made in after a test/live switch.
- A Stripe rate-limit answer is now reported with its own status (429) instead of as an invalid request (400), so a throttled call is retried where an invalid one is refused.
- The Stripe service installs its curl client on the Stripe SDK only while the SDK's client is still a curl client, so a host's own non-curl client survives (the plugin's timeout filters then govern no traffic), and the plugin's unit tests make no request to api.stripe.com.
- A refund of a smart-reader or keypad payment that Stripe answered `pending` is read back by Pro's refund sweep until Stripe settles it, so the order's refund shows confirmed or rejected without a visit to the Stripe dashboard. The read uses the key of the mode the payment was made in, so switching the gateway between test and live does not strand it. A refund Stripe took but answered without its id is kept as pending and found again by the metadata the refund carried, instead of erroring and losing the refund record.
- Pro's provider conformance suite runs in CI against the real adapter over a scripted Stripe; the transcripts in `tests/conformance/transcripts` are the certified record.
- Terminal and phone-order PaymentIntents, including the keypad's, are created with `allowed_payment_method_types`, which the current Stripe API version accepts and which replaces the `payment_method_types` parameter removed in API 2026-09-30.endive, so a later stripe-php 22 upgrade cannot break payment creation.
- Requires WooCommerce POS Pro 2.0.0 or newer; the plugin registers nothing and shows an admin notice on older or missing Pro.
- Web checkout removed: Stripe Terminal is no longer offered on the shop's classic or Blocks checkout, and the "Enable Stripe Terminal for web checkout" setting is gone. The POS keypad and the POS order-pay page are the only surfaces.
- If you had web checkout enabled, nothing changes on the POS; the shop checkout simply no longer lists Stripe Terminal.
- The POS Legacy tab (order-pay page) runs through WooCommerce POS Pro's shared order-pay panel, so a Legacy-tab payment is a ledger row like a keypad payment. With Phone Order (MOTO) enabled, Stripe's own panel stays.
- Attempts the old panel left mid-flight are folded into Pro's ledger once on upgrade, 25 orders per request.
- Add a Stripe Terminal smart-reader checkout tile for WooCommerce POS 2.0 (Pro 2.0.0).
- Automatically register the separate POS webhook endpoint when gateway settings are saved with a Stripe key and supported Pro installed.
- Key POS PaymentIntent creation idempotently by payment attempt to prevent duplicate intents on retries.
- Report Dashboard-configured on-reader tips to POS, which records them as a Tip order fee.
- Bluetooth readers (Stripe Reader M2, WisePad 3) and Tap to Pay on iPhone and Android take payments in the WooCommerce POS 2.0 mobile app. They register to the Terminal location chosen for the test or live mode on the gateway page. (#120)
- New gateway settings for smart readers: **Default terminal**, **Enabled terminals** and **Lock terminal selection** choose the reader POS checkout uses by default, which readers a till may pick, and whether cashiers can change it. (#119)

## 0.0.40 - 2026-10-17

### Fixed

- **Checking the payment status of an order with an on-reader tip, while another request is still adding that tip, reports the payment as processing** and asks to try again. It used to answer "No successful payment found for this order" although Stripe had confirmed the charge, which could lead the cashier to take the payment a second time.

## 0.0.39 - 2026-10-17

### Fixed

- **A payment confirmed through the manual status check keeps its tip.** When an order was recovered by checking the payment status before Stripe's webhook arrived, the tip was left off the order total and the first receipt. (#181)
- **A checkout that finds another request already completing the same order reports it as still processing** and asks to try again, instead of answering success. (#181)

## 0.0.38 - 2026-10-15

### Changed

- **The plugin now ships stripe-php 22, which pins Stripe API version 2026-09-30.endive** (it was on stripe-php 21 and API version 2026-08-26.dahlia). The first attempt at this update was reverted on 2026-10-08 because the newer API rejects the `payment_method_types` parameter the plugin sent on every Terminal PaymentIntent; the fix below makes the update safe, and this release's test-mode smoke run (a connection token, a card-present intent and a refund against the new API version) was green before it was published. (#143, #147, #158, #174)

### Fixed

- Terminal and phone-order PaymentIntents are created with `allowed_payment_method_types`, which replaces the `payment_method_types` parameter removed in Stripe API 2026-09-30.endive. Without this, every Terminal intent fails on that API version. (#149)
- **A Terminal payment's order is no longer left unpaid when its webhook arrives while another request is completing it.** The `payment_intent.succeeded` webhook used to acknowledge the event even when it found the order's completion claim held, so Stripe never redelivered it, and if the request holding the claim died before completing the order, nothing completed it. The webhook now answers HTTP 409 in that case, Stripe retries the delivery with backoff, and the retry completes the order or finds it already paid.

## 0.0.37 - 2026-10-05

### Fixed

- The order-pay script and stylesheet are now built with a content hash in the filename (`payment.<hash>.js`) and enqueued through a build manifest. Previously they were served as `payment.js?ver=<version>`, and a cache that ignores the query string (a "remove query strings" optimiser setting, a CDN, or the WCPOS desktop app's embedded browser) kept serving a previous release's script against the updated PHP. The stale script failed its first request and showed the generic "Stripe Terminal service is not properly configured" message even though the API keys were fine and the same site worked from a web browser.

## 0.0.36 - 2026-10-02

### Fixed

- With WooCommerce's opt-in HPOS data caching turned on, an order could still be completed twice, and its stock reduced twice, despite the 0.0.35 fix. The re-read of the order now also clears the HPOS data store's cached row and meta. The meta is cleared directly because WooCommerce skips it when the row-cache delete fails. On the posts store, the re-read now also refreshes the order's meta. (#131)

## 0.0.35 - 2026-10-01

### Fixed

- An order paid on a Terminal reader is now completed exactly once. The `payment_intent.succeeded` webhook and the automatic order-pay submit could each complete the same order from a copy loaded while it was still unpaid, so stock was reduced twice and completion notes and emails were duplicated. Completion now takes a per-order claim (one atomic `INSERT IGNORE` on the options table, taken over after two minutes if its request died) and decides from the order re-read with the post and HPOS order caches cleared. A request that finds the claim held leaves the order to the request completing it, and the order-pay form still goes to the thank-you page. (#129)

## 0.0.34 - 2026-10-01

### Fixed

- The order-pay terminal panel now shows the reason when readers cannot be loaded (for example an invalid restricted API key) instead of hiding "Loading Stripe Terminal..." and leaving an empty panel. The error container was never rendered by `payment_fields()`, and the readers request discarded the server message.
- The gateway settings page now verifies restricted (`rk_`) keys by listing Terminal readers, the same call the order-pay page makes first, instead of only checking their prefix. A rolled, deleted or under-permissioned restricted key shows a red error next to the key field rather than a green "format is valid" tick with the real failure buried under Locations.
- The on-page terminal log now sits outside the payment section, so it stays reachable when a service error hides that section.

### Added

- Step-by-step "How to get this key" instructions under both secret key fields, with direct Stripe Dashboard links and the exact permissions a restricted key needs.
- Non-string log entries (exception context arrays) are written as single-line JSON instead of multi-line `print_r` output, which broke the line-number gutter in WooCommerce > Status > Logs.

## 0.0.33 - 2026-09-08

### Fixed

- Orders completed by the `payment_intent.succeeded` webhook now record Stripe Terminal as their payment method before completion, so the WooCommerce POS per-gateway order status is honoured instead of falling back to "Completed", and refunds route to this gateway. The gateway is deliberately not recorded when a payment merely starts, so an abandoned terminal attempt cannot leave Stripe Terminal on an order that is then paid another way.

## 0.0.32 - 2026-09-05

### Fixed

- Orders now complete from the `payment_intent.succeeded` webhook when they still need payment
- `get_readers` now requires the order context and `validate_service` requires `manage_woocommerce`
- HUF and TWD charge amounts now use two decimal places
- The webhook completes an order only for the intent recorded for the current Terminal attempt and only when its amount and currency equal the order total; a stale charge webhook no longer overwrites the recorded intent
- The status poll still answers once the webhook has completed the order, so the checkout redirects instead of timing out; the classic checkout page no longer shows an error before an order exists
- `Logger::log()` accepts a per-call severity, so warnings and errors are recorded at their own level

## 0.0.31 - 2026-09-05

### Fixed

- The `charge.succeeded` webhook handler could never run: it called `Settings::get_secret_key()`, a method that does not exist, so PHP raised a fatal error before the handler reached its own error handling. It now uses `Settings::get_api_key()` like every other Stripe call
- The six terminal REST routes (`connection-token`, `list-locations`, `register-reader`, `create-payment-intent`, `capture-payment-intent`, `attach-payment-method-to-customer`) accepted anonymous requests. They now require `manage_woocommerce` (terminal management) or `publish_shop_orders` (payment intents). The `webhook` route is unchanged; it is authenticated by the Stripe signature check

## 0.0.30 - 2026-09-02

### Fixed

- Stop rejecting non-USD orders with "Currency X is not supported by Stripe Terminal" when the Stripe account lookup fails. The currency check compared the order currency against the account's registered country, but silently assumed a US account whenever `Account::retrieve` failed (typically a restricted API key without the Account read permission), so every EUR/GBP/etc. payment was blocked before Stripe was asked. The check is now skipped when the country is unknown and Stripe validates the currency itself
- Re-check the account country with Stripe before rejecting a currency that a cached country would not support, so a rotated key or a moved account cannot leave a stale seven-day cache blocking payments
- The rejection message now names the account country ("…for a Stripe account registered in US"), and the log records why the country lookup failed (exception, key type) and which country and currencies were resolved, so the next step is visible without guesswork
- Remove dead currency-code branches from the country-to-currency table

## 0.0.29 - 2026-09-01

### Fixed

- On-reader tips (WisePOS E and other smart readers) are now written back to the WooCommerce order as a non-taxable "Tip" fee line, so the order total and POS receipt match the amount charged to the card. Previously the tip was charged by Stripe but never recorded on the order
- Remove a duplicate `CurrencyConverter.php` tracked under two case-variant paths, which broke local git operations on macOS and skewed coverage reporting

## 0.0.28 - 2026-08-17

### Added

- Add WooCommerce admin refund support for Stripe Terminal payments

### Security

- Harden the capture-payment-intent endpoint: payment metadata (charge ID, live/test mode) is now derived from the payment intent retrieved server-side from Stripe and must belong to the given order, instead of trusting client-supplied JSON

## 0.0.27 - 2026-08-07

### Changed

- Reduce Stripe API round-trips before reader dispatch by caching the account country, dispatching before reader-state recovery, and skipping fresh-order status scans
- Add explicit, filterable Stripe API timeouts: 10s connect everywhere, 30s for read-only calls; reader commands keep the full 80s so a dispatch is never aborted while Stripe is delivering it to the reader

### Added

- Add click-path timing diagnostics to WooCommerce logs, and show the payment timing breakdown (create intent / reader dispatch) in the on-page terminal log the cashier can see
- Experimental "Reader Keep-Warm" gateway setting (off by default): a zero-total display ping exercises the reader's command channel when a POS order is created, periodically while the POS is active, and when the payment page connects a reader — so idle readers don't greet the first payment with a stale connection. Off by default because a display command sent mid-payment replaces the payment on the reader (verified against Stripe's API); guards suppress warms around dispatches but the race cannot be fully closed, so avoid enabling it when multiple registers share one reader

### Fixed

- Prevent overlapping payment-status polls when Stripe responses are slow

## 0.0.26 - 2026-07-15

### Added

- WooCommerce Blocks checkout support: Stripe Terminal appears when the web-checkout setting is enabled (requires WordPress 6.6+ for the Blocks JSX runtime; older WP installs keep classic/POS Terminal and simply omit Terminal from Blocks checkout)
- After Place order on Blocks (or classic) checkout, customers are redirected to the classic order-pay page to complete payment on the reader

### Fixed

- Classic shortcode main checkout no longer dead-ends with a missing order ID when Stripe Terminal is selected — Place order now redirects to order-pay for Terminal collection


## 0.0.25 - 2026-07-10

### Fixed

- Recover duplicate paid Stripe Terminal submissions through the normal POS order-received flow so checkout can finish its receipt handoff instead of showing an already-paid error

## 0.0.24 - 2026-05-14

### Fixed

- Allow desktop POS terminal payment requests to authenticate with the WooCommerce order key when no WordPress admin nonce session is available
- Include order-scoped authentication data when verifying reader pickup status so desktop POS polling does not depend on WP Admin cookies

## 0.0.23 - 2026-05-14

### Fixed

- Stop treating stale Stripe Terminal `last_seen_at` timestamps as a hard failure before dispatching payments to a reader
- Keep POS payment polling active when reader pickup verification is inconclusive so valid in-progress payments are not cancelled prematurely

## 0.0.22 - 2026-05-01

### Fixed

- Clear stale in-progress reader actions for previous payment intents before sending a new payment to the terminal
- Add explicit force-clear recovery for stale Terminal reader actions with expected PaymentIntent verification
- Add signed POS payment tokens so desktop/JWT checkout flows do not depend on WordPress cookie nonces
- Allow Stripe restricted API key prefixes and mask saved API keys in settings
- Prevent declined or non-succeeded Terminal PaymentIntents from reporting order payment success

## 0.0.21 - 2026-05-01

### Fixed

- Generate Stripe Terminal AJAX nonces for the POS cashier on POS order-pay requests so terminal payments are no longer rejected before reaching Stripe
- Replace generic nonce failures with actionable missing/expired security token messages

## 0.0.20 - 2026-04-28

### Fixed

- Recalculate Stripe Terminal PaymentIntent amounts from the current order total so POS checkout retries after cart edits do not send stale totals to the reader

## 0.0.19 - 2026-04-22

### Changed

- Bump the plugin version to `0.0.19` for the next release

## 0.0.18 - 2026-04-21

### Changed

- Add a GitHub `Update URI` header so WordPress can identify the plugin for custom update checks
- Bump the plugin version to `0.0.18` for the update metadata release

## 0.0.17 - 2026-03-04

### Added

- MOTO (Mail Order/Telephone Order) payment support — merchants can take phone orders by keying card details on compatible readers (S700, S710, WisePOS E)
- Plugin setting to enable/disable MOTO payments under WooCommerce > Settings > Payments > Stripe Terminal
- "Phone Order" toggle on the payment screen, shown only for MOTO-compatible readers
- MOTO payment detection in webhooks with order metadata (`_stripe_terminal_moto`)
- Reader pickup verification — detects when a reader doesn't respond within 15 seconds and shows an actionable error instead of silently timing out

### Fixed

- Readers that go unresponsive after the first payment are now detected within 15 seconds instead of timing out after 5 minutes
- Pre-flight freshness gate blocks payments immediately when the reader hasn't been seen in 120+ seconds

## 0.0.16 - 2026-03-03

### Fixed

- Add description to enable/disable checkbox clarifying it's for web store checkout, not POS

## 0.0.15 - 2026-03-03

### Added

- Pre-flight reader check before processing payment intents — detects stale reader actions and clears them automatically
- Timeout retry logic for S700 reader ER400 errors (reader busy/timeout)
- `cancel_reader_action()` and `get_reader()` methods on StripeTerminalService
- Frontend now passes `reader_id` when cancelling payments for targeted cancellation

### Fixed

- S700 readers could get stuck with stale actions, causing ER400 timeout errors on subsequent payments
- CI: Update POT workflow now has correct permissions to push commits
- CI: E2E tests wait for WordPress setup to complete before running
- CI: Bumped WordPress Docker image to 6.8 for WooCommerce 10.5 compatibility
- CI: Fixed Docker volume permissions for wp-cli setup container

## 0.0.14 - 2026-02-28

### Added

- Card decline detection in POS UI — declines are now detected automatically within 2-4 seconds via payment intent polling, no manual status check needed
- "Try Another Card" and "Cancel Payment" buttons when a card is declined
- `payment_intent.payment_failed` webhook handler with order notes for audit trail
- Guard against stale webhook events overwriting successful payment state
- Comprehensive test suite: 204 PHPUnit unit tests covering CurrencyConverter, StripeErrorHandler, StripeTerminalService, AjaxHandler, Settings, and Logger
- E2E test infrastructure with Docker Compose (WordPress + WooCommerce + MariaDB) and Playwright
- GitHub Actions CI workflow with PHP 7.4/8.0/8.2 matrix and Codecov coverage tracking
- `retry_payment` AJAX handler for re-processing a payment intent on the reader

### Changed

- Updated `stripe/stripe-php` from ^16.0 to ^19.4
- Payment status polling now checks the Stripe payment intent directly for faster decline detection

### Fixed

- Stale polling timeout callbacks could fire during payment retries, incorrectly resetting the UI

## 0.0.13 - 2025-10-07

### Fixed

- Namespace error for WP_Error
- Lint all files for errors

## 0.0.12 - 2025-09-23

### Fixed

- Add `process_payment_intent` step
- Enable `customer_cancellation` for `process_payment_intent`
