<?php

namespace Ferga\ZainCash\Data;

use Ferga\ZainCash\Enums\TransactionStatus;
use Ferga\ZainCash\Support\Fields;

/**
 * A transaction as ZainCash reports it from the inquiry or reversal API.
 */
final readonly class Transaction
{
    /**
     * @param  array<array-key, mixed>  $raw
     */
    public function __construct(
        public ?string $transactionId,
        public TransactionStatus $status,
        public string $statusRaw,
        public ?int $amount,
        public ?string $currency,
        public ?string $externalReferenceId,
        public ?string $orderId,
        public array $raw = [],
    ) {}

    /**
     * @param  array<array-key, mixed>  $body
     * @param  array<string, string|list<string>>  $fields  config('zaincash.fields.transaction')
     * @param  array<string, list<string>>  $statuses  config('zaincash.statuses')
     */
    public static function fromArray(array $body, array $fields, array $statuses): self
    {
        $status = Fields::string($body, $fields['status'] ?? 'status') ?? '';

        return new self(
            transactionId: Fields::string($body, $fields['transaction_id'] ?? 'transactionId'),
            status: TransactionStatus::fromApi($status, $statuses),
            statusRaw: $status,
            amount: self::amount(Fields::first($body, $fields['amount'] ?? 'amount')),
            currency: Fields::string($body, $fields['currency'] ?? 'currency'),
            externalReferenceId: Fields::string($body, $fields['external_reference'] ?? 'externalReferenceId'),
            orderId: Fields::string($body, $fields['order_id'] ?? 'orderId'),
            raw: $body,
        );
    }

    public function isPaid(): bool
    {
        return $this->status === TransactionStatus::Success;
    }

    public function isFailed(): bool
    {
        return $this->status === TransactionStatus::Failed;
    }

    public function isReversed(): bool
    {
        return $this->status === TransactionStatus::Reversed;
    }

    public function isPending(): bool
    {
        return $this->status === TransactionStatus::Pending;
    }

    /**
     * Whether this is the payment you expected: the exact amount in IQD and,
     * when you give one, your reference.
     */
    public function matches(int $amount, ?string $externalReferenceId = null, string $currency = 'IQD'): bool
    {
        return $this->mismatch($amount, $externalReferenceId, $currency) === null;
    }

    /**
     * Why this transaction doesn't match, or null when it does.
     */
    public function mismatch(int $amount, ?string $externalReferenceId = null, string $currency = 'IQD'): ?string
    {
        if ($this->amount !== $amount) {
            return 'amount '.($this->amount ?? 'missing')." instead of {$amount}";
        }

        if ($this->currency !== null && strcasecmp($this->currency, $currency) !== 0) {
            return "currency {$this->currency} instead of {$currency}";
        }

        if ($externalReferenceId !== null && $this->externalReferenceId !== $externalReferenceId) {
            return 'another order reference';
        }

        return null;
    }

    private static function amount(mixed $value): ?int
    {
        if (is_array($value)) {
            $value = $value['value'] ?? null;
        }

        if (! is_numeric($value) || floor((float) $value) !== (float) $value) {
            return null;
        }

        return (int) $value;
    }
}
