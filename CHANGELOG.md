# Changelog

## 0.1.0 - 2026-12-23

First release, written before full access to the API reference. Check the TODO lines in `config/zaincash.php` before taking real payments.

- Start a payment and get ZainCash's payment page URL.
- Check the redirect token, then confirm the payment with the inquiry API (amount, currency, reference).
- Inquiry and reversal.
- Webhook route that confirms each result with the API and fires events once per result.
- OAuth2 access tokens cached until they expire.
- Field names, paths and status words in config, until they are checked against the full API reference.
