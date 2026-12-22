<?php

namespace Ferga\ZainCash\Events;

use Ferga\ZainCash\Data\Transaction;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Fired from a webhook, after its token was checked and ZainCash's inquiry
 * API confirmed the transaction. $transaction is what the API reported;
 * $claims is what the token said.
 */
abstract class ZainCashEvent
{
    use Dispatchable;

    /**
     * @param  array<string, mixed>  $claims
     */
    public function __construct(
        public readonly Transaction $transaction,
        public readonly array $claims = [],
    ) {}
}
