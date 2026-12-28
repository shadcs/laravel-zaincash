<?php

namespace Ferga\ZainCash\Tests\Feature;

use Ferga\ZainCash\Events\PaymentFailed;
use Ferga\ZainCash\Events\PaymentReversed;
use Ferga\ZainCash\Events\PaymentSucceeded;
use Ferga\ZainCash\Events\WebhookReceived;
use Ferga\ZainCash\Exceptions\InvalidTokenException;
use Ferga\ZainCash\Exceptions\PaymentMismatchException;
use Ferga\ZainCash\Facades\ZainCash;
use Ferga\ZainCash\Tests\TestCase;
use Illuminate\Http\Client\ConnectionException as HttpConnectionException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

class RedirectAndWebhookTest extends TestCase
{
    private const string REF = 'b3f1c1de-8a55-4bb5-9d61-3c0d0b7c8f10';

    private const array EVENTS = [WebhookReceived::class, PaymentSucceeded::class, PaymentFailed::class, PaymentReversed::class];

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake(self::EVENTS);
    }

    private function fakeApi(string $status = 'SUCCESS', int $amount = 25000): void
    {
        Http::fake([
            '*/oauth2/token' => Http::response($this->tokenResponse()),
            '*/transaction/inquiry/TX-1001' => Http::response($this->transaction($status, $amount)),
        ]);
    }

    public function test_redirect_token_is_confirmed_with_the_api(): void
    {
        $this->fakeApi();

        $transaction = ZainCash::verifyRedirect($this->jwt(['transactionId' => 'TX-1001', 'status' => 'SUCCESS']), 25000, self::REF);

        $this->assertTrue($transaction->isPaid());
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/transaction/inquiry/TX-1001'));
    }

    public function test_redirect_saying_success_is_not_trusted_when_the_api_says_failed(): void
    {
        $this->fakeApi('FAILED');

        $transaction = ZainCash::verifyRedirect($this->jwt(['transactionId' => 'TX-1001', 'status' => 'SUCCESS']), 25000, self::REF);

        $this->assertFalse($transaction->isPaid());
        $this->assertTrue($transaction->isFailed());
    }

    public function test_tampered_redirect_token_is_rejected_without_calling_the_api(): void
    {
        $this->expectException(InvalidTokenException::class);

        try {
            ZainCash::verifyRedirect($this->jwt(['transactionId' => 'TX-1001'], key: 'forged'), 25000);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_expired_redirect_token_is_rejected(): void
    {
        $this->expectException(InvalidTokenException::class);
        ZainCash::verifyRedirect($this->jwt(['transactionId' => 'TX-1001', 'exp' => time() - 3600]), 25000);
    }

    public function test_redirect_for_a_different_amount_is_rejected(): void
    {
        $this->fakeApi('SUCCESS', 1000);

        $this->expectException(PaymentMismatchException::class);
        ZainCash::verifyRedirect($this->jwt(['transactionId' => 'TX-1001']), 25000, self::REF);
    }

    public function test_redirect_token_for_another_order_is_rejected(): void
    {
        $this->fakeApi();

        $this->expectException(PaymentMismatchException::class);
        ZainCash::verifyRedirect($this->jwt(['transactionId' => 'TX-1001', 'externalReferenceId' => 'other-order']), 25000, self::REF);
    }

    public function test_redirect_token_without_a_transaction_id_is_rejected(): void
    {
        $this->expectException(InvalidTokenException::class);
        ZainCash::verifyRedirect($this->jwt(['status' => 'SUCCESS']), 25000);
    }

    public function test_webhook_fires_events_after_the_api_confirms(): void
    {
        $this->fakeApi();

        $this->postJson('/zaincash/webhook', ['token' => $this->jwt(['transactionId' => 'TX-1001', 'status' => 'SUCCESS'])])
            ->assertOk()
            ->assertJson(['received' => true]);

        Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $event): bool => $event->transaction->transactionId === 'TX-1001');
        Event::assertDispatched(PaymentSucceeded::class, fn (PaymentSucceeded $event): bool => $event->transaction->amount === 25000
            && $event->transaction->matches(25000, self::REF)
            && $event->claims['status'] === 'SUCCESS');
        Event::assertNotDispatched(PaymentFailed::class);
    }

    public function test_a_webhook_as_zaincash_sends_it_is_understood(): void
    {
        $this->fakeApi();

        $token = $this->jwt([
            'eventType' => 'STATUS_CHANGED',
            'eventId' => 'evt-1',
            'data' => ['transactionId' => 'TX-1001', 'orderId' => 'INV-77', 'currentStatus' => 'SUCCESS'],
        ]);

        $this->postJson('/zaincash/webhook', ['webhook_token' => $token])->assertOk();
        Event::assertDispatched(PaymentSucceeded::class);
    }

    public function test_the_order_id_in_a_token_is_not_taken_for_the_reference(): void
    {
        $this->fakeApi();

        $token = $this->jwt(['data' => ['transactionId' => 'TX-1001', 'orderId' => 'INV-77', 'currentStatus' => 'SUCCESS']]);

        $this->assertTrue(ZainCash::verifyRedirect($token, 25000, self::REF)->isPaid());
    }

    public function test_webhook_token_can_come_as_a_bearer_header(): void
    {
        $this->fakeApi();

        $this->postJson('/zaincash/webhook', [], ['Authorization' => 'Bearer '.$this->jwt(['transactionId' => 'TX-1001'])])->assertOk();

        Event::assertDispatched(PaymentSucceeded::class);
    }

    public function test_the_same_webhook_twice_fires_events_once(): void
    {
        $this->fakeApi();
        $token = $this->jwt(['transactionId' => 'TX-1001', 'status' => 'SUCCESS']);

        $this->postJson('/zaincash/webhook', ['token' => $token])->assertOk();
        $this->postJson('/zaincash/webhook', ['token' => $token])->assertOk()->assertJson(['duplicate' => true]);

        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
        Event::assertDispatchedTimes(WebhookReceived::class, 1);
    }

    public function test_webhook_status_comes_from_the_api_not_the_token(): void
    {
        $this->fakeApi('FAILED');

        $this->postJson('/zaincash/webhook', ['token' => $this->jwt(['transactionId' => 'TX-1001', 'status' => 'SUCCESS'])])->assertOk();

        Event::assertDispatched(PaymentFailed::class);
        Event::assertNotDispatched(PaymentSucceeded::class);
    }

    public function test_a_reversal_fires_its_own_event(): void
    {
        $this->fakeApi('REVERSED');

        $this->postJson('/zaincash/webhook', ['token' => $this->jwt(['transactionId' => 'TX-1001'])])->assertOk();

        Event::assertDispatched(PaymentReversed::class);
    }

    public function test_a_pending_transaction_fires_only_the_received_event(): void
    {
        $this->fakeApi('PENDING');

        $this->postJson('/zaincash/webhook', ['token' => $this->jwt(['transactionId' => 'TX-1001'])])->assertOk();

        Event::assertDispatched(WebhookReceived::class);
        Event::assertNotDispatched(PaymentSucceeded::class);
        Event::assertNotDispatched(PaymentFailed::class);
    }

    public function test_a_tampered_webhook_is_rejected(): void
    {
        $this->postJson('/zaincash/webhook', ['token' => $this->jwt(['transactionId' => 'TX-1001'], key: 'forged')])->assertUnauthorized();

        Http::assertNothingSent();
        Event::assertNothingDispatched();
    }

    public function test_an_expired_webhook_is_rejected(): void
    {
        $this->postJson('/zaincash/webhook', ['token' => $this->jwt(['transactionId' => 'TX-1001', 'exp' => time() - 3600])])->assertUnauthorized();

        Event::assertNothingDispatched();
    }

    public function test_a_webhook_without_a_token_is_rejected(): void
    {
        $this->postJson('/zaincash/webhook', ['transactionId' => 'TX-1001', 'status' => 'SUCCESS'])->assertUnprocessable();

        Http::assertNothingSent();
        Event::assertNothingDispatched();
    }

    public function test_webhook_answers_503_when_zaincash_cannot_be_reached_so_it_is_sent_again(): void
    {
        $reachable = false;
        Http::fake([
            '*/oauth2/token' => Http::response($this->tokenResponse()),
            '*/transaction/inquiry/*' => function () use (&$reachable) {
                if (! $reachable) {
                    throw new HttpConnectionException('timed out');
                }

                return Http::response($this->transaction());
            },
        ]);
        $token = $this->jwt(['transactionId' => 'TX-1001']);

        $this->postJson('/zaincash/webhook', ['token' => $token])->assertStatus(503);
        Event::assertNothingDispatched();

        // The retry, once ZainCash answers again, is processed normally.
        $reachable = true;
        $this->postJson('/zaincash/webhook', ['token' => $token])->assertOk();
        Event::assertDispatched(PaymentSucceeded::class);
    }

    public function test_the_route_is_named_and_can_be_moved(): void
    {
        $this->assertSame(url('zaincash/webhook'), route('zaincash.webhook'));
    }
}
