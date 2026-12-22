<?php

namespace Ferga\ZainCash\Facades;

use Ferga\ZainCash\ZainCashClient;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \Ferga\ZainCash\Data\Checkout createPayment(\Ferga\ZainCash\Data\PaymentRequest|array $request)
 * @method static \Ferga\ZainCash\Data\Transaction inquiry(string $transactionId)
 * @method static \Ferga\ZainCash\Data\Transaction confirm(string $transactionId, int $expectedAmount, ?string $externalReferenceId = null)
 * @method static \Ferga\ZainCash\Data\Transaction verifyRedirect(string $token, int $expectedAmount, ?string $externalReferenceId = null)
 * @method static string|null redirectToken(\Illuminate\Http\Request $request)
 * @method static array verifyToken(string $token)
 * @method static \Ferga\ZainCash\Data\Transaction reverse(string $transactionId, ?string $reason = null, ?string $externalReferenceId = null)
 * @method static \Ferga\ZainCash\Enums\Environment environment()
 * @method static string baseUrl()
 * @method static bool isConfigured()
 *
 * @see ZainCashClient
 */
class ZainCash extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return ZainCashClient::class;
    }
}
