# Changelog

## 0.2.0 - Unreleased

Matches the message formats ZainCash's v2 API uses. 0.1.0 could not take a payment.

- **New required setting:** the service type ZainCash gives you (`ZAINCASH_TEST_SERVICE_TYPE`, `ZAINCASH_PRODUCTION_SERVICE_TYPE`). `isConfigured()` is false without it.
- Payments send `serviceType`, `redirectUrls.successUrl` / `failureUrl`, the amount as text and the language as `en`, `ar` or `ku`. The description is no longer sent.
- A refusal ZainCash sends with HTTP 200 throws an `ApiException` with its reason.
- `Checkout::$expiresAt` says when the payment page stops working.
- Replies are read from `transactionDetails`, webhook tokens from `webhook_token`, and token claims from `data`.
- An `orderId` in a token is no longer mistaken for your reference.
- `COMPLETED` means a finished reversal, and never counts as a paid payment. Only `SUCCESS` does.

## 0.1.0 - 2026-12-23

First release, written before full access to the API reference. Check the TODO lines in `config/zaincash.php` before taking real payments.

- Start a payment and get ZainCash's payment page URL.
- Check the redirect token, then confirm the payment with the inquiry API (amount, currency, reference).
- Inquiry and reversal.
- Webhook route that confirms each result with the API and fires events once per result.
- OAuth2 access tokens cached until they expire.
- Field names, paths and status words in config, until they are checked against the full API reference.
