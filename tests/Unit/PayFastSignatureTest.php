<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Tests\Unit;

use ItmoSoft\Payments\Services\PayFastSignature;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PayFastSignatureTest extends TestCase
{
    public function test_it_signs_plus_joined_fields_with_hmac_sha256(): void
    {
        $signature = (new PayFastSignature())->sign(['merchant-1', '03001234567', 'CARD'], 'secured-key');
        self::assertSame(hash_hmac('sha256', 'merchant-1+03001234567+CARD', 'secured-key'), $signature);
    }

    public function test_it_rejects_an_empty_secured_key(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new PayFastSignature())->sign(['field'], '');
    }
}
