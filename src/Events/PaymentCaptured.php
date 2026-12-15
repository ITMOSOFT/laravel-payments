<?php

declare(strict_types=1);

namespace ItmoSoft\Payments\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use ItmoSoft\Payments\Models\Payment;

/**
 * Dispatched only after the surrounding database transaction commits.
 */
class PaymentCaptured implements ShouldDispatchAfterCommit
{
    public function __construct(public readonly Payment $payment) {}
}
