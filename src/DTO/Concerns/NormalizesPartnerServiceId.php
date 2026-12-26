<?php

namespace ESolution\BCAPayment\DTO\Concerns;

trait NormalizesPartnerServiceId
{
    /**
     * Last 8 chars, left-padded with spaces to 8 (BCA format).
     * A blank value stays '' so the DTO's required check still rejects it.
     */
    protected static function normalizePartnerServiceId(string $partnerServiceId): string
    {
        if (trim($partnerServiceId) === '') {
            return '';
        }

        return str_pad(substr($partnerServiceId, -8), 8, ' ', STR_PAD_LEFT);
    }
}
