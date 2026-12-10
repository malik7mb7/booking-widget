<?php

declare(strict_types=1);

namespace BookingWidget;

/** An error that is safe to show to the visitor: a short code, never internal details. */
final class ApiError extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $error, public readonly ?string $field = null)
    {
        parent::__construct($error);
    }
}
