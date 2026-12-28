<?php

declare(strict_types=1);

namespace Pabloperez38\Facturas\Exceptions;

final class ArcaSoapFaultException extends ArcaException
{
    public function __construct(
        string $message,
        public readonly ?string $faultCode = null,
    ) {
        parent::__construct($message);
    }
}
