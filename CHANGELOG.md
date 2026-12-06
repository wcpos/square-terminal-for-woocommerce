# Changelog

All notable changes to this project are documented in this file. Release notes for each version live in `docs/releases/`.

## [1.0.4] - 2026-12-06

An urgent fix release for 1.0.3, for WCPOS 2.0. A connection Square refused to renew no longer stops Terminal payments while its access token still works.

### Fixed

- In 1.0.3, any refusal from Square to renew the connection ended it at once and threw away an access token that still had up to seven days to run, so every Terminal payment failed from that moment. The connection now ends only when Square says the grant itself has expired or been revoked (`ACCESS_TOKEN_EXPIRED`, `ACCESS_TOKEN_REVOKED`), or when the stored access token has already expired. Any other refusal keeps the working token, logs the HTTP status and Square's error code, and tries again 15 minutes later.
- The payment on which a renewal was refused went to Square with an empty token and failed with a generic error. The renewal now runs before the connection is checked, so the till gets the reconnect message instead.

### Added

- When Square refuses a renewal but the token still works, users who can manage WooCommerce see a notice in WP Admin: "Square refused to renew the connection (HTTP …, …). Terminal payments keep working until the current access token expires on …. Reconnect before then.", with a Reconnect link. It goes away after the next successful renewal or a reconnect.

### Changed

- When the connection has ended, the reader list, a new checkout and a refund now answer HTTP 422 instead of 409, so WCPOS ends that payment attempt and shows the cashier "The Square connection has expired, so Terminal payments cannot be taken. Ask a store manager to reconnect Square." A checkout already on a Terminal still stays pending, not failed.
- The gateway recognises a POS request through WCPOS's `wcpos_request()` instead of the deprecated `woocommerce_pos_request()` alias.

## [1.0.3] - 2026-12-05

A fix release for 1.0.2, for WCPOS 2.0. It keeps a Square connection working by renewing it, says plainly when it has expired, and stops a failed Connect from changing the store's settings.

### Fixed

- The Square access token made by Connect with Square was never renewed, so Terminal payments stopped about 30 days after connecting. The plugin now renews it in the week before it expires, before a request uses it, and once a day from WP-Cron as a backstop. A timeout or a Square server error keeps the working connection and tries again later; only a definite refusal from Square ends it.
- A Connect with Square that failed or was abandoned still switched the store between Sandbox and Production, and changed the Terminal device setting. Both are now saved only after Square has connected.

### Added

- When Square refuses to renew the connection, users who can manage WooCommerce see a notice on every WP Admin screen: "Square connection has expired. Reconnect to take Terminal payments.", with Reconnect and Disconnect buttons. It stays until the store reconnects or disconnects. A WARNING line goes to the plugin log.
- While the connection is expired, the till says "The Square connection has expired, so Terminal payments cannot be taken. Ask a store manager to reconnect Square." Nothing is sent to Square: no reader list, checkout, cancel or refund. A checkout already on a Terminal stays pending, not failed.
- A Disconnect button next to Reconnect in the plugin settings.

### Changed

- An expired connection no longer falls back to a manually entered access token. Only Disconnect hands over to a manual token.

### Upgrade

Stores that connected with Connect with Square before about 5 September 2026 hold a connection Square will no longer renew. After updating, they see the expired notice and must click Reconnect once.

## [1.0.2] - 2026-12-02

A fix release for 1.0.1, for WCPOS 2.0. It makes a Terminal that is paired but not connected to Square visible before and after a refused payment.

### Fixed

- A Square device code can read as paired even though its Terminal never connected to Square for Terminal API payments. Square then refuses every payment sent to it. The reader list in WCPOS and the WCPOS Pro panel now labels such a Terminal "Not connected to Square". The label is a warning only: the Terminal stays listed and selectable. If Square cannot be asked, nothing is labelled. "Check readers" in the plugin settings flags the same Terminals and counts them.
- When Square refuses a payment because the Terminal isn't connected, the cashier now sees "This terminal isn't connected to Square. Use another terminal or payment method and ask a manager to re-pair it." The steps for a manager go to the plugin log, the error detail and, on the plugin's own payment panel, the order's payment log.

### Added

- A dismissible WP Admin warning, shown to users who can manage WooCommerce, names each Terminal Square refused this way and links to Create Device Code. It clears itself after a week.

### Changed

- Create Device Code with no name now picks the first unused name in "<store> Terminal", "<store> Terminal 2", "<store> Terminal 3", … for the location, so several Terminals no longer share one name.

