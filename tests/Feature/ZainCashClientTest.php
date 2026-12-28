<?php

namespace Ferga\ZainCash\Tests\Feature;

use Ferga\ZainCash\Data\PaymentRequest;
use Ferga\ZainCash\Enums\TransactionStatus;
use Ferga\ZainCash\Exceptions\ApiException;
use Ferga\ZainCash\Exceptions\ConfigurationException;
use Ferga\ZainCash\Exceptions\ConnectionException;
use Ferga\ZainCash\Exceptions\PaymentMismatchException;
use Ferga\ZainCash\Facades\ZainCash;
use Ferga\ZainCash\Tests\TestCase;
use Ferga\ZainCash\ZainCashClient;
use Illuminate\Http\Client\ConnectionException as HttpConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

class ZainCashClientTest extends TestCase
{
    private const string REF = 'b3f1c1de-8a55-4bb5-9d61-3c0d0b7c8f10';

    private function payment(array $overrides = []): PaymentRequest
    {
        return PaymentRequest::fromArray($overrides + [
            'amount' => 25000,
            'successUrl' => 'https://crm.test/pay/return',
            'failureUrl' => 'https://crm.test/pay/return?failed=1',
            'externalReferenceId' => self::REF,
            'orderId' => 'INV-77',
        ]);
    }

