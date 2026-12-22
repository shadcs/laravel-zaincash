<?php

namespace Ferga\ZainCash\Events;

/**
 * ZainCash confirms the payment went through. Still compare the amount and reference with your order: $event->transaction->matches($amount, $reference).
 */
class PaymentSucceeded extends ZainCashEvent {}
