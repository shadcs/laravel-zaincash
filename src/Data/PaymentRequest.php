<?php

namespace Ferga\ZainCash\Data;

use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * What you send to start a payment. Amounts are whole Iraqi dinars.
 */
final readonly class PaymentRequest
{
    public string $externalReferenceId;

    public function __construct(
        public int $amount,
        public string $successUrl,
        public string $failureUrl,
        ?string $externalReferenceId = null,
        public ?string $orderId = null,
        public ?string $description = null,
        public ?string $language = null,
        public ?string $webhookUrl = null,
    ) {
        if ($amount <= 0) {
            throw new InvalidArgumentException('The ZainCash amount must be a whole number of dinars above zero.');
        }

        foreach (array_filter(['successUrl' => $successUrl, 'failureUrl' => $failureUrl, 'webhookUrl' => $webhookUrl ?? false]) as $name => $url) {
            if (filter_var($url, FILTER_VALIDATE_URL) === false || ! preg_match('#^https?://#i', $url)) {
                throw new InvalidArgumentException("The ZainCash {$name} must be an absolute http(s) URL.");
            }
        }

        // ZainCash asks for a new UUID on every request; it's also how you find the payment later.
        $externalReferenceId ??= (string) Str::uuid();

        if (trim($externalReferenceId) === '') {
            throw new InvalidArgumentException('The ZainCash externalReferenceId must not be empty.');
        }

        $this->externalReferenceId = $externalReferenceId;
    }

    /**
     * @param  array{amount: int|float|string, successUrl: string, failureUrl: string, externalReferenceId?: ?string, orderId?: ?string, description?: ?string, language?: ?string, webhookUrl?: ?string}  $attributes
     */
    public static function fromArray(array $attributes): self
    {
        $amount = $attributes['amount'] ?? null;

        if (! is_numeric($amount) || floor((float) $amount) !== (float) $amount) {
            throw new InvalidArgumentException('The ZainCash amount must be a whole number of dinars above zero.');
        }

        return new self(
            amount: (int) $amount,
            successUrl: (string) ($attributes['successUrl'] ?? ''),
            failureUrl: (string) ($attributes['failureUrl'] ?? ''),
            externalReferenceId: array_key_exists('externalReferenceId', $attributes) ? (string) $attributes['externalReferenceId'] : null,
            orderId: $attributes['orderId'] ?? null,
            description: $attributes['description'] ?? null,
            language: $attributes['language'] ?? null,
            webhookUrl: $attributes['webhookUrl'] ?? null,
        );
    }

    /**
     * The codes ZainCash accepts: en, ar or ku, in lower case. Anything else becomes English.
     */
    private static function language(?string $language): string
    {
        return match (strtolower(substr((string) $language, 0, 2))) {
            'ar' => 'ar',
            'ku', 'ck' => 'ku',
            default => 'en',
        };
    }

    /**
     * The values to send, by their config('zaincash.fields.init_request') key.
     *
     * @return array<string, mixed>
     */
    public function values(string $currency, ?string $defaultLanguage): array
    {
        return [
            'external_reference' => $this->externalReferenceId,
            'order_id' => $this->orderId,
            // ZainCash's examples send the amount as text.
            'amount' => (string) $this->amount,
            'currency' => $currency,
            'success_url' => $this->successUrl,
            'failure_url' => $this->failureUrl,
            'description' => $this->description,
            'language' => self::language($this->language ?? $defaultLanguage),
            'webhook_url' => $this->webhookUrl,
        ];
    }
}
