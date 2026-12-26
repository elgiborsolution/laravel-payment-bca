<?php

namespace ESolution\BCAPayment\DTO;

use Carbon\Carbon;
use ESolution\BCAPayment\DTO\Concerns\NormalizesPartnerServiceId;
use ESolution\BCAPayment\Exceptions\BcaException;

class PaymentRequest
{
    use NormalizesPartnerServiceId;

    public static function from(array $payload): array
    {
        $partnerServiceId = self::normalizePartnerServiceId($payload['partnerServiceId'] ?? '');
        $customerNo = (string) ($payload['customerNo'] ?? '');
        $virtualAccountNo = (string) ($payload['virtualAccountNo'] ?? '');
        $virtualAccountName = (string) ($payload['virtualAccountName'] ?? '');
        $paymentRequestId = $payload['paymentRequestId'] ?? null;
        $channelCode = (string) ($payload['channelCode'] ?? '');
        $trxDateTime = $payload['trxDateTime'] ?? Carbon::now()->format('Y-m-d\TH:i:sP');
        $flagAdvise = strtoupper((string) ($payload['flagAdvise'] ?? ''));

        if ($partnerServiceId === '') {
            throw new BcaException('partnerServiceId is required for payment.');
        }

        if ($customerNo === '' || strlen($customerNo) > 18) {
            throw new BcaException('customerNo is required for payment and must be <= 18 characters.');
        }

        if ($virtualAccountNo === '') {
            throw new BcaException('virtualAccountNo is required for payment.');
        }

        if ($virtualAccountName === '') {
            throw new BcaException('virtualAccountName is required for payment.');
        }

        if (empty($paymentRequestId)) {
            throw new BcaException('paymentRequestId is required for payment.');
        }

        if ($channelCode === '') {
            throw new BcaException('channelCode is required for payment.');
        }

        if (! in_array($flagAdvise, ['N', 'Y'], true)) {
            throw new BcaException('flagAdvise must be N or Y.');
        }

        $paidAmountValue = $payload['paidAmount']['value'] ?? null;
        $paidAmountCurrency = $payload['paidAmount']['currency'] ?? 'IDR';
        $totalAmountValue = $payload['totalAmount']['value'] ?? null;
        $totalAmountCurrency = $payload['totalAmount']['currency'] ?? 'IDR';

        foreach ([['paidAmount', $paidAmountValue], ['totalAmount', $totalAmountValue]] as [$field, $value]) {
            if ($value === null || $value === '') {
                throw new BcaException("{$field}.value is required for payment.");
            }
        }

        $data = $payload;
        $data['partnerServiceId'] = $partnerServiceId;
        $data['customerNo'] = $customerNo;
        $data['virtualAccountNo'] = $virtualAccountNo;
        $data['virtualAccountName'] = $virtualAccountName;
        $data['paymentRequestId'] = $paymentRequestId;
        $data['channelCode'] = $channelCode;
        $data['trxDateTime'] = $trxDateTime;
        $data['flagAdvise'] = $flagAdvise;
        $data['paidAmount'] = [
            'value' => (string) $paidAmountValue,
            'currency' => $paidAmountCurrency,
        ];
        $data['totalAmount'] = [
            'value' => (string) $totalAmountValue,
            'currency' => $totalAmountCurrency,
        ];

        return $data;
    }
}
