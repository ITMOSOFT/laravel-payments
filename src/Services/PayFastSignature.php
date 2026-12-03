<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Services;

use InvalidArgumentException;

/** Premier PayFast request signing helper (HMAC-SHA256 over plus-joined fields). */
final class PayFastSignature
{
    /** @param list<string|int|float|null> $fields */
    public function sign(array $fields, string $securedKey): string
    {
        if ($securedKey === '') {
            throw new InvalidArgumentException('Premier PayFast secured key is required.');
        }

        $values = array_map(static fn ($value): string => $value === null ? '' : (string) $value, $fields);
        return hash_hmac('sha256', implode('+', $values), $securedKey);
    }
}
