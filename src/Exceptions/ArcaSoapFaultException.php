<?php

declare(strict_types=1);

namespace LaPyme\Facturas\Exceptions;

final class ArcaSoapFaultException extends ArcaException
{
    public function __construct(
        string $message,
        public readonly ?string $faultCode = null,
    ) {
        parent::__construct($message);
    }
}
