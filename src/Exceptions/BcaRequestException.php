<?php

namespace ESolution\BCAPayment\Exceptions;

class BcaRequestException extends BcaException
{
    public function __construct(
        string $message,
        public readonly ?int $httpStatus = null,
        public readonly ?string $responseCode = null,
        public readonly ?string $responseMessage = null,
        public readonly mixed $responseBody = null,
        public readonly bool $retryable = false,
        array $context = [],
        // True when the request may have reached BCA (timeout / connection drop): query status, do not resend.
        public readonly bool $outcomeUnknown = false
    ) {
        parent::__construct($message, $context);
    }
}