## [1.0.1] - 2026-12-02

A fix release for 1.0.0, for WCPOS 2.0.

### Fixed

- When Square refused a new Terminal checkout outright, the POS took the refusal for a lost connection: it sent the payment again for five minutes, showed "Connection unstable", and never showed Square's reason. The payment now stops at once and shows why. When Square no longer authorizes the terminal for the connected Square account, the message says to sign out on the terminal and pair it again with a new device code from the plugin settings.
- A payment returned from the Square Point of Sale app now completes an order only when the returned transaction names that order. A transaction that names a different order is refused and nothing is recorded on the order. A transaction that names no order is recorded, and the order is put on hold for a check in the Square Dashboard. The payment note is matched the way the hand-off writes it.
- An order reloaded while on hold for a Square Dashboard check now says so.

### Changed

- Moving an order back to Pending payment by hand now clears a Square Point of Sale app hold on it, so the app button works again. The order note records who cleared the hold and names the Square transaction. It asks staff to check that transaction, and to refund it in Square if it took money, before taking payment again. Moving the order to any other status, cancelled included, keeps the hold. Only a user who can edit shop orders clears it.

## [1.0.0]

The stable release of 1.0.0-beta1, for WCPOS 2.0, with the fixes below. The rest of the changes are listed under 1.0.0-beta1.

### Fixed

- Under WCPOS Pro's panel, the settings screen showed the old webhook URL, and "Verified" counted deliveries Pro never sees. It now shows Pro's URL and counts only deliveries signed for it. After upgrading, change your Square webhook subscription to the URL the settings screen shows, and save that subscription's signature key here.
- Checkouts started from WCPOS Pro's panel ignored "Skip receipt screen" and "Collect signature". They now follow both settings.
- A refund Square answered as pending was never checked again, so a later rejection went unnoticed. WCPOS Pro's refund sweep now reads it until Square completes or rejects it, and the order note no longer calls it confirmed.
- An order whose Square checkout was never confirmed before the upgrade could be charged again from WCPOS Pro's panel. The panel now waits an hour from that attempt, then opens with an order note telling staff to check the Square dashboard.
- When Square did not answer a checkout started from WCPOS Pro's panel and Environment was switched before it was asked again, the plugin asked the other Square account, so a checkout the customer could still pay was never found. It now asks again in the environment the checkout was started in.
- In sandbox, WCPOS Pro's panel listed no readers, because Square's sandbox has no paired devices. It now lists Square's five sandbox test devices, as the old panel did.
- A payment started from the POS could put a second checkout on a Terminal while one the old payment page started was still open or never confirmed by Square. The POS now refuses that payment and tells staff what to check first.
- When Square's answer to a new Terminal checkout was lost, the order stayed held with no way to learn whether the checkout existed. The background check now asks Square for that checkout and records it, or closes the attempt with an order note when Square has none.
- After upgrading, a Terminal checkout the old payment page left open was handed to WCPOS Pro in whichever environment the settings named that day, so if Environment had been switched since, Pro checked and cancelled it in the wrong Square account. Pro now gets the environment the checkout was made in; for a checkout from before this was recorded, the plugin first asks Square in the current environment and, if the checkout is not there, the payment page tells staff to check the Square dashboard.

## [1.0.0-beta1] - 2026-11-02

First beta of 1.0.0, for the WCPOS 2.0 beta. The extension now runs on WCPOS Pro 2.0's shared payments base and requires WCPOS Pro 2.0.0 or later.

### Added

- **A server adapter for the WCPOS Pro 2.0 payments base.** With Pro 2.0 active, the plugin registers `Square_Server_Provider`, so the POS app drives a paired Square Terminal through Pro's ledger: a checkout per ledger row (the row id is Square's idempotency key), polling, cancellation, signed `terminal.checkout.updated` webhooks on Pro's route, and refunds through Square's Refunds API. Pro's provider conformance suite runs against the real adapter over a scripted Square in CI, with the transcripts committed. Without a compatible Pro the plugin behaves as before.
- **Refund requests Square does not answer are asked about again** under the same idempotency key, saved on the refund record before the request, until Square confirms the refund or staff are told to check the Square dashboard. No second refund can result from a lost answer. A payment Square has approved but not completed on a checkout that already ended is treated as money that may still arrive, never as a cancellation.

