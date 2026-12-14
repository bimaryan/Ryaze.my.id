<?php

namespace App\Http\Controllers;

use App\Services\PaymentFulfillmentService;
use Illuminate\Http\Request;

class DokuPayController extends Controller
{
    /**
     * Titik masuk pembayaran DOKU Checkout.
     * Sesi checkout dibuat di sisi server, lalu user diteruskan ke
     * hosted payment page DOKU (semua metode: VA, e-Wallet, QRIS, kartu).
     */
    public function pay(Request $request)
    {
        $orderId = (string) $request->input('order_id');

        if ($orderId === '' || strlen($orderId) > 64) {
            abort(400);
        }

        $fulfillment = app(PaymentFulfillmentService::class);

        if (!$fulfillment->isPaid($orderId)) {
            // Invoice yang sempat ditandai failed (kedaluwarsa) diaktifkan
            // kembali karena user sedang mencoba membayar ulang.
            $this->reviveOrder($orderId);

            // Lanjutkan sesi checkout yang masih aktif, jangan buat transaksi
            // baru setiap kali user menekan tombol DOKU lagi.
            $activeSession = \App\Models\DokuCheckoutSession::query()
                ->where('order_id', $orderId)
                ->where('expired_at', '>', now())
                ->first();

            if ($activeSession && $activeSession->payment_url) {
                return redirect()->away($activeSession->payment_url);
            }

            $amount = \app(PaymentFulfillmentService::class)->resolveAmount($orderId);
            if ($amount === null) {
                abort(404);
            }

            $checkout = \App\Services\DokuService::createCheckout(
                invoiceNumber: $orderId,
                amount: $amount,
                customer: array_filter([
                    'name' => $fulfillment->getOrderDetails($orderId)['user_name'] ?? null,
                    'email' => $fulfillment->getOrderDetails($orderId)['user_email'] ?? null,
                ]),
                callbackUrl: route('payment.doku.done', ['order_id' => $orderId]),
            );

            if (!$checkout) {
                return back()->with('error', 'Gagal membuat transaksi pembayaran DOKU. Silakan coba lagi.');
            }

            // Catat sesi checkout beserta batas waktunya, untuk penandaan
            // invoice sebagai failed oleh command payments:expire-doku.
            \App\Models\DokuCheckoutSession::updateOrCreate(
                ['order_id' => $orderId],
                [
                    'token_id' => $checkout['token_id'],
                    'payment_url' => $checkout['url'],
                    'expired_at' => $checkout['expired_at'],
                ],
            );

            return redirect()->away($checkout['url']);
        }

        return redirect($fulfillment->getOrderDetails($orderId)['redirect_url'])
            ->with('info', 'Invoice ' . $orderId . ' sudah lunas, tidak perlu dibayar lagi.');
    }

    /**
     * Halaman yang dibuka user setelah checkout DOKU selesai (callback_url).
     * Status pembayaran tetap ditentukan oleh HTTP Notification dari DOKU,
     * jadi di sini cukup mengarahkan user ke halaman terkait order-nya.
     */
    public function done(Request $request, string $order_id)
    {
        if (strlen($order_id) > 64) {
            abort(400);
        }

        $fulfillment = app(PaymentFulfillmentService::class);
        $details = $fulfillment->getOrderDetails($order_id);

        if (!$details) {
            abort(404);
        }

        $paid = $fulfillment->isPaid($order_id);

        return redirect($details['redirect_url'])->with(
            $paid ? 'success' : 'info',
            $paid
                ? 'Pembayaran untuk invoice ' . $order_id . ' berhasil diterima. Terima kasih!'
                : 'Pembayaran sedang diproses. Status akan diperbarui otomatis setelah DOKU mengonfirmasi.',
        );
    }

    /**
     * Kembalikan invoice yang ditandai failed (kedaluwarsa) ke status awal
     * karena user mencoba membuang sesi lama dan memulai pembayaran baru.
     */
    private function reviveOrder(string $orderId): void
    {
        app(PaymentFulfillmentService::class)->reviveOrder($orderId);
    }
}
