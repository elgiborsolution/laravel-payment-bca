<?php

namespace ESolution\BCAPayment\Tests\Feature;

use ESolution\BCAPayment\BcaManager;
use ESolution\BCAPayment\DTO\InquiryRequest;
use ESolution\BCAPayment\DTO\PaymentRequest;
use ESolution\BCAPayment\DTO\PaymentStatusRequest;
use ESolution\BCAPayment\Exceptions\BcaException;
use ESolution\BCAPayment\Tests\TestCase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

class PartnerServiceIdValidationTest extends TestCase
{
    private const PAYLOADS = [
        'inquiry' => [
            'customerNo' => '987654', 'virtualAccountNo' => '123987654', 'channelCode' => '6011',
            'amount' => ['value' => '10000', 'currency' => 'IDR'], 'inquiryRequestId' => 'REQ-1',
        ],
        'payment' => [
            'customerNo' => '987654', 'virtualAccountNo' => '123987654', 'virtualAccountName' => 'John Doe',
            'paymentRequestId' => 'PAY-1', 'channelCode' => '6011', 'flagAdvise' => 'N',
            'paidAmount' => ['value' => '10000', 'currency' => 'IDR'],
            'totalAmount' => ['value' => '10000', 'currency' => 'IDR'],
        ],
        'paymentStatus' => [
            'customerNo' => '987654', 'virtualAccountNo' => '123987654', 'inquiryRequestId' => 'REQ-1',
        ],
    ];

    private const DTOS = [
        'inquiry' => [InquiryRequest::class, 'inquiry'],
        'payment' => [PaymentRequest::class, 'payment'],
        'paymentStatus' => [PaymentStatusRequest::class, 'payment status'],
    ];

    public static function blankCases(): array
    {
        $cases = [];
        foreach (array_keys(self::PAYLOADS) as $method) {
            $cases["$method missing"] = [$method, null];
            $cases["$method empty"] = [$method, ''];
            $cases["$method spaces"] = [$method, '   '];
        }

        return $cases;
    }

    #[DataProvider('blankCases')]
    public function test_blank_partner_service_id_is_rejected_before_sending(string $method, ?string $value): void
    {
        Http::fake();
        $payload = self::PAYLOADS[$method];
        if ($value !== null) {
            $payload['partnerServiceId'] = $value;
        }

        try {
            $this->app->make(BcaManager::class)->{$method}($payload);
            $this->fail('Expected BcaException for blank partnerServiceId.');
        } catch (BcaException $e) {
            $this->assertSame('partnerServiceId is required for '.self::DTOS[$method][1].'.', $e->getMessage());
        }

        Http::assertNothingSent();
    }

    public static function dtoCases(): array
    {
        return array_combine(array_keys(self::DTOS), array_map(fn ($m) => [$m], array_keys(self::DTOS)));
    }

    #[DataProvider('dtoCases')]
    public function test_valid_partner_service_id_is_still_padded_and_trimmed(string $method): void
    {
        $dto = self::DTOS[$method][0];

        $this->assertSame('     123', $dto::from(self::PAYLOADS[$method] + ['partnerServiceId' => '123'])['partnerServiceId']);
        $this->assertSame('34567890', $dto::from(self::PAYLOADS[$method] + ['partnerServiceId' => '1234567890'])['partnerServiceId']);
    }
}
