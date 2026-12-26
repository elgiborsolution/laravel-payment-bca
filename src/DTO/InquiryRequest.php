<?php

namespace ESolution\BCAPayment\DTO;

use Carbon\Carbon;
use ESolution\BCAPayment\DTO\Concerns\NormalizesPartnerServiceId;
use ESolution\BCAPayment\Exceptions\BcaException;

class InquiryRequest
{
    use NormalizesPartnerServiceId;

    public static function from(array $payload): array
    {
        $partnerServiceId = self::normalizePartnerServiceId($payload['partnerServiceId'] ?? '');
        $customerNo = (string) ($payload['customerNo'] ?? '');
        $virtualAccountNo = (string) ($payload['virtualAccountNo'] ?? '');
        $channelCode = (string) ($payload['channelCode'] ?? '');
        $amountValue = $payload['amount']['value'] ?? null;
        $amountCurrency = $payload['amount']['currency'] ?? 'IDR';
        $trxDateInit = $payload['trxDateInit'] ?? Carbon::now()->format('Y-m-d\TH:i:sP');
        $inquiryRequestId = $payload['inquiryRequestId'] ?? null;

        if ($partnerServiceId === '') {
            throw new BcaException('partnerServiceId is required for inquiry.');
        }

        if ($customerNo === '') {
            throw new BcaException('customerNo is required for inquiry.');
        }

        if (strlen($customerNo) > 18) {
            throw new BcaException('customerNo must be 18 characters or less.');
        }

        if ($virtualAccountNo === '') {
            throw new BcaException('virtualAccountNo is required for inquiry.');
        }

        if ($channelCode === '') {
            throw new BcaException('channelCode is required for inquiry.');
        }

        if ($amountValue === null || $amountValue === '') {
            throw new BcaException('amount.value is required for inquiry.');
        }

        if ($inquiryRequestId === null || $inquiryRequestId === '') {
            throw new BcaException('inquiryRequestId is required.');
        }

        $data = $payload;
        $data['partnerServiceId'] = $partnerServiceId;
        $data['customerNo'] = $customerNo;
        $data['virtualAccountNo'] = $virtualAccountNo;
        $data['channelCode'] = $channelCode;
        $data['trxDateInit'] = $trxDateInit;
        $data['inquiryRequestId'] = $inquiryRequestId;
        $data['amount'] = [
            'value' => (string) $amountValue,
            'currency' => $amountCurrency,
        ];

        return $data;
    }
}