- **The POS order-pay page runs through WCPOS Pro's shared panel** when the collection method is a paired Terminal, driving the same adapter; refunds of a payment Pro's ledger holds go through Pro to Square's Refunds API (the gateway now declares refund support). A checkout the old panel left live on an unpaid order is adopted into Pro's ledger on upgrade and when Pro's panel renders that order; while Pro's row is live the old panel's actions answer 409 (its script stops and asks for a reload), the old webhook, sweep and status check leave the checkout alone, and once Pro's leg ends without money they act again. With the Square Point of Sale app hand-off selected the plugin keeps its own panel; a live Pro row on an order still blocks an old-panel start there, and a POS app transaction returned for an order already paid is noted on the order.

### Changed

- **WooCommerce POS Pro 2.0 is required.** Without a compatible Pro the plugin shows an admin notice and registers nothing (no gateway, AJAX, webhook route or sweeper). Activation records the requirement for Pro's own notice.
- **The gateway is POS-only.** It is available on POS requests and, to users who may run the POS, on the order-pay page when POS → Settings → Checkout has it switched on; it is never offered on the shop's checkout. The "Enable Square Terminal for web checkout" checkbox is gone, and a value saved for it before the upgrade counts for nothing. The cashier assets load on the order-pay page and the POS's checkout route only.
- The old webhook route acknowledges (202) a verified delivery whose reference is not this plugin's, instead of refusing it (400), so Square does not retry a Pro checkout's event against it.
- The Square SDK client can be replaced through the `sqtwc_square_http_client` filter (tests script Square through it), and `SquareClientFactory::create()` accepts further SDK options.
- `SquareTerminalAdapter` normalizes the card details, receipt number and reference of a payment, and the device of a checkout, and gains `refund_payment()`.

## [0.8.7] - 2026-10-02

### Fixed

- **A paid order could get a false "Refund may be required" note.** With WooCommerce's HPOS data caching on, WooCommerce clears an order's cached meta only when its cached row was deleted successfully. If a persistent object cache had already expired the row entry, the reload added in 0.8.6 read the paid order with its old meta. A webhook or background sweep that had waited then treated the one real payment as a second capture. The order was not completed twice. The plugin now clears the order's meta cache itself.

## [0.8.6] - 2026-10-01

### Fixed

- **An order could be completed twice, reducing stock twice.** The Square webhook, the payment screen's status check, the background sweep and the Square POS app return each wait on a per-order lock and then re-read the order. That re-read returned the copy the request had loaded before it waited, so a request that waited while another one completed the order still saw it unpaid. It completed the order again, and WooCommerce reduced stock and sent its paid-order hooks a second time. Inside the lock, the order is now read with the post and HPOS order caches cleared and its meta read again from the database.

## [0.8.5] - 2026-10-01

### Fixed

- **The gateway had no title outside the WooCommerce Payments screen.** The gateway set only its admin `method_title` and never the public `title` and `description` properties that WooCommerce reads for `get_title()`, the REST API, order payment-method titles and the WooCommerce POS gateway list. The Payments screen falls back to `method_title`, so the gateway looked fine there while showing up in POS → Settings → Checkout as an unnamed row with only the ID `sqtwc`. Both properties are now set from the method title and description.

## [0.8.4] - 2026-10-01

### Fixed

- **The device chooser and Square Reader checklist rendered in the 200px label column of the settings page.** Both rows span the settings table with a `colspan`, but their cell also carried WooCommerce's `forminp` class, which WooCommerce's admin stylesheet sets to `display: block`. A block is no longer a table cell, so the browser ignored the colspan and laid the whole section out in the first column, wrapping the headline and clipping the card text. The cells now use the plugin's own class, so they span the full row as intended.

## [0.8.3] - 2026-09-23

### Fixed

- **The one-time reconciliation seed queued every order on stores using classic order storage.** The first payment sweep after the reconciliation index was introduced asks WooCommerce for the orders with an unfinished or detached Square checkout, but stores that keep orders in the posts table ignore that filter (WooCommerce only logs a debug notice). The seed therefore loaded every order and refund in the store in one request and queued them all, so genuine stale checkouts waited behind a backlog that drains at 25 orders every ten minutes. The filter is now handed to the posts store through its own query hook, the seed asks for orders only, and it fetches ids instead of full order objects. Stores on High-Performance Order Storage were not affected.

## [0.8.2] - 2026-09-08

### Fixed

