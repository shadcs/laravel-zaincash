<?php

namespace Ferga\ZainCash\Exceptions;

use Ferga\ZainCash\Data\Transaction;

/**
 * ZainCash reports a transaction that doesn't match the order it was
 * checked against: another amount, currency, reference or transaction.
 * Treat it as not paid and look into it.
 */
class PaymentMismatchException extends ZainCashException
{
    public function __construct(string $message, public readonly ?Transaction $transaction = null)
    {
        parent::__construct($message);
    }
}
