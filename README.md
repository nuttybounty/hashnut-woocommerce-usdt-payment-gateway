# HashNut Crypto for WooCommerce

Accept USDT and USDC in your WooCommerce store, paid straight into wallets you control.

Buyers choose "Pay with crypto (stablecoins)" at checkout and pay on the HashNut payment page by wallet or QR code. HashNut confirms the payment on-chain and the order moves to Processing. HashNut never holds your funds or keys.

## What it does

- Works with the classic checkout and the Cart and Checkout blocks. Compatible with High-Performance Order Storage.
- Buyers pick from the currencies and networks you enable in HashNut.
- Your store currency can be USD, NGN or another currency HashNut has a rate for. NGN totals use the Nigerian market rate.
- Orders update from signed webhooks. If a webhook doesn't arrive, the plugin checks recent unpaid orders every 5 minutes.
- Partly paid orders go On hold. Expired orders are Cancelled. Every order records the rate used, its source and the time.

## Requirements

- WordPress 6.3 or later and PHP 7.4 or later.
- WooCommerce 8.0 or later. Tested with WooCommerce 11.4 on WordPress 7.2.
- A HashNut account. The Free plan covers $1,000 a month in payments.

## Install

1. Download `hashnut-crypto-for-woocommerce-0.3.7.zip` from the [latest release](../../releases/latest).
2. In WordPress, go to Plugins > Add New > Upload Plugin, upload the zip and activate it.
3. In HashNut, open Apps > WooCommerce > Set up. It creates a key for your store and adds the webhook.
4. In WooCommerce > Settings > Payments > HashNut Crypto, choose the same environment, paste the key and signing secret, and save.
5. Back in HashNut, click Check connection.

Start in Sandbox with free test tokens, then switch to Production.

## Links

- [See how HashNut works](https://demo.hashnut.com/start)
- [WooCommerce setup guide](https://business.hashnut.com/docs/online-stores#woocommerce)

## License

GPLv2 or later. See [LICENSE](LICENSE).
