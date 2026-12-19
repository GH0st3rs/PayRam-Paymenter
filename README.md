# PayRam gateway for Paymenter

Accept crypto payments in Paymenter through your self-hosted [PayRam](https://payram.com).
The customer is sent to the PayRam payment page, pays, and the invoice is marked as paid
when PayRam confirms the payment.

## Requirements

- Paymenter with invoices in **USD** (PayRam prices payments in USD only; other currencies are refused).
- PayRam Core **3.1.2 or newer** (signed webhooks).
- A PayRam project with a deposit wallet already set up.
- Your Paymenter panel must be reachable from the PayRam server over public HTTPS (PayRam does not call private addresses).

## Install

1. Download `PayRam-v1.0.0.zip`.
2. Paymenter admin > Extensions > Install Extension > Upload Extension, choose the zip.
3. Paymenter admin > Gateways > create a gateway, choose **PayRam**, fill in the fields below and enable it.

| Field | Value |
|---|---|
| PayRam URL | PayRam Site URL (PayRam > Settings > Site URL), e.g. `https://payram.example.com` |
| Project API key | PayRam > Settings > Accounts > your project > API Keys > Add New. Use a separate key for this gateway. |
| Currency (optional) | e.g. `USDC`, to offer one currency only |
| Network (optional) | e.g. `BASE`, used together with the currency |

## PayRam side

1. Settings > Site URL must be the public HTTPS address of PayRam, otherwise customers get a wrong payment link.
2. Project > Webhook > Add Endpoint:
   `https://YOUR-PAYMENTER/extensions/gateways/payram/webhook`
   (the exact URL is also shown in the PayRam URL field description of the gateway).
3. Project > Details: set Success URL to `https://YOUR-PAYMENTER/invoices`.

## How it works

- `pay()` creates a PayRam payment (`POST /api/v1/payment`) for the invoice and redirects the customer to it.
  The Paymenter invoice id is sent as `invoiceID`; the customer id is `paymenter-user-<user id>`.
- The same payment is reused while it is `OPEN` with the same amount, or `PARTIALLY_FILLED`.
  PayRam cancels the open payment of a customer when a new one is created for the same customer id,
  so the extension does not create a new payment on every click.
- The webhook (`X-Payram-Signature`, HMAC-SHA256 of the raw body keyed with the project API key) is only a trigger.
  The extension then asks PayRam for the payment (`GET /api/v1/payment/reference/{reference_id}`)
  and credits the invoice only when the state is `FILLED` or `OVER_FILLED`.
  The credited amount and the invoice id come from that PayRam response, not from the webhook body.
- The PayRam reference id is used as the transaction id, so repeated deliveries never add a second payment.
- If PayRam cannot be asked right now the webhook answers `503`, so PayRam retries the delivery later.
- If a webhook was lost, the invoice is credited the next time the customer presses Pay.

## Test the webhook endpoint

```bash
read -rs KEY    # paste the PayRam project API key, press Enter (nothing is shown)
BODY='{"reference_id":"test","status":"OPEN"}'
SIG="sha256=$(printf '%s' "$BODY" | openssl dgst -sha256 -hmac "$KEY" | awk '{print $NF}')"
curl -i -X POST https://YOUR-PAYMENTER/extensions/gateways/payram/webhook \
  -H 'Content-Type: application/json' -H "X-Payram-Signature: $SIG" -d "$BODY"
unset KEY
```

- `200` with `{"status":"ignored"}`: route and signature work.
- `401`: wrong API key in the gateway settings (or an unsigned request).
- `419`: CSRF protection is still applied to the route.
- `404`: the extension is not installed/enabled.

PayRam's **Test Connection** sends an unsigned `{}`; a `401` answer counts as reachable.

## Limits

- Underpayments (`PARTIALLY_FILLED`) are not credited. The customer can pay the rest on the same payment page.
- Overpayments (`OVER_FILLED`) credit the requested amount only and write a warning to the Paymenter log.
- Refunds are not supported.
