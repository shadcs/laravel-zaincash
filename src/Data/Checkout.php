<?php

namespace Ferga\ZainCash\Data;

/**
 * A payment ZainCash has accepted. Send the customer to $redirectUrl and
 * keep $transactionId: inquiry and reversal use it.
 */
final readonly class Checkout
{
    /**
     * @param  array<array-key, mixed>  $raw
     */
    public function __construct(
        public string $transactionId,
        public string $redirectUrl,
        public string $externalReferenceId,
        public array $raw = [],
    ) {}
}
