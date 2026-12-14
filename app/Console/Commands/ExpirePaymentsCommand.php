<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\SystemNotification;
use App\Services\PaymentFulfillmentService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * Basis bersama expire sesi pembayaran (DOKU & QRIS Dinamis):
 * hapus sesi kedaluwarsa, tandai invoice belum lunas sebagai failed,
 * lalu beri notifikasi ke user.
 */
abstract class ExpirePaymentsCommand extends Command
{
    /** Query sesi yang sudah melewati batas waktu. */
    abstract protected function expiredSessions(): Builder;

    /** Ambil order_id dari sebuah sesi. */
    abstract protected function orderIdOf(mixed $session): string;

    /** Pesan notifikasi kedaluwarsa untuk user. */
    abstract protected function expiredMessage(string $orderId): string;

    /** Prefix log, mis. 'payments:expire-doku'. */
    abstract protected function logTag(): string;

    public function handle(): int
    {
        $fulfillment = app(PaymentFulfillmentService::class);

        $expired = 0;

        foreach ($this->expiredSessions()->get() as $session) {
            $orderId = $this->orderIdOf($session);

            // Sesi kedaluwarsa selalu dibersihkan agar order bisa memulai sesi baru.
            $session->delete();

            // Order yang ternyata sudah lunas tidak perlu apa-apa.
            if ($fulfillment->isPaid($orderId)) {
                continue;
            }

            if ($fulfillment->markExpired($orderId)) {
                $expired++;

                $details = $fulfillment->getOrderDetails($orderId);
                $user = isset($details['user_id']) && $details['user_id']
                    ? User::find($details['user_id'])
                    : null;

                $user?->notify(new SystemNotification($this->expiredMessage($orderId), 'error'));

                $this->info("Expired: {$orderId}");
            }
        }

        $this->info("Selesai. {$expired} invoice ditandai failed.");

        if ($expired > 0) {
            Log::info($this->logTag() . ' menandai ' . $expired . ' invoice kedaluwarsa sebagai failed.');
        }

        return self::SUCCESS;
    }
}
