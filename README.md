# PrestaShop Webhook Sync Module

A lightweight PrestaShop module that fires real-time webhook events whenever products, stock, promotions, or orders change — enabling live synchronisation with external systems like [n8n](https://n8n.io).

## Features

- **Products** — create, update, delete
- **Combinations / variants** — create, update, delete, stock change
- **Specific prices / promotions** — create, update, delete
- **Orders** — new order (with line items), status changes, carrier & tracking updates
- **HMAC-SHA256 signing** — optional shared secret to verify payload authenticity on the receiving end

## How it works

Every time a supported event fires in PrestaShop, the module serialises the relevant data as JSON and POSTs it to your configured webhook URL. If an HMAC secret is set, the request includes an `X-PS-Signature` header you can validate on arrival.

```
PrestaShop event → pswebhook → POST /your-webhook → n8n (or any HTTP endpoint)
```

## Installation

1. Copy the `pswebhook` folder into your PrestaShop `modules/` directory.
2. In the PrestaShop admin go to **Modules → Module Manager**, search for **PS Webhook — n8n Sync**, and click **Install**.
3. Open the module configuration page and fill in:
   - **Webhook URL** — the endpoint that will receive events (e.g. your n8n webhook trigger URL)
   - **HMAC Secret** *(optional)* — a shared secret used to sign each request

## Event reference

| Event | Trigger |
|---|---|
| `product.upsert` | Product saved (create or update) |
| `product.delete` | Product deleted |
| `product.stock_update` | Simple product stock changed |
| `combination.upsert` | Combination saved (create or update) |
| `combination.delete` | Combination deleted |
| `combination.stock_update` | Combination stock changed |
| `promo.upsert` | Specific price saved (create or update) |
| `promo.delete` | Specific price deleted |
| `order.upsert` | Order validated (includes full line-item list) |
| `order.status_update` | Order status changed |
| `order.carrier_update` | Carrier or tracking number updated |

## Payload format

All requests are `POST` with `Content-Type: application/json`:

```json
{
  "event": "product.upsert",
  "data": { ... }
}
```

When an HMAC secret is configured the request also carries:

```
X-PS-Signature: <hex-encoded HMAC-SHA256 of the raw JSON body>
```

Verify it on your receiver with:

```js
const expected = createHmac('sha256', secret).update(rawBody).digest('hex');
if (expected !== req.headers['x-ps-signature']) throw new Error('Invalid signature');
```

## Requirements

- PrestaShop 1.7 or 8.x
- PHP 7.4+
- Outbound HTTP(S) access from your server to the webhook endpoint

## License

MIT
