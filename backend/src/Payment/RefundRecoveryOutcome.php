<?php

declare(strict_types=1);

namespace App\Payment;

enum RefundRecoveryOutcome: string
{
    case Recovered = 'recovered';
    case Waiting = 'waiting';
    case Review = 'review';
    case Failed = 'failed';
}