    public function test_create_payment_gets_a_token_then_initiates_the_transaction(): void
    {
        Http::fake([
            self::BASE.'/oauth2/token' => Http::response($this->tokenResponse()),
            self::BASE.'/api/v2/payment-gateway/transaction/init' => Http::response([
                // Means the request was accepted, not that anyone has paid.
                'status' => 'SUCCESS',
                'transactionDetails' => ['transactionId' => 'TX-1001'],
                'expiryTime' => '2026-12-28T19:48:49.897+03:00',
                'redirectUrl' => 'https://pg-uat.zaincash.iq/pay/TX-1001',
            ]),
        ]);

        $checkout = ZainCash::createPayment($this->payment());

        $this->assertSame('TX-1001', $checkout->transactionId);
        $this->assertSame('https://pg-uat.zaincash.iq/pay/TX-1001', $checkout->redirectUrl);
        $this->assertSame(self::REF, $checkout->externalReferenceId);
        $this->assertSame('2026-12-28T16:48:49+00:00', $checkout->expiresAt?->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM));

        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE.'/oauth2/token'
            && $request->method() === 'POST'
            && $request['grant_type'] === 'client_credentials'
            && $request['client_id'] === self::CLIENT_ID
            && $request['client_secret'] === self::CLIENT_SECRET
            && $request['scope'] === 'payment:read payment:write reverse:write');

        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE.'/api/v2/payment-gateway/transaction/init'
            && $this->sentWithBearer($request)
            && $request->isJson()
            && $request->data() === [
                'externalReferenceId' => self::REF,
                'orderId' => 'INV-77',
                'serviceType' => self::SERVICE_TYPE,
                'amount' => ['value' => '25000', 'currency' => 'IQD'],
                'redirectUrls' => [
                    'successUrl' => 'https://crm.test/pay/return',
                    'failureUrl' => 'https://crm.test/pay/return?failed=1',
                ],
                'language' => 'en',
            ]);
    }

    public function test_language_is_sent_the_way_zaincash_writes_it(): void
    {
        foreach (['en' => 'en', 'AR' => 'ar', 'Ku' => 'ku', 'ckb' => 'ku', 'fr' => 'en'] as $given => $sent) {
            $this->assertSame($sent, $this->payment(['language' => $given])->values('IQD', null)['language']);
        }
    }

    public function test_without_a_service_type_nothing_is_sent_and_it_counts_as_not_configured(): void
    {
        config()->set('zaincash.credentials.test.service_type', '');
        $this->app->forgetInstance(ZainCashClient::class);
        ZainCash::clearResolvedInstances();

        $this->assertFalse(ZainCash::isConfigured());

        try {
            ZainCash::createPayment($this->payment());
            $this->fail('Expected ConfigurationException.');
        } catch (ConfigurationException $exception) {
            $this->assertStringContainsString('service_type', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_a_webhook_url_is_sent_only_once_its_field_name_is_configured(): void
    {
        Http::fake([
            '*/oauth2/token' => Http::response($this->tokenResponse()),
            '*/transaction/init' => Http::response(['transactionId' => 'TX-1', 'redirectUrl' => 'https://pg-uat.zaincash.iq/pay/TX-1']),
        ]);

        ZainCash::createPayment($this->payment(['webhookUrl' => 'https://crm.test/hook']));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/init') && ! str_contains($request->body(), 'crm.test/hook'));

        config()->set('zaincash.fields.init_request.webhook_url', 'notificationUrl');
        $this->app->forgetInstance(ZainCashClient::class);
        ZainCash::clearResolvedInstances();

        ZainCash::createPayment($this->payment(['webhookUrl' => 'https://crm.test/hook']));
        Http::assertSent(fn (Request $request): bool => ($request->data()['notificationUrl'] ?? null) === 'https://crm.test/hook');
    }

    public function test_the_access_token_is_reused_until_it_expires(): void
    {
        Http::fake([
            '*/oauth2/token' => Http::response($this->tokenResponse()),
            '*/transaction/inquiry/*' => Http::response($this->transaction()),
        ]);

        ZainCash::inquiry('TX-1001');
        ZainCash::inquiry('TX-1001');

        Http::assertSentCount(3);
    }

    public function test_a_rejected_access_token_is_renewed_once(): void
    {
        Http::fake([
            '*/oauth2/token' => Http::sequence()->push(['access_token' => 'old', 'expires_in' => 3600])->push($this->tokenResponse()),
            '*/transaction/inquiry/*' => Http::sequence()->push(['message' => 'token expired'], 401)->push($this->transaction()),
        ]);

        $this->assertTrue(ZainCash::inquiry('TX-1001')->isPaid());
    }

    public function test_a_reference_is_generated_when_none_is_given(): void
    {
        $request = PaymentRequest::fromArray(['amount' => 1000, 'successUrl' => 'https://crm.test/ok', 'failureUrl' => 'https://crm.test/no']);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $request->externalReferenceId);
        $this->assertNotSame($request->externalReferenceId, PaymentRequest::fromArray(['amount' => 1000, 'successUrl' => 'https://crm.test/ok', 'failureUrl' => 'https://crm.test/no'])->externalReferenceId);
    }

    public function test_invalid_payments_are_refused_before_anything_is_sent(): void
    {
        foreach ([
            ['amount' => 0],
            ['amount' => -5],
            ['amount' => 10.5],
            ['successUrl' => 'not a url'],
            ['failureUrl' => '/relative'],
            ['externalReferenceId' => ''],
        ] as $overrides) {
            try {
                $this->payment($overrides);
                $this->fail('Accepted '.json_encode($overrides));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        Http::assertNothingSent();
    }

    public function test_an_api_error_gives_its_message_but_never_the_credentials(): void
    {
        Http::fake([
            '*/oauth2/token' => Http::response($this->tokenResponse()),
            '*/transaction/init' => Http::response(['message' => 'Duplicate externalReferenceId'], 400),
        ]);

        try {
            ZainCash::createPayment($this->payment());
            $this->fail('Expected ApiException.');
        } catch (ApiException $exception) {
            $this->assertSame(400, $exception->httpStatus);
            $this->assertSame('Duplicate externalReferenceId', $exception->apiMessage);
            $this->assertStringContainsString('Duplicate externalReferenceId', $exception->getMessage());
            foreach ([self::CLIENT_SECRET, self::ACCESS_TOKEN, self::API_KEY] as $secret) {
                $this->assertStringNotContainsString($secret, $exception->getMessage());
            }
        }
    }

    public function test_a_refusal_sent_with_http_200_is_an_error_with_its_reason(): void
    {
        $refusal = fn (string $reason) => Http::response(['err' => ['msg' => $reason], 'redirectError' => false, 'redirectUrl' => null]);
        Http::fake([
            '*/oauth2/token' => Http::response($this->tokenResponse()),
            '*/transaction/init' => $refusal('Invalid Service Type'),
            '*/transaction/inquiry/*' => $refusal('Incorrect transaction ID'),
        ]);

        foreach ([
            'Invalid Service Type' => fn () => ZainCash::createPayment($this->payment()),
            'Incorrect transaction ID' => fn () => ZainCash::inquiry('TX-1001'),
        ] as $reason => $call) {
            try {
                $call();
                $this->fail("Expected ApiException for {$reason}.");
            } catch (ApiException $exception) {
                $this->assertSame($reason, $exception->apiMessage);
            }
        }
    }

    public function test_a_refused_token_request_throws_an_api_exception(): void
    {
        Http::fake(['*/oauth2/token' => Http::response(['error' => 'invalid_client'], 401)]);

        $this->expectException(ApiException::class);
        ZainCash::inquiry('TX-1001');
    }

    public function test_an_init_response_without_a_redirect_url_is_an_error(): void
    {
        Http::fake([
            '*/oauth2/token' => Http::response($this->tokenResponse()),
            '*/transaction/init' => Http::response(['transactionId' => 'TX-1']),
        ]);

        $this->expectException(ApiException::class);
        ZainCash::createPayment($this->payment());
    }

    public function test_network_failure_throws_a_connection_exception(): void
    {
        Http::fake([
            '*/oauth2/token' => Http::response($this->tokenResponse()),
            '*/transaction/init' => fn () => throw new HttpConnectionException('cURL error 28: Operation timed out'),
        ]);

        $this->expectException(ConnectionException::class);
        ZainCash::createPayment($this->payment());
    }

    public function test_payment_creation_is_never_retried(): void
    {
        $calls = 0;
        Http::fake([
            '*/oauth2/token' => Http::response($this->tokenResponse()),
            '*/transaction/init' => function () use (&$calls) {
                $calls++;

                throw new HttpConnectionException('timed out');
            },
        ]);

        try {
            ZainCash::createPayment($this->payment());
        } catch (ConnectionException) {
        }

        $this->assertSame(1, $calls);
    }

    public function test_inquiry_is_retried_after_a_connection_failure(): void
    {
        $calls = 0;
        Http::fake([
            '*/oauth2/token' => Http::response($this->tokenResponse()),
            '*/transaction/inquiry/*' => function () use (&$calls) {
                if (++$calls === 1) {
                    throw new HttpConnectionException('reset');
                }

                return Http::response($this->transaction());
            },
        ]);

        $this->assertTrue(ZainCash::inquiry('TX-1001')->isPaid());
        $this->assertSame(2, $calls);
    }

    public function test_every_request_has_timeouts(): void
    {
        $options = $this->app->make(ZainCashClient::class)->request()->getOptions();

        $this->assertSame(30, $options['timeout']);
        $this->assertSame(10, $options['connect_timeout']);
    }

    public function test_inquiry_reads_status_amount_and_reference(): void
    {
        Http::fake([
            '*/oauth2/token' => Http::response($this->tokenResponse()),
            self::BASE.'/api/v2/payment-gateway/transaction/inquiry/TX-1001' => Http::response($this->transaction('SUCCESS')),
        ]);

        $transaction = ZainCash::inquiry('TX-1001');

        $this->assertSame('TX-1001', $transaction->transactionId);
        $this->assertSame(TransactionStatus::Success, $transaction->status);
        $this->assertSame('SUCCESS', $transaction->statusRaw);
        $this->assertSame(25000, $transaction->amount);
        $this->assertSame('IQD', $transaction->currency);
        $this->assertSame(self::REF, $transaction->externalReferenceId);
        $this->assertSame('INV-77', $transaction->orderId);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && $this->sentWithBearer($request));
    }

    public function test_status_words_map_to_outcomes(): void
    {
        foreach ([
            'SUCCESS' => TransactionStatus::Success,
            // ZainCash's word for a finished reversal, not for a payment.
            'COMPLETED' => TransactionStatus::Pending,
            'OTP_SENT' => TransactionStatus::Pending,
            'CUSTOMER_AUTHENTICATION_REQUIRED' => TransactionStatus::Pending,
            'REFUNDED' => TransactionStatus::Reversed,
            'FAILED' => TransactionStatus::Failed,
            'EXPIRED' => TransactionStatus::Failed,
            'REVERSED' => TransactionStatus::Reversed,
            'PENDING' => TransactionStatus::Pending,
            'SOMETHING_NEW' => TransactionStatus::Pending,
        ] as $word => $expected) {
            $this->assertSame($expected, TransactionStatus::fromApi($word, (array) config('zaincash.statuses')), $word);
        }
    }

    public function test_confirm_accepts_a_matching_payment(): void
    {
        Http::fake([
            '*/oauth2/token' => Http::response($this->tokenResponse()),
            '*/transaction/inquiry/*' => Http::response($this->transaction('SUCCESS', 25000)),
        ]);

        $this->assertTrue(ZainCash::confirm('TX-1001', 25000, self::REF)->isPaid());
    }

    public function test_confirm_refuses_a_different_amount(): void
    {
        Http::fake([
            '*/oauth2/token' => Http::response($this->tokenResponse()),
            '*/transaction/inquiry/*' => Http::response($this->transaction('SUCCESS', 250)),
        ]);

        $this->expectException(PaymentMismatchException::class);
        ZainCash::confirm('TX-1001', 25000, self::REF);
    }

    public function test_confirm_refuses_another_orders_reference(): void
    {
        Http::fake([
            '*/oauth2/token' => Http::response($this->tokenResponse()),
            '*/transaction/inquiry/*' => Http::response($this->transaction('SUCCESS', 25000, 'another-reference')),
        ]);

        $this->expectException(PaymentMismatchException::class);
        ZainCash::confirm('TX-1001', 25000, self::REF);
    }

    public function test_confirm_refuses_another_currency(): void
    {
        Http::fake([
            '*/oauth2/token' => Http::response($this->tokenResponse()),
            '*/transaction/inquiry/*' => Http::response(array_replace_recursive($this->transaction(), ['transactionDetails' => ['amount' => ['currency' => 'USD']]])),
        ]);

        $this->expectException(PaymentMismatchException::class);
        ZainCash::confirm('TX-1001', 25000, self::REF);
    }

    public function test_confirm_refuses_a_transaction_without_an_amount(): void
    {
        $body = $this->transaction();
        unset($body['transactionDetails']['amount']);
        Http::fake([
            '*/oauth2/token' => Http::response($this->tokenResponse()),
            '*/transaction/inquiry/*' => Http::response($body),
        ]);

        $this->expectException(PaymentMismatchException::class);
        ZainCash::confirm('TX-1001', 25000);
    }

    public function test_reverse_posts_the_transaction(): void
    {
        Http::fake([
            '*/oauth2/token' => Http::response($this->tokenResponse()),
            self::BASE.'/api/v2/payment-gateway/transaction/reverse' => Http::response(['status' => 'COMPLETED', 'reversalReferenceId' => 'RV-1']),
        ]);

        $result = ZainCash::reverse('TX-1001', 'Customer cancelled');

        $this->assertSame(TransactionStatus::Reversed, $result->status);
        $this->assertFalse($result->isPaid());
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/transaction/reverse')
            && $this->sentWithBearer($request)
            && $request['transactionId'] === 'TX-1001'
            && $request['reason'] === 'Customer cancelled'
            && is_string($request['externalReferenceId']) && $request['externalReferenceId'] !== '');
    }

    public function test_missing_credentials_throw_before_any_request(): void
    {
        config()->set('zaincash.credentials.test.client_secret', null);
        $this->app->forgetInstance(ZainCashClient::class);
        ZainCash::clearResolvedInstances();

        $this->expectException(ConfigurationException::class);
        ZainCash::inquiry('TX-1001');
    }

    public function test_production_needs_its_own_host_and_credentials(): void
    {
        config()->set('zaincash.environment', 'production');
        $this->app->forgetInstance(ZainCashClient::class);
        ZainCash::clearResolvedInstances();

        $this->expectException(ConfigurationException::class);
        ZainCash::inquiry('TX-1001');
    }

    public function test_an_unknown_environment_is_refused(): void
    {
        config()->set('zaincash.environment', 'staging');
        $this->app->forgetInstance(ZainCashClient::class);
        ZainCash::clearResolvedInstances();

        $this->expectException(ConfigurationException::class);
        ZainCash::environment();
    }

    public function test_is_configured_reports_missing_credentials_without_throwing(): void
    {
        $this->assertTrue(ZainCash::isConfigured());

        config()->set('zaincash.credentials.test.api_key', '');
        $this->app->forgetInstance(ZainCashClient::class);
        ZainCash::clearResolvedInstances();

        $this->assertFalse(ZainCash::isConfigured());
    }
}
