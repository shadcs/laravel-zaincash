# ferga/laravel-zaincash

Take ZainCash wallet payments in a Laravel app, using ZainCash's Payment Gateway API v2. You can:

- start a payment and send the customer to ZainCash to pay
- check the token ZainCash sends back, and confirm the payment with ZainCash itself
- look up a transaction, or reverse it
- receive ZainCash's webhooks as Laravel events

Supports PHP 8.3+ and Laravel 11, 12 and 13.

> **Status: written before full API access.** This was built from ZainCash's Quick Start guide (v1.0) while we waited for merchant credentials. Every endpoint path, field name, token claim and status word that isn't confirmed yet is in `config/zaincash.php`, marked `TODO: confirm`. Check them against the API reference before taking real payments. See [Still to confirm](#still-to-confirm).

## How a payment works

1. Your app asks ZainCash to start a payment. ZainCash gives back a transaction ID and a page to send the customer to.
2. The customer pays in ZainCash with their wallet and a one-time code.
3. ZainCash sends them back to your success or failure URL with a signed token, and can also call your webhook.
4. Your app checks the token, then asks ZainCash for the transaction. **Only that answer counts.** A redirect to your success URL is not proof of payment.

## Installation

The package isn't on Packagist. Add the repository (or a local path) to your app's `composer.json`:

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/shadcs/laravel-zaincash.git" }
]
```

```bash
composer require ferga/laravel-zaincash
php artisan vendor:publish --tag=zaincash-config
```

The service provider and the `ZainCash` facade are discovered automatically.

## Configuration

ZainCash gives you a client ID, client secret and API key for each environment. Keep them in `.env`, never in code:

```dotenv
ZAINCASH_ENVIRONMENT=test            # test | production

ZAINCASH_TEST_CLIENT_ID=
ZAINCASH_TEST_CLIENT_SECRET=
ZAINCASH_TEST_API_KEY=

ZAINCASH_PRODUCTION_URL=             # ZainCash gives you this with the live account
ZAINCASH_PRODUCTION_CLIENT_ID=
ZAINCASH_PRODUCTION_CLIENT_SECRET=
ZAINCASH_PRODUCTION_API_KEY=
```

It starts in `test`, which uses `https://pg-api-uat.zaincash.iq`. The client ID and secret get an OAuth2 access token, which is cached until shortly before it expires. The API key checks the signature of the tokens ZainCash sends you.

If the current environment is missing anything, the package throws a `ConfigurationException` before sending a request. It never falls back to the other environment's credentials. `ZainCash::isConfigured()` tells you whether everything is set.

Every request has a timeout (30 seconds, 10 to connect). Access token and inquiry requests are retried once after a connection failure. Payments and reversals never are, because a request that timed out may still have gone through.

## Usage

### Start a payment

Amounts are whole Iraqi dinars. ZainCash only takes IQD.

```php
use Ferga\ZainCash\Facades\ZainCash;

$checkout = ZainCash::createPayment([
    'amount' => 25000,
    'successUrl' => route('zaincash.return', $order),
    'failureUrl' => route('zaincash.return', $order),
    'orderId' => 'INV-'.$order->id,
    // 'webhookUrl' => route('zaincash.webhook'), once ZainCash confirms it takes one per payment
    // 'externalReferenceId' => ..., a new UUID is made for you if you leave it out
]);

$order->update([
    'zaincash_transaction_id' => $checkout->transactionId,
    'zaincash_reference' => $checkout->externalReferenceId,
]);

return redirect()->away($checkout->redirectUrl);
```

### When the customer comes back

```php
use Ferga\ZainCash\Exceptions\InvalidTokenException;
use Ferga\ZainCash\Exceptions\PaymentMismatchException;
use Ferga\ZainCash\Facades\ZainCash;
use Illuminate\Http\Request;

public function return(Request $request, Order $order)
{
    $token = ZainCash::redirectToken($request) ?? abort(400);

    try {
        $transaction = ZainCash::verifyRedirect($token, $order->amount_iqd, $order->zaincash_reference);
    } catch (InvalidTokenException) {
        abort(400);   // changed, expired or signed with another key
    } catch (PaymentMismatchException) {
        abort(409);   // a real payment, but not for this amount or this order
    }

    if ($transaction->isPaid()) {
        $order->markPaid();   // make this safe to run twice: the webhook may get there first
    }

    return view('orders.show', compact('order'));
}
```

`verifyRedirect()` checks the token's signature and expiry, then calls the inquiry API and checks the transaction ID, amount, currency and your reference. Whatever the token says, the status comes from ZainCash's answer.

### Look up or reverse a transaction

```php
$transaction = ZainCash::inquiry($transactionId);

$transaction->status;        // TransactionStatus::Pending, Success, Failed or Reversed
$transaction->statusRaw;     // ZainCash's own word, e.g. "SUCCESS"
$transaction->amount;        // int, in IQD
$transaction->isPaid();
$transaction->matches(25000, $reference);

// Same lookup, but throws PaymentMismatchException if it isn't your payment
ZainCash::confirm($transactionId, 25000, $reference);

ZainCash::reverse($transactionId, 'Customer cancelled the order');
```

