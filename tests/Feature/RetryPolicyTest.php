<?php

namespace ESolution\BCAPayment\Tests\Feature;

use ESolution\BCAPayment\BcaManager;
use ESolution\BCAPayment\Exceptions\BcaRequestException;
use ESolution\BCAPayment\Tests\TestCase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class RetryPolicyTest extends TestCase
{
    private const TOKEN_URL = 'https://api.example.test/openapi/v1.0/access-token/b2b';

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('bca.retry_times', 3);
    }

    private function paymentPayload(): array
    {
        return [
            'partnerServiceId' => '123',
            'customerNo' => '987654',
            'virtualAccountNo' => '123987654',
            'virtualAccountName' => 'John Doe',
            'paymentRequestId' => 'PAY-1',
            'channelCode' => '6011',
            'paidAmount' => ['value' => '10000', 'currency' => 'IDR'],
            'totalAmount' => ['value' => '10000', 'currency' => 'IDR'],
            'flagAdvise' => 'N',
        ];
    }

    private function sentTo(string $suffix): int
    {
        return Http::recorded(fn (Request $r) => str_ends_with($r->url(), $suffix))->count();
    }

    public function test_payment_is_not_retried_on_server_error(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(['accessToken' => 'T', 'expiresIn' => 900]),
            '*/transfer-va/payment' => Http::sequence()
                ->push(['responseCode' => '5002600', 'responseMessage' => 'Error'], 500)
                ->push(['responseCode' => '2002500', 'responseMessage' => 'OK'], 200),
        ]);

        try {
            $this->app->make(BcaManager::class)->payment($this->paymentPayload());
            $this->fail('Expected BcaRequestException');
        } catch (BcaRequestException $e) {
            $this->assertSame('5002600', $e->responseCode);
            $this->assertFalse($e->retryable, 'payment errors must not be flagged retryable');
        }

        $this->assertSame(1, $this->sentTo('/transfer-va/payment'));
    }

    public function test_payment_is_not_retried_on_connection_error(): void
    {
        $calls = 0;
        Http::fake([
            self::TOKEN_URL => Http::response(['accessToken' => 'T', 'expiresIn' => 900]),
            '*/transfer-va/payment' => function () use (&$calls) {
                $calls++;
                throw new ConnectionException('timeout');
            },
        ]);

        try {
            $this->app->make(BcaManager::class)->payment($this->paymentPayload());
            $this->fail('Expected BcaRequestException');
        } catch (BcaRequestException $e) {
            $this->assertTrue($e->outcomeUnknown);
            $this->assertFalse($e->retryable);
        }

        $this->assertSame(1, $calls);
    }

    public function test_status_inquiry_is_retried_on_server_error(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(['accessToken' => 'T', 'expiresIn' => 900]),
            '*/transfer-va/status' => Http::sequence()
                ->push(['responseCode' => '5002600'], 500)
                ->push(['responseCode' => '2002600', 'responseMessage' => 'OK'], 200),
        ]);

        $res = $this->app->make(BcaManager::class)->paymentStatus([
            'partnerServiceId' => '123', 'customerNo' => '987654', 'virtualAccountNo' => '123987654', 'inquiryRequestId' => 'R1',
        ]);

        $this->assertSame('2002600', $res['responseCode']);
        $this->assertSame(2, $this->sentTo('/transfer-va/status'));

        $ids = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/transfer-va/status'))
            ->map(fn ($pair) => $pair[0]->header('X-EXTERNAL-ID')[0])->all();
        $this->assertCount(2, array_unique($ids), 'each attempt needs a fresh X-EXTERNAL-ID');
    }

    public function test_status_client_error_is_not_retried_and_maps_to_package_exception(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(['accessToken' => 'T', 'expiresIn' => 900]),
            '*/transfer-va/status' => Http::response(['responseCode' => '4012601', 'responseMessage' => 'Unauthorized'], 401),
        ]);

        $this->expectException(BcaRequestException::class);
        try {
            $this->app->make(BcaManager::class)->paymentStatus([
                'partnerServiceId' => '123', 'customerNo' => '987654', 'virtualAccountNo' => '123987654', 'inquiryRequestId' => 'R1',
            ]);
        } finally {
            $this->assertSame(1, $this->sentTo('/transfer-va/status'));
        }
    }
}
