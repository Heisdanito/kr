<?php
declare(strict_types=1);

namespace KBObj\Controllers;

use RuntimeException;

/**
 * Thrown inside a sale transaction to signal a business-rule failure
 * (unknown product, inactive product, insufficient stock). The HTTP
 * status is carried in the exception code.
 */
final class SaleException extends RuntimeException
{
    public function __construct(string $message, int $status = 422)
    {
        parent::__construct($message, $status);
    }
}