Status words the package doesn't recognise count as pending, so nothing is marked paid by accident.

## Webhooks

The package adds a route for ZainCash's webhooks:

```
POST /zaincash/webhook        (route name: zaincash.webhook)
```

Give ZainCash the full URL, for example `https://crm.example.com/zaincash/webhook`. Change the path with `ZAINCASH_WEBHOOK_PATH`, or set `ZAINCASH_WEBHOOK_ENABLED=false` to handle webhooks yourself with `ZainCash::verifyToken()` and `ZainCash::inquiry()`.

For each webhook, the package:

1. reads the signed token from the body (`token`) or an `Authorization: Bearer` header. No token gets a `422`.
2. checks its signature and expiry. A failure gets a `401`, and nothing else happens.
3. asks the inquiry API for the transaction. If ZainCash can't be reached, it answers `503` so the webhook is sent again later.
4. fires the events once per transaction and status. A repeat gets `200` with `"duplicate": true` and fires nothing. If a listener throws, the repeat is processed again.

| Event | When |
|---|---|
| `WebhookReceived` | Every confirmed webhook, before the more specific event |
| `PaymentSucceeded` | ZainCash reports the payment as successful |
| `PaymentFailed` | ZainCash reports it failed or expired |
| `PaymentReversed` | ZainCash reports it reversed |

Each event has `$event->transaction` (what the API reported) and `$event->claims` (what the token said). The package doesn't know your orders, so **check the amount and reference in your listener**:

```php
use Ferga\ZainCash\Events\PaymentSucceeded;
use Illuminate\Support\Facades\Event;

Event::listen(function (PaymentSucceeded $event): void {
    $order = Order::where('zaincash_transaction_id', $event->transaction->transactionId)->first();

    if (! $order || $order->isPaid()) {
        return;
    }

    if (! $event->transaction->matches($order->amount_iqd, $order->zaincash_reference)) {
        report(new RuntimeException("ZainCash amount mismatch on order {$order->id}"));

        return;
    }

    $order->markPaid();
});
```

Duplicates are remembered in your cache for a week (`ZAINCASH_WEBHOOK_DEDUP_SECONDS`). With the `array` cache driver they're forgotten after each request, so keep your listeners safe to run twice anyway.

## Errors

Every exception extends `Ferga\ZainCash\Exceptions\ZainCashException`.

| Exception | When |
|---|---|
| `ConfigurationException` | Missing credentials or host, or an unknown environment |
| `ApiException` | An HTTP error or a response we can't read. Has `httpStatus`, `apiMessage` and `body` |
| `ConnectionException` | ZainCash couldn't be reached (DNS, TLS, timeout) |
| `InvalidTokenException` | A redirect or webhook token is malformed, changed, expired or signed with another key |
| `PaymentMismatchException` | The transaction has another amount, currency, reference or ID than expected |

Wrong input (an amount that isn't a whole number above zero, or a URL that isn't absolute) throws `InvalidArgumentException` before anything is sent.

The package logs nothing. Its exceptions and dumps never include your client secret, API key or access token.

## Still to confirm

These come from the Quick Start guide or common OAuth2 practice, not from the full API reference. Check each against ZainCash's docs or a test transaction, and fix them in `config/zaincash.php` if needed:

- The production host.
- The OAuth2 scope names, and whether the client secret goes in the form body or as Basic auth.
- Every name under `fields`: the payment request (`externalReferenceId`, `orderId`, `amount.value`, `amount.currency`, `successUrl`, `failureUrl`, `description`, `language`), the response (`transactionId`, `redirectUrl`), the inquiry response, and the reversal request.
- The token claims (`transactionId`, `externalReferenceId`, `status`) and the token's query parameter (`token`).
- Whether tokens are signed with the API key using HS256, and whether they always include `exp`.
- The status words for success, failure and reversal.
- How webhooks are registered (per payment, as `webhookUrl`, or once for the account) and how they carry their token.
- Payment limits: minimum and maximum amounts, and how long a payment can wait.
- When a payment can still be reversed.

## Testing your app

```php
use Illuminate\Support\Facades\Http;

Http::fake([
    '*/oauth2/token' => Http::response(['access_token' => 'test', 'expires_in' => 3600]),
    '*/transaction/init' => Http::response(['transactionId' => 'TX-1', 'redirectUrl' => 'https://pg-uat.zaincash.iq/pay/TX-1']),
]);
```

## Development

```bash
composer install
composer test      # PHPUnit with Orchestra Testbench; every HTTP call is faked
composer format    # Laravel Pint
```

## Unofficial

This package is maintained by Ferga. It isn't an official ZainCash product.

## License

MIT. See [LICENSE](LICENSE).
