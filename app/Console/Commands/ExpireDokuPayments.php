<?php

namespace App\Console\Commands;

use App\Models\DokuCheckoutSession;
use Illuminate\Database\Eloquent\Builder;

class ExpireDokuPayments extends ExpirePaymentsCommand
{
    protected $signature = 'payments:expire-doku';

    protected $description = 'Tandai invoice DOKU yang melewati batas waktu pembayaran sebagai failed';

    protected function expiredSessions(): Builder
    {
        return DokuCheckoutSession::query()->where('expired_at', '<', now());
    }

    protected function orderIdOf(mixed $session): string
    {
        return $session->order_id;
    }

    protected function expiredMessage(string $orderId): string
    {
        return 'Invoice ' . $orderId . ' kedaluwarsa karena melewati batas waktu pembayaran. Silakan buat pembayaran ulang.';
    }

    protected function logTag(): string
    {
        return 'payments:expire-doku';
    }
}
