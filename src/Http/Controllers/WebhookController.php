<?php

namespace Ferga\ZainCash\Http\Controllers;

use Ferga\ZainCash\Enums\TransactionStatus;
use Ferga\ZainCash\Events\PaymentFailed;
use Ferga\ZainCash\Events\PaymentReversed;
use Ferga\ZainCash\Events\PaymentSucceeded;
use Ferga\ZainCash\Events\WebhookReceived;
use Ferga\ZainCash\Exceptions\InvalidTokenException;
use Ferga\ZainCash\Exceptions\ZainCashException;
use Ferga\ZainCash\Support\Fields;
use Ferga\ZainCash\ZainCashClient;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Receives ZainCash webhooks. The signed token says which transaction it
 * is about; the outcome is read from the inquiry API, never from the
 * webhook body. A repeat of the same result fires no events.
 */
class WebhookController
{
    public function __invoke(Request $request, ZainCashClient $client, Dispatcher $events, CacheFactory $cache): JsonResponse
    {
        $token = $this->token($request);

        if ($token === null) {
            return new JsonResponse(['message' => 'Missing ZainCash token.'], 422);
        }

        try {
            $claims = $client->verifyToken($token);
            $transactionId = $client->claim($claims, 'transaction_id') ?? throw InvalidTokenException::missingClaim('transaction ID');
        } catch (InvalidTokenException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], 401);
        }

        try {
            $transaction = $client->inquiry($transactionId);
        } catch (ZainCashException) {
            // ZainCash sends the webhook again later; by then the API may answer.
            return new JsonResponse(['message' => 'Could not confirm the transaction with ZainCash.'], 503);
        }

        if ($transaction->transactionId !== null && $transaction->transactionId !== $transactionId) {
            return new JsonResponse(['message' => 'ZainCash answered about another transaction.'], 409);
        }

        $config = (array) config('zaincash.cache', []);
        $store = $cache->store($config['store'] ?? null);
        $key = ($config['prefix'] ?? 'zaincash').':webhook:'.hash('sha256', $transactionId.'|'.$transaction->statusRaw);

        if (! $store->add($key, true, (int) ($config['webhook_ttl'] ?? 604800))) {
            return new JsonResponse(['received' => true, 'duplicate' => true]);
        }

        try {
            $events->dispatch(new WebhookReceived($transaction, $claims));

            $event = match ($transaction->status) {
                TransactionStatus::Success => new PaymentSucceeded($transaction, $claims),
                TransactionStatus::Failed => new PaymentFailed($transaction, $claims),
                TransactionStatus::Reversed => new PaymentReversed($transaction, $claims),
                TransactionStatus::Pending => null,
            };

            if ($event !== null) {
                $events->dispatch($event);
            }
        } catch (\Throwable $exception) {
            // Let the retry through: a listener failed before finishing.
            $store->forget($key);

            throw $exception;
        }

        return new JsonResponse(['received' => true]);
    }

    private function token(Request $request): ?string
    {
        $body = $request->json()->all() ?: $request->all();
        $token = Fields::string($body, (array) config('zaincash.fields.webhook_token', ['token']));

        return $token ?? ($request->bearerToken() ?: null);
    }
}
