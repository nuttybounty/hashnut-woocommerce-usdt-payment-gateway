=== HashNut Crypto for WooCommerce ===
Contributors: hashnut
Tags: crypto, usdt, usdc, stablecoin, payments
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.3.7
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept stablecoin payments (such as USDT and USDC) in WooCommerce through HashNut, a non-custodial crypto payments service.

== Description ==

Buyers choose "Pay with crypto (stablecoins)" at checkout, pay on the HashNut payment page (wallet or QR code), and are sent back to your store. Orders update automatically from HashNut webhooks.

* Currencies, networks and ways to pay are the ones you enable in HashNut (Developers → Checkout for API orders). The payment window is set in HashNut → Settings → Payments. The plugin only needs your keys and an exchange rate.
* Works with the classic checkout and the Cart/Checkout blocks. Compatible with High-Performance Order Storage.
* Uses its own names (gateway id hashnut_crypto, REST route hashnut-crypto/v1/webhook), so it can run next to the older "HashNut Payment Gateway for WooCommerce" plugin. You'll see a notice while both are enabled.
* Works on managed hosts such as WordPress.com: only WordPress HTTP calls, the REST API and WP-Cron, no server cron jobs or server access needed.
* Store currency USD (1:1), NGN, or any other currency HashNut has a rate for (most national currencies; see the WooCommerce docs for the list). Other currencies use HashNut's rate from Wise, CoinGecko and Coinbase (at least two sources within 3%); when there's no reliable rate, HashNut is hidden at checkout and the settings say so. NGN totals are converted to US dollars with a market rate (USDT/NGN from HashNut's rate service, which uses the Nigerian market rate (what USDT sells for on Quidax and Luno) and checks it against the international reference from CoinGecko and Coinbase every minute; if HashNut can't be reached, the plugin asks those sources itself), your +/- adjustment, and a fallback rate. Or use a manual rate only. USDT and USDC both count 1:1 with USD. Every order records the rate, its source and time.
* The buyer sees the amount in USD at checkout and picks the stablecoin and network on the HashNut page. Order notes show what was actually paid, for example "12.50 USDC on Solana".
* Paid → Processing. Partly paid → On hold. Expired or canceled → Cancelled. Paid after the order was cancelled → On hold, with a note to check stock and process or refund it by hand. Late payments, overpayments and payments that need review are noted on the order.
* Refunds: HashNut never holds your money, so refunds are sent from the HashNut dashboard. The plugin adds a note for each refund and marks the order Refunded when it is fully refunded.

== Installation ==

1. Upload the plugin and activate it (WooCommerce must be active).
2. WooCommerce → Settings → Payments → HashNut Crypto.
3. Enter your secret key (HashNut → Developers → API keys) and the API base URL.
4. Copy the Webhook URL shown on the settings page (the site must be publicly reachable, not in "coming soon" mode, for webhooks to arrive) into HashNut → Developers → Webhooks, then paste the signing secret back into the plugin.
5. Set the exchange rate options and enable the gateway.
6. In HashNut, choose the currencies and networks buyers can use (Developers → Checkout for API orders) and the payment window (Settings → Payments).

== External services ==

This plugin connects to the services below. Nothing is sent until you enter a HashNut secret key. No buyer names, email addresses, phone numbers or postal addresses are sent to any of them.

= HashNut (payments) =

