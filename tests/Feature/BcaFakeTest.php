<?php

namespace ESolution\BCAPayment\Tests\Feature;

use ESolution\BCAPayment\Exceptions\BcaException;
use ESolution\BCAPayment\Exceptions\BcaRequestException;
use ESolution\BCAPayment\Facades\Bca;
use ESolution\BCAPayment\Testing\BcaFake;
use ESolution\BCAPayment\Tests\TestCase;
use Illuminate\Http\Client\ConnectionException;

class BcaFakeTest extends TestCase
{
    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        // The shared fixture key is not a valid RSA pair (fine for signing-only tests); BcaFake verifies, so let it generate one.
        $app['config']->set('bca.private_key', null);
    }

    private function payment(): array
    {
        return [
            'partnerServiceId' => '123', 'customerNo' => '987654', 'virtualAccountNo' => '123987654',
            'virtualAccountName' => 'John Doe', 'paymentRequestId' => 'PAY-1', 'channelCode' => '6011',
            'paidAmount' => ['value' => '10000.00'], 'totalAmount' => ['value' => '10000.00'], 'flagAdvise' => 'N',
        ];
    }

    private function inquiry(): array
    {
        return [
            'partnerServiceId' => '123', 'customerNo' => '987654', 'virtualAccountNo' => '123987654',
            'channelCode' => '6011', 'amount' => ['value' => '10000.00'], 'inquiryRequestId' => 'REQ-1',
        ];
    }

    public function test_happy_path_with_generated_credentials(): void
    {
        config(['bca.client_secret' => null]);
        $fake = BcaFake::fake();

        $inquiry = Bca::inquiry($this->inquiry());
        $payment = Bca::payment($this->payment());
        $status = Bca::paymentStatus(['partnerServiceId' => '123', 'customerNo' => '987654', 'virtualAccountNo' => '123987654', 'inquiryRequestId' => 'REQ-1']);

        $this->assertSame('2002400', $inquiry['responseCode']);
        $this->assertSame('REQ-1', $inquiry['virtualAccountData']['inquiryRequestId']);
        $this->assertSame('00', $payment['virtualAccountData']['paymentFlagStatus']);
        $this->assertSame('PAY-1', $payment['virtualAccountData']['paymentRequestId']);
        $this->assertSame('2002600', $status['responseCode']);
        $fake->assertInquirySent(fn (array $body) => $body['inquiryRequestId'] === 'REQ-1');
        $fake->assertPaymentSent(fn (array $body) => $body['paidAmount']['value'] === '10000.00');
        $fake->assertStatusChecked();
    }

    public function test_overrides_merge_into_success_body(): void
    {
        BcaFake::fake(['payment' => ['virtualAccountData' => ['paymentFlagStatus' => '01']]]);

        $this->assertSame('01', Bca::payment($this->payment())['virtualAccountData']['paymentFlagStatus']);
    }

    public function test_fake_rejects_a_wrong_signature(): void
    {
        BcaFake::fake();

        try {
            Bca::withConfig(['client_secret' => 'not-the-configured-secret'])->inquiry($this->inquiry());
            $this->fail('Expected signature rejection.');
        } catch (BcaRequestException $e) {
            $this->assertSame(401, $e->httpStatus);
            $this->assertSame('4012400', $e->responseCode);
        }
    }

    public function test_payment_5xx_is_outcome_unknown_and_not_retried(): void
    {
        config(['bca.retry_times' => 3]);
        $fake = BcaFake::fake()->failNext('payment', 504);

        try {
            Bca::payment($this->payment());
            $this->fail('Expected failure.');
        } catch (BcaRequestException $e) {
            $this->assertSame(504, $e->httpStatus);
            $this->assertSame('5042500', $e->responseCode);
            $this->assertTrue($e->outcomeUnknown);
            $this->assertFalse($e->retryable);
        }
        $fake->assertPaymentSentTimes(1);
    }

    public function test_payment_timeout_is_outcome_unknown(): void
    {
        BcaFake::fake()->failNext('payment', new ConnectionException('timeout'));

        try {
            Bca::payment($this->payment());
            $this->fail('Expected failure.');
        } catch (BcaRequestException $e) {
            $this->assertTrue($e->outcomeUnknown);
        }
    }

    public function test_inquiry_4xx_is_not_outcome_unknown(): void
    {
        BcaFake::fake()->failNext('inquiry', 400);

        try {
            Bca::inquiry($this->inquiry());
            $this->fail('Expected failure.');
        } catch (BcaRequestException $e) {
            $this->assertSame('4002400', $e->responseCode);
            $this->assertFalse($e->outcomeUnknown);
        }
    }

    public function test_inquiry_5xx_is_retried_then_succeeds(): void
    {
        config(['bca.retry_times' => 2]);
        BcaFake::fake()->failNext('inquiry', 500);

        $this->assertSame('2002400', Bca::inquiry($this->inquiry())['responseCode']);
    }

    public function test_fake_refuses_to_run_outside_tests(): void
    {
        $this->app['env'] = 'production';

        try {
            $this->expectException(\LogicException::class);
            BcaFake::fake();
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function test_fake_rejects_a_wrong_client_key_or_partner_id(): void
    {
        BcaFake::fake();

        foreach ([['client_id' => 'someone-else'], ['partner_id' => '99999']] as $config) {
            try {
                Bca::withConfig($config)->inquiry($this->inquiry());
                $this->fail('Expected rejection.');
            } catch (BcaRequestException $e) {
                $this->assertSame(401, $e->httpStatus);
            }
        }
    }

    public function test_validation_error_sends_nothing(): void
    {
        $fake = BcaFake::fake();

        try {
            Bca::payment(['partnerServiceId' => '']);
        } catch (BcaException) {
        }
        $fake->assertNothingSent();
    }
}
