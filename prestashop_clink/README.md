# Bitcoin Lightning (via CLINK) — PrestaShop Module

A PrestaShop payment module that enables merchants to accept **Bitcoin Lightning** payments via the [CLINK protocol](https://clinkme.dev).

## Overview

This module integrates with your CLINK-compatible Lightning wallet (ShockWallet, ZEUS, Lightning.Pub, Amethyst) to accept private, anonymous Lightning payments at checkout — no custodial third party required.

Customers scan a QR code and pay with any Lightning wallet. Payment is confirmed via Nostr relay communication (CLINK protocol).

## Features

- **No custody** — payments go directly to your Lightning wallet
- **No KYC** — anonymous, private payments
- **Global** — works with any CLINK-compatible wallet
- **Configurable display** — sats, BTC, or BIP-177 format
- **Live exchange rates** — CoinGecko API with optional fixed-rate fallback
- **Subscription support** — recurring payments via CLINK Debits

## Installation

1. Copy `prestashop_clink/` folder to your PrestaShop `modules/` directory
2. Run `npm install && npm run build` inside the module folder
3. Go to **Modules > Module Manager** and install "Bitcoin Lightning (via CLINK)"
4. Configure your CLINK offer string (`noffer1...`)

## Configuration

| Setting | Description |
|---------|-------------|
| **Enable/Disable** | Turn the gateway on/off |
| **CLINK Offer String** | Your `noffer1...` string |
| **Title** | Payment method title at checkout |
| **Description** | Description shown to customers |
| **Display Amount As** | `sats`, `BTC`, or `₿` (BIP-177) |
| **Fixed BTC Rate** | Optional fixed price (bypasses CoinGecko) |
| **Invoice Timeout** | Invoice expiry in seconds (default: 600) |
| **Poll Interval** | Payment check interval in ms (default: 5000) |

## Generating a `noffer`

### ShockWallet (mobile)
1. Open ShockWallet
2. Go to **Receive > CLINK Offer**
3. Copy the `noffer1...` string
4. Paste into module settings

### Lightning.Pub (self-hosted)
1. Log into your Lightning.Pub dashboard
2. Navigate to **Offers**
3. Copy the generated `noffer1...` string

## Architecture

```
Checkout Flow:
  Customer                   PrestaShop                Nostr Relay         Merchant Node
     |                          |                         |                    |
     |-- Place Order ---------->|                         |                    |
     |                          |-- Create Order (pending)|                    |
     |                          |-- Redirect to confirm   |                    |
     |                          |                         |                    |
     |-- Page Load ------------>|                         |                    |
     |-- JS: Decode noffer -----|                         |                    |
     |-- JS: Send kind:21001 ---+------------------------>|-- Request ------->|
     |                          |                         |                    |
     |                          |<-- BOLT11 Invoice ------|<-- Response -------|
     |-- Display QR code <------+                         |                    |
     |-- Customer pays <---------+------------------------>|                    |
     |                          |                         |-- Receipt ------->|
     |<-- Receipt callback -----+<------------------------|                    |
     |-- AJAX: mark_paid ------>|                         |                    |
     |                          |-- Order complete ------->|                    |
```

### Subscriptions (CLINK Debits)

When a customer purchases a recurring product, they can optionally save their **CLINK Debit** (`ndebit1...`) for automatic renewals. The module:

1. Detects subscription products (`is_recurring = true`)
2. Prompts customer to save ndebit after first payment
3. Stores ndebit securely in database (`clink_subscription` table)
4. Processes renewals via server-side CLINK Debit requests

## File Structure

```
prestashop_clink/
├── prestashop_clink.php          # Main module class
├── config.xml                    # PrestaShop module metadata
├── classes/
│   ├── PrestaShopCLINKHelper.php # BTC price, noffer validation, formatting
│   └── ClinkSubscription.php     # Subscription ORM
├── controllers/
│   └── front/
│       ├── PaymentController.php       # Order creation
│       ├── ValidationController.php    # AJAX payment polling
│       ├── ConfirmationController.php  # AJAX completion + redirect
│       └── NdebitController.php        # Subscription management
├── views/
│   ├── templates/front/
│   │   ├── payment_form.tpl       # Checkout payment option
│   │   └── confirmation.tpl       # QR code + payment UI
│   ├── css/
│   │   └── clink-checkout.css     # Checkout styles
│   └── img/
│       └── lightning-icon.svg     # Payment method icon
├── assets/
│   └── js/
│       ├── clink-checkout.js      # CLINK SDK integration
│       └── clink-checkout.min.js  # Built bundle
├── translations/
│   └── en.php                     # English strings
├── build.mjs                      # esbuild config
├── package.json                   # JS dependencies
├── LICENSE.md                     # AFL-3.0
├── CONTRIBUTORS.md                # Contributors
└── README.md                      # This file
```

## Technical Details

- **JS Bundle**: Built with esbuild, includes `@shocknet/clink-sdk` + `qrcode-generator`
- **BTC Rates**: CoinGecko API with 5-minute cache via PrestaShop `Cache::store()`
- **Order Metadata**: CLINK data stored in `order->note` as JSON
- **Nostr Communication**: Handled client-side via CLINK SDK (browser → relay → node)
- **PrestaShop Compatibility**: 1.7+ / 8.x / 9.x (`ps_versions_compliancy`)

## License

Academic Free License 3.0 (AFL-3.0) — see [LICENSE.md](LICENSE.md)

Compatible with PrestaShop's Open Software License (OSL 3.0)
