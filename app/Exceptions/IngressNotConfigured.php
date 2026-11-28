<?php

namespace App\Exceptions;

use RuntimeException;

class IngressNotConfigured extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Ingress connection is not configured.');
    }
}
