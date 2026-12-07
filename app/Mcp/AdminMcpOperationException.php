<?php

namespace App\Mcp;

use RuntimeException;

class AdminMcpOperationException extends RuntimeException
{
    public function __construct(public readonly string $resultCode, public readonly array $details = [])
    {
        parent::__construct($resultCode);
    }
}