- **POS orders paid with Square ignored the per-gateway order status.** WooCommerce POS picks the status for a paid order from the gateway recorded on the order, but a Square payment is created and completed over AJAX, the webhook, the sweep or the Square POS app callback, never through the WooCommerce pay form that records the chosen gateway. The order kept an empty or default (cash) payment method, so the POS fell back to "Completed" whatever was configured for Square Terminal under POS → Settings → Checkout. The gateway is now recorded on the order just before it is marked paid. It is deliberately not recorded when a checkout merely starts, so a failed, cancelled or detached attempt cannot leave Square Terminal on an order that is then paid another way.

## [0.8.1] - 2026-07-24

### Fixed

- **The Square POS app now opens from a framed payment page.** Browsers refuse to launch an external protocol from a subframe, so the `intent:` (Android) and `square-commerce-v1:` (iOS) handoff was silently dropped when the payment fields rendered inside an iframe — the status sat at "Opening Square Point of Sale…" forever. The handoff now drives the top frame when it is same-origin, and otherwise clicks a `target="_top"` anchor to carry the tap out of the frame.
- **Silent handoff failures are reported.** If the Square app does not come to the foreground within 2.5 seconds, the page says so and re-enables the button instead of leaving the cashier stuck.
- **WooCommerce's "Pay for order" button no longer competes with the handoff.** It never completed a payment for this gateway — it reloaded the order-pay page and wiped the status. It is hidden while Square is selected and restored when another payment method is chosen.

### Added

- **Cashier debug log for the Square POS handoff.** Behind the existing checkout debug logs setting, Reader mode now records platform, user agent, frame state, navigation route, returned callback parameters, and the handoff URL with the order key redacted, for cashiers to copy and send to support.

### Changed

- **Clearer Square POS payment panel.** Status messages use the same severity colours and busy spinner as Terminal mode, the handoff button is styled as a real primary action instead of using wp-admin classes that do nothing on the storefront, and the redundant heading and nested card border were removed.

## [0.8.0] - 2026-07-23

### Added

- **Square Point of Sale app handoff.** Merchants can choose a mobile handoff collection method that opens the Square POS app on Android or iOS for card payment with a connected Square Reader. The public browser callback requires the WooCommerce order key, resolves the returned Square Order ID through Square's Orders and Payments APIs, and completes the WooCommerce order only from server-verified completed payments. POS app handoff is production-only and does not support Square Sandbox.

### Changed

- **Guided Square device setup.** The settings page now uses device cards, progressive disclosure, and a five-step checklist to guide merchants through Square Reader setup.

### Fixed

- **Malformed application IDs fail closed.** A saved application ID that does not match Square's production format (`sq0idp-` plus 22 characters) disables the handoff button with a clear settings message instead of launching the Square app into an error.

## [0.7.1] - 2026-07-22

### Fixed

- **WCPOS Terminal checkouts no longer fail with “Invalid nonce.”** WCPOS renders the order-pay page as the customer but submits payment AJAX as the cashier, so a normal WordPress nonce is tied to the wrong user. Payment actions now accept the existing order key or signed payment token as the durable order-scoped credential; capability-only requests still require a valid nonce, and empty order keys are rejected.

## [0.7.0] - 2026-07-22

### Changed

