<?php

namespace ESolution\BCAPayment\DTO;

use ESolution\BCAPayment\DTO\Concerns\NormalizesPartnerServiceId;
use ESolution\BCAPayment\Exceptions\BcaException;

class PaymentStatusRequest
{
    use NormalizesPartnerServiceId;

    public static function from(array $payload): array
    {
        $partnerServiceId = self::normalizePartnerServiceId($payload['partnerServiceId'] ?? '');
        $customerNo = (string) ($payload['customerNo'] ?? '');
        $virtualAccountNo = (string) ($payload['virtualAccountNo'] ?? '');
        $inquiryRequestId = $payload['inquiryRequestId'] ?? null;
        $paymentRequestId = $payload['paymentRequestId'] ?? null;

        if ($partnerServiceId === '') {
            throw new BcaException('partnerServiceId is required for payment status.');
        }

        if ($customerNo === '' || strlen($customerNo) > 18) {
            throw new BcaException('customerNo is required for payment status and must be <= 18 characters.');
        }

        if ($virtualAccountNo === '') {
            throw new BcaException('virtualAccountNo is required for payment status.');
        }

        if ($inquiryRequestId === null || $inquiryRequestId === '') {
            throw new BcaException('inquiryRequestId is required for payment status.');
        }

        $data = $payload;
        $data['partnerServiceId'] = $partnerServiceId;
        $data['customerNo'] = $customerNo;
        $data['virtualAccountNo'] = $virtualAccountNo;
        $data['inquiryRequestId'] = $inquiryRequestId;
        $data['paymentRequestId'] = $paymentRequestId ?? $inquiryRequestId;

        return $data;
    }
}
