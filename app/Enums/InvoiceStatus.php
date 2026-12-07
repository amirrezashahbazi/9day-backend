<?php

namespace App\Enums;

enum InvoiceStatus: string
{
    case Unpaid = 'unpaid';
    case PendingPayment = 'pending_payment';
    case Paid = 'paid';
    case Cancelled = 'cancelled';

    public function blocksGate(): bool
    {
        return $this === self::Unpaid || $this === self::PendingPayment;
    }
}
