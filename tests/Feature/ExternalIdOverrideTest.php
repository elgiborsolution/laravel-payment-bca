<?php

namespace ESolution\BCAPayment\Tests\Feature;

use ESolution\BCAPayment\BcaManager;
use ESolution\BCAPayment\Exceptions\BcaRequestException;
use ESolution\BCAPayment\Tests\TestCase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ExternalIdOverrideTest extends TestCase
{
    private function fake(): void
    {
        Http::fake([
            '*/access-token/b2b' => Http::response(['accessToken' => 'T', 'expiresIn' => 900]),
            '*/transfer-va/*' => Http::response(['responseCode' => '2002500']),
        ]);
    }

    private function payment(array $headers): array
    {
        return $this->app->make(BcaManager::class)->payment([
            'partnerServiceId' => '123', 'customerNo' => '987654', 'virtualAccountNo' => '123987654',
            'virtualAccountName' => 'John Doe', 'paymentRequestId' => 'PAY-1', 'channelCode' => '6011',
            'paidAmount' => ['value' => '10000', 'currency' => 'IDR'], 'totalAmount' => ['value' => '10000', 'currency' => 'IDR'],
            'flagAdvise' => 'N',
        ], $headers);
    }

    public static function invalidIds(): array
    {
        return [
            'non-numeric' => ['ABC-123'],
            'CRLF injection' => ["123\r\nX-Evil: 1"],
            'too long' => [str_repeat('1', 37)],
            'empty' => [''],
            'lowercase key' => ['12a', 'x-external-id'],
        ];
    }

    /** @dataProvider invalidIds */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidIds')]
    public function test_invalid_override_is_rejected_before_any_request(string $id, string $key = 'X-EXTERNAL-ID'): void
    {
        $this->fake();
        try {
            $this->payment([$key => $id]);
            $this->fail('expected BcaRequestException');
        } catch (BcaRequestException $e) {
            $this->assertStringContainsString('X-EXTERNAL-ID', $e->getMessage());
        }
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/transfer-va/'));
    }

    public function test_valid_override_is_sent_as_is_and_cannot_be_reused_the_same_day(): void
    {
        $this->fake();
        $this->payment(['X-EXTERNAL-ID' => '000123456789']);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/payment') && $r->header('X-EXTERNAL-ID') === ['000123456789']);

        $this->expectException(BcaRequestException::class);
        $this->payment(['x-external-id' => '000123456789']);
    }

    public function test_token_connection_error_is_wrapped(): void
    {
        Http::fake(['*' => fn () => throw new ConnectionException('timeout')]);
        try {
            $this->app->make(BcaManager::class)->token();
            $this->fail('expected BcaRequestException');
        } catch (BcaRequestException $e) {
            $this->assertTrue($e->retryable, 'no transaction was sent, so retrying is safe');
            $this->assertFalse($e->outcomeUnknown);
        }
    }

    public function test_token_failure_does_not_burn_the_callers_external_id(): void
    {
        $calls = 0;
        Http::fake([
            '*/access-token/b2b' => function () use (&$calls) {
                if ($calls++ === 0) {
                    throw new ConnectionException('timeout');
                }

                return Http::response(['accessToken' => 'T', 'expiresIn' => 900]);
            },
            '*/transfer-va/*' => Http::response(['responseCode' => '2002500']),
        ]);

        try {
            $this->payment(['X-EXTERNAL-ID' => '555']);
            $this->fail('expected BcaRequestException');
        } catch (BcaRequestException $e) {
            $this->assertTrue($e->retryable);
        }

        $this->assertSame('2002500', $this->payment(['X-EXTERNAL-ID' => '555'])['responseCode']);
    }

    public function test_external_id_is_kept_when_the_transaction_outcome_is_unknown(): void
    {
        Http::fake([
            '*/access-token/b2b' => Http::response(['accessToken' => 'T', 'expiresIn' => 900]),
            '*/transfer-va/*' => fn () => throw new ConnectionException('timeout'),
        ]);
        try {
            $this->payment(['X-EXTERNAL-ID' => '777']);
        } catch (BcaRequestException $e) {
            $this->assertTrue($e->outcomeUnknown);
        }

        $this->expectExceptionMessage('already used today');
        $this->payment(['X-EXTERNAL-ID' => '777']);
    }

    public function test_non_shared_cache_store_in_production_logs_a_warning(): void
    {
        $this->fake();
        $this->app['env'] = 'production';
        Log::spy();

        $this->payment(['X-EXTERNAL-ID' => '888']);

        Log::shouldHaveReceived('warning')->withArgs(fn ($msg) => str_contains($msg, 'non-shared cache store'))->once();
    }
}