HashNut is the non-custodial payment service this plugin connects your store to (https://hashnut.com). The plugin calls the HashNut API at the "API base URL" in the settings (default https://api.hashnut.com/lite).

* When a buyer places an order with "Pay with crypto": creates a HashNut payment with the store order number, the amount in US dollars, the store currency and order total, the exchange rate with its source and time, your store's domain, and the return and checkout URLs. Your secret key is sent in the Authorization header.
* While an order is pending (on the order-received page, and every 5 minutes for up to 24 hours via WP-Cron): reads that payment's status.
* When an unpaid store order is cancelled, or the buyer starts the payment again with a different total: cancels the old HashNut payment.
* After you activate or update the plugin, or save its settings: one read-only request (the latest payment, with your secret key) so the HashNut dashboard shows your store as connected. The request's User-Agent contains the plugin version and your site address.
* HashNut sends webhooks to your site (REST route hashnut-crypto/v1/webhook); the plugin checks each one's signature with your webhook signing secret.

HashNut Terms of Use: https://hashnut.com/compliance/terms-of-use/
HashNut Privacy Policy: https://hashnut.com/compliance/privacy-policy/

= HashNut rate service =

Only for NGN stores with "Market rate" selected: reads the USDT/NGN rate from {API base URL}/v1/rates/usdt-ngn (no key and no store or buyer data is sent) when a buyer checks out and when the settings page shows the current rate, at most about every 5 minutes. Same terms and privacy policy as above.

= Exchange-rate sources (fallback only) =

Only for NGN stores with "Market rate" selected, and only when HashNut's rate service can't be reached. The plugin then reads public prices itself. Nothing is sent except the request for the price (your server's IP address and a User-Agent with the plugin version are visible to these services, as with any web request).

* Quidax: https://openapi.quidax.io (USDT/NGN market price). Terms: https://www.quidax.io/legal/terms-of-use; Privacy: https://www.quidax.io/c/privacy-policy/
* Luno: https://api.luno.com (USDT/NGN market price). Terms: https://www.luno.com/legal/terms-of-use; Privacy: https://www.luno.com/legal/privacy
* CoinGecko: https://api.coingecko.com (international USDT price, safety check). Terms: https://www.coingecko.com/en/terms; Privacy: https://www.coingecko.com/en/privacy
* Coinbase: https://api.coinbase.com (international USDT price, safety check). Terms: https://www.coinbase.com/legal/user_agreement; Privacy: https://www.coinbase.com/legal/privacy

== Frequently Asked Questions ==

= Does HashNut hold my money? =

No. Buyers pay straight to receiving addresses you control. HashNut never holds funds or private keys.

= Which coins and networks are supported? =

USDT and USDC on Ethereum, Polygon, BNB Chain, Tron and Solana, the ones you turn on in HashNut (Developers → Checkout for API orders).

= Do I need a HashNut account? =

Yes. Sign up at https://demo.hashnut.com/start, then follow Apps → WooCommerce → Set up. It creates a key for your store and shows you what to paste into the plugin.

= Can I test without real money? =

Yes. Choose Sandbox in the plugin settings and use a Sandbox key. Sandbox uses test networks and free test tokens.

= How do refunds work? =

Send the refund from the HashNut dashboard (Transactions → Refund). It's paid from your own wallet. The store order is updated automatically. WooCommerce's own Refund button doesn't move crypto.

= My store prices are in naira. What rate is used? =

The Nigerian market rate from HashNut's rate service (what USDT sells for in Nigeria), with your optional adjustment and a fallback rate. Every order records the rate, its source and time.

== Screenshots ==

1. Plugin settings: environment, keys and exchange rate.
2. Checkout: "Pay with crypto (stablecoins)".
3. The HashNut payment page: the buyer picks the currency and network, then pays by wallet or QR code.
4. HashNut dashboard → Apps: your store shows as connected.

== Upgrade Notice ==

= 0.3.7 =
The plugin's internal names now use a longer prefix, as WordPress.org requires. Your settings and existing orders carry over automatically. If your theme uses an hnc_* filter or a .hnc-* CSS class, see the changelog for the new names.

= 0.3.6 =
Stores priced in EUR, JPY, KWD and most other currencies can now take crypto payments. When an order runs out of time while a payment for it is waiting for your review in HashNut, the order goes On hold instead of being cancelled.

= 0.3.5 =
If you change an order (its total or currency) after the buyer started paying, the old payment no longer marks it as paid: the order goes On hold with a note for you to check.

= 0.3.4 =
After you activate, update or save the settings, HashNut's Apps page shows your store as Connected with the new version, so no test order is needed.

= 0.3.3 =
NGN prices now use the Nigerian market rate. If you added an adjustment to make up for the old rate, you can set it back to 0.

= 0.3.2 =
Quidax is no longer used as a rate source. Nothing to change after updating; your settings stay as they are.

= 0.3.1 =
The popup checkout is removed: buyers always go to the HashNut payment page and come back to your store. After updating, check the fallback rate under Exchange rate (it is no longer used after 7 days without a change).

= 0.2.0 =
Buyers now get the currencies, networks and payment window you set in HashNut. Before updating, check HashNut → Developers → Checkout for API orders.

== Changelog ==

= 0.3.7 =
* The plugin's own names now use the `hashnut_wc` prefix (functions, classes, options, order data, filters and CSS classes), as WordPress.org requires. When you update, your settings, exchange rate history and existing orders carry over automatically.
* If your theme or another plugin uses one of the old `hnc_*` filters (for example `hnc_icon`) or a `.hnc-*` CSS class, change it to the new name, for example `hashnut_wc_icon` or `.hashnut-wc-estimate`.
* Uninstalling now also removes the saved last rate for every store currency, not only NGN and USD.
* Text shown in the plugin no longer uses dashes.

= 0.3.6 =
* More store currencies: any currency HashNut has a rate for (GET /v1/rates/currencies), not just NGN and USD. HashNut combines Wise, CoinGecko and Coinbase every minute (at least two within 3%, the last good rate for up to an hour, a jump of more than 10% only after a second check). If HashNut can't be reached, the plugin asks CoinGecko and Coinbase itself with the same 3% rule. When a currency has no rate, HashNut is hidden at checkout and the settings show "Rates for EUR are paused, checking again in a minute". Manual rate and adjustment work for every currency. Stores priced in RUB, BYN, IRR, KPW, SYP or CUP aren't supported (HashNut is hidden at checkout and the settings say so). The settings show the store currency. NGN and USD work exactly as before.
* The plugin's own text, times and numbers are always in English, whatever the site language (for example "20 minutes ago" and "Dec 14, 2026, 9:55 AM" in your site's time zone). HashNut's order notes are now separate from WooCommerce's "Order status changed" notes.
* If a HashNut payment window closes while a payment that may belong to the order is waiting for your review in HashNut (for example two buyers paid the same price at the same time), the order now goes On hold with the note "HashNut received 12.50 USDT. Waiting for you to confirm it in HashNut." It isn't cancelled and its stock isn't released. When you match the payment to this order in HashNut, the order moves to Processing; if you match it to another order, refund it or dismiss it, the order is cancelled as before.

= 0.3.5 =
* Each HashNut payment now remembers what it was started for: the order total and currency at that moment, the USD amount and the rate. If the order's total or currency was changed in the meantime (for example an item was added, or 0.01 more), a payment for the old amount doesn't mark the order as paid. The order goes On hold with a note showing both amounts, and the buyer's "Order received" page says the store will check the order. Orders started with an older version are checked against what HashNut recorded when they were created.
* Exchange rate rules: exactly 3% apart now counts as "within 3%" (average), exactly 10% as "within 10%" (lowest rate), and one source exactly 5% from the last good rate is still used. The checks use whole numbers instead of floating point, the same as the HashNut server.

= 0.3.4 =
* After activation, an update or saving the settings, the plugin checks in with HashNut once (a read-only request with your API key). HashNut's Apps page then shows Connected and the installed version straight away. If HashNut can't be reached, nothing is shown and your store isn't affected.
* Everything else works exactly like 0.3.3.

= 0.3.3 =
* NGN: the rate is now the Nigerian market rate (Quidax, Luno), what USDT actually sells for in Nigeria. The international price (CoinGecko, Coinbase) is only a safety check: a market rate below it, or more than 25% above it, isn't used. Before, buyers paid about 9% more than the goods were worth locally.
* Settings: “Current rate” shows the market rate and the international reference, e.g. “Nigerian market rate 1,492 (Quidax, Luno) · International reference 1,366 (+9.2%)”.
* Your adjustment is never changed. If it isn't 0 when you update, the settings page says once that you may not need it any more.

= 0.3.2 =
* Removed Quidax as a rate source (local-exchange premium made it disagree with the other sources).

= 0.3.1 =
* Checkout always sends the buyer to the HashNut payment page (full-page redirect) and back to "Order received". The popup and the "Checkout display" setting are removed; stores that had chosen the popup now use the redirect. "← Back to {your store}" on the HashNut page still returns to your checkout.
* Exchange rate (NGN) is more reliable: the plugin first uses HashNut's rate service, which checks several sources every minute. If HashNut can't be reached, the plugin asks CoinGecko, Quidax and Coinbase itself. Sources within 3% of each other: average. 3–10% apart: the lowest rate (buyers pay a little more; your store never gets less) and a warning on the settings page. More than 10% apart, or a single source that jumped more than 5%: not used; the last good rate (up to an hour old) is used instead.
* Fallback rate: shows when it was last changed. After 7 days without a change it is no longer used (red warning on the settings page). When it is used, an admin notice is shown and the store admin gets an email (at most one a day). If there's no usable rate at all, HashNut is hidden at checkout and an admin notice says so.
* Each order records the rate, its source (for example hashnut:avg(coingecko,quidax) or fallback) and time, in the order note, the order's details and the HashNut order (shown in the HashNut dashboard).
* "Current rate" shows each source's value, how far apart they are, which rate is used and why.
* The adjustment help text now says exactly what it does: −2 lowers the rate by 2%, so buyers pay about 2% more.
* Fixed: after updating from 0.2.0 or 0.3.0, "No webhooks from HashNut in the last 24 hours" could appear although webhooks were working. Only orders created after the update count now.

= 0.3.0 =
* Popup checkout (new default, setting "Checkout display"): the HashNut payment page opens on top of your checkout instead of a redirect. Closing it brings the buyer back to the checkout with the cart intact; placing the order again reuses the same HashNut payment. When the page reports a payment, the plugin checks with HashNut before going to the order-received page. Works with the classic checkout and the checkout block. Choose "Redirect" to keep the old behaviour.
* The HashNut page shows "← Back to {your store}" that returns to your checkout (the plugin sends your checkout URL as cancel_url).
* If the buyer may already have sent money (QR address shown or wallet payment started), closing the popup or leaving asks first.
* Exact-amount payments: when HashNut sends payment.needs_review, each possible order gets a note (its status doesn't change). Confirm the payment in HashNut → Unclaimed.
* When a buyer was asked to send an exact amount (for example 29.0037 USDT), the order note shows the amount due and the extra digits.
* Background check: every 5 minutes (WP-Cron) the plugin asks HashNut about orders from the last 24 hours that are still Pending payment or On hold, in case a webhook didn't arrive (for example a wrong webhook URL or a firewall, and the buyer closed the page).
* The settings page shows when the last webhook arrived (or Never). If you had orders but no webhook arrived in the last 24 hours, an admin notice asks you to check the webhook URL and signing secret.
* A buyer who comes back to pay again while their exact-amount payment is still open is sent back to the same payment page (where they can check whether they already paid). If the total changed, a new payment is created but the open one is not cancelled, so money already sent to it still counts.

= 0.2.0 =
* Currencies and networks come from HashNut (Developers → Checkout for API orders): orders no longer force USDT. To accept USDT only, untick USDC there.
* The payment window comes from HashNut → Settings → Payments. The plugin's own "Payment window" setting is removed.
* Checkout title, description and estimate no longer say USDT ("Pay with crypto (stablecoins)", "≈ 12.50 USD"). Saved title and description that were still the old defaults are updated; text you changed is kept.
* Order and refund notes show the currency and network actually used.
* A payment that arrives after the order was cancelled (for example a late payment after it expired) puts the order On hold with a note, instead of completing it.
* The "Settings" link on the Plugins screen opens this plugin's settings (it opened the older HashNut plugin's).
* Orders created with 0.1.x keep working after the update.

= 0.1.1 =
* HashNut logo on the Payments settings list, classic checkout and block checkout.

= 0.1.0 =
* First version.