- **The webhook URL is now readable and copyable.** It was shown in a box too narrow to display it, leaving merchants to scroll inside the field and select it by hand. It now takes the full width of the column with a **Copy** button beside it.
- **Less text on the settings screen.** Descriptions state what a field is; the guide states how to use it. Every section links to the [documentation](https://docs.wcpos.com/payment/gateways/square-terminal) instead of repeating it inline, and tests cap the length of each description and of the webhook row so the verbosity cannot creep back.

## [0.6.1] - 2026-07-22

### Fixed

- **Connecting now uses the environment selected on screen.** Connect is a link, so an unsaved Environment change was ignored and the saved value was used instead — meaning a merchant who selected Production and pressed Connect could silently authorize the sandbox application. The 0.6.0 layout made this more likely by placing the choice directly above the button. The selected value is now carried to the connect action and saved, and the button names the environment it will use.
- Webhook health no longer survives a change of environment, webhook URL, or signature key. A delivery verified under a previous configuration was still reported as working under the new one, masking exactly the broken setup the row exists to reveal.

## [0.6.0] - 2026-07-22

### Changed

- **The settings screen is reorganised around setting the plugin up.** Connect to Square now appears near the top, above the fields it makes unnecessary — previously the screen asked for an access token before offering the button that replaces it. Fields are grouped as Square account, Terminal, and Checkout behaviour, and manual credentials and webhook plumbing moved into a collapsed **Advanced settings** section.
- **Webhooks report whether they are working** instead of asking for a URL. The plugin serves the webhook route, so it knows the URL: it is now shown read-only to copy into Square rather than typed. The row reports when a signature-verified webhook last arrived, or names the Webhook Signature Key when none has — a key mismatch looks exactly like an absence of verified deliveries. Only verified deliveries are recorded, since the route is public and an unauthenticated caller must not be able to write the health state. A URL override remains under Advanced for sites whose public URL differs from the one WordPress derives.
- The Enable setting refers to **WCPOS** rather than "WooCommerce POS".

### Fixed

- Webhook signature verification no longer depends on the merchant having typed the notification URL correctly. It defaults to the route the plugin actually serves, so verification works without configuration; a mismatch previously broke verification silently, because Square signs each webhook over that exact URL.

## [0.5.0] - 2026-07-22

### Added

- **Connect to Square.** Authorize the site with Square instead of creating a Square application and pasting an access token. Uses the PKCE authorization-code flow: this site performs the token exchange itself and is the only holder of the resulting tokens. A fixed endpoint on wcpos.com receives the callback — Square permits one registered redirect URL per application — but it holds no application secret and never receives a token, because the PKCE code verifier never leaves this site.
- A lapsed authorization now says so. Square's PKCE refresh tokens are single use and expire after 90 days, so a rotation that cannot be completed clears the credentials rather than retrying a spent token; the settings screen reports that reconnection is required instead of silently reverting to a disconnected state.

### Changed

- The **Enable** setting is now **Enable/Disable**, and says it governs web checkout only. WooCommerce POS uses the gateway once it is configured whether or not it is enabled here, and the previous wording implied otherwise. Matches the Stripe and SumUp Terminal plugins.

### Notes

- Manually configured access tokens continue to work exactly as before, and take effect whenever the site is not connected. An OAuth connection is used only for the environment it was authorized against, so a sandbox connection can never authorize production requests.

## [0.4.1] - 2026-07-22

### Fixed

- Corrected misleading wording in the reader list. Square's Devices API only reports Terminals that have been set up for Terminal API use — a Terminal running Square POS is invisible to it until it has been paired with a device code. The 0.4.0 wording implied Terminals paired by any means would be listed, so an empty list looked like a fault rather than the expected state before pairing.
- Device discovery is resolved once per request. WooCommerce builds the localized payment data several times per page render, so each render produced several duplicate cache reads and log entries, drowning the useful entries during setup.

## [0.4.0] - 2026-07-22

### Added

- **Check for readers** on the gateway settings screen. Lists Terminals paired through this plugin (selectable at checkout) alongside Terminals Square reports on the account that were paired elsewhere (informational). A Terminal paired outside this plugin cannot be selected for checkouts until it is paired here, and the list now says so instead of simply appearing empty.
- Environment and Location ID are pre-filled from the official WooCommerce Square plugin when it is configured. Only those two non-secret values are read — access and refresh tokens are never read, copied, stored, or logged, and the field description says so. Values populate the form and are not stored until saved; a value you have already saved always wins.

### Fixed

- Device discovery now logs every outcome — skipped, served from cache, or completed with a count — not only failures. Previously a check that ran and found nothing was indistinguishable in the logs from a check that never ran, which made an empty device selector impossible to diagnose.

## [0.3.1] - 2026-07-22

### Fixed

- **No Square API call has ever succeeded from a distributed build.** The Square SDK locates an HTTP client through `php-http/discovery`, which searches for well-known class names — php-scoper rewrites those names, and no concrete PSR-18 client was in the dependency tree at all. Every request threw `NotFoundException` before it was sent, surfacing as "Unable to reach Square". A PSR-18 client is now a runtime dependency and is passed to the SDK explicitly, bypassing discovery. Affects Terminal payments, device discovery, and settings validation alike.
- The scoped-vendor autoloader used a hand-maintained namespace map, so a newly added dependency was silently unloadable in the built plugin. It is now generated from Composer's own autoload data and the build fails if the result cannot load the SDK and its HTTP client.
- Square failures were logged with the error code and HTTP status redacted, because the log redactor matched any key containing `code` — including `error_code` and `status_code`. Diagnostic fields are no longer redacted; Terminal pairing codes still are.
- Removed the duplicate webhook URL input from the Terminal pairing row, which repeated the Webhook Notification URL setting shown directly above it.
- Square requests now use a bounded 10-second timeout.
- Updated `symfony/http-foundation` to clear CVE-2026-48736.

## [0.3.0] - 2026-07-21

### Added

- Production Terminal discovery: the device selector is populated from paired Square Device Codes for the configured location, replacing the manual device-ID entry that production installs previously required. Results are cached for five minutes and fall back to the last known good list if Square is unreachable.
- Terminal pairing controls on the gateway settings screen: **Create Device Code** returns a pairing code to enter on the Terminal, and **Validate Settings** verifies the configured credentials and location against Square. Both act on the values currently shown in the form.

### Fixed

- The **Create Device Code** and **Validate Settings** buttons had no registered handlers and did nothing when clicked.

## [0.2.2] - 2026-07-21

### Fixed

- Render the Square Terminal device selector and payment controls on WCPOS/order-pay checkouts while keeping the interactive controls hidden before standard checkout creates an order.

## [0.2.1] - 2026-07-16

### Fixed

- Block new Terminal checkouts while an unresolved partial capture exists; payment IDs and collected/tip totals are now append-only so no capture is dropped from the record.
- Keep attempts resumable on indeterminate create responses and `IDEMPOTENCY_KEY_REUSED`; resume replays the persisted original create payload (`_sqtwc_attempt_request`) verbatim.
- Replace sweeper meta-query discovery with an explicit `sqtwc_pending_reconciliation` index (oldest-first, storage-agnostic, starvation-free); delete abandoned-checkout meta when empty.
- Owner-token option-fallback locks with atomic owner-checked release and a 300-second lease.

## [0.2.0] - 2026-07-16

### Added

- `CheckoutReconciler`: a single server-verified reconciliation path for webhook, polling, and cancellation state, with attempt correlation, `updated_at` monotonicity, and Payment-object verification (actual collected and tip amounts persisted).
- Status polling endpoint (`sqtwc_get_terminal_status`) with a 5-second Square-fetch throttle and forced-read bypass; returns POS-aware thank-you redirects when paid.
- Detach action for offline/unresponsive terminals: releases the order for another payment method while the abandoned checkout remains reconciled in the background.
- Full cashier frontend: chained polling with capped backoff, button state machine, resume-after-reload, accessible live status region, sandbox test-device selector, optional bounded debug log panel.
- `SquareErrorMapper`: Square error taxonomy mapped to retriability and cashier-safe messages; single retry with the same idempotency key on transient failures.
- Terminal checkout options: explicit 5-minute `deadline_duration`, order note, `skip_receipt_screen` and `collect_signature` settings.
- Attempt-scoped order meta schema with attempt history and capped payment log / webhook event dedup lists.
- Ten-minute payment reconciliation sweeper for stale active checkouts and every detached checkout, with bounded batches and per-order error isolation.
- Atomic per-order mutation locks across checkout creation, polling, cancellation, detach, webhook, order-status, and background reconciliation paths.
- CI: test workflow (PHP 8.1/8.4 + Node) and release workflow (version-gated GitHub release with scoped-vendor plugin ZIP).
- Best-in-class update spec and sibling-plugin/Square-API research under `docs/`.

### Changed

- Webhook handler routes all `terminal.checkout.updated` events through the reconciler (all statuses, not just `COMPLETED`), and returns HTTP 500 on transient processing failures so Square retries delivery.
- Checkout creation recomputes the amount from the order server-side, guards against duplicate starts, and handles the `TIMED_OUT`-boundary race by verifying payments before honoring a cancellation.
- Cancellation is fetch → cancel → refetch: a payment completed during cancellation completes the order instead of reporting an error.
- Cancel/detach requests require matching `checkout_id` and `device_id` (compare-before-cancel).
- Under-collected Terminal payments no longer complete the WooCommerce order: verified payment metadata is retained, the order is placed on hold, and the cashier is told to verify the payment in Square Dashboard.
- Any additional Square capture on an already-paid order now adds a prominent order note, logs an error, and appends the payment IDs to duplicate-payment metadata for refund review.
- Attempt correlation now relies on checkout identity plus Square's `updated_at` monotonicity; local and Square clock skew can no longer reject a matching checkout.

## [0.1.0] - 2026-06-05

### Added

- Initial Square Terminal gateway: Terminal checkout create/cancel, webhook signature verification with event dedup, device-code pairing adapter, POS order access model, redacting logger.
