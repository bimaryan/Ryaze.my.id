<?php

namespace App\Console\Commands;

use App\Models\QrisPaymentSession;
use Illuminate\Database\Eloquent\Builder;

class ExpireQrisPayments extends ExpirePaymentsCommand
{
    protected $signature = 'payments:expire-qris';

    protected $description = 'Tandai invoice QRIS Dinamis yang melewati batas waktu pembayaran sebagai failed';

    protected function expiredSessions(): Builder
    {
        return QrisPaymentSession::query()->where('expires_at', '<', now());
    }

    protected function orderIdOf(mixed $session): string
    {
        return $session->order_number;
    }

    protected function expiredMessage(string $orderId): string
    {
        return 'Invoice ' . $orderId . ' kedaluwarsa karena melewati batas waktu pembayaran QRIS. Silakan buka QRIS lagi untuk memperbarui kode pembayaran.';
    }

    protected function logTag(): string
    {
        return 'payments:expire-qris';
    }
}
