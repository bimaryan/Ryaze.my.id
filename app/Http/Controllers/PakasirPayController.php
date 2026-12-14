<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class PakasirPayController extends Controller
{
    /**
     * Titik masuk pembayaran Pakasir API v2.
     * Transaksi dibuat di sisi server (find or create), lalu user
     * diteruskan ke payment link: https://app.pakasir.com/pay-v2/{txn_id}
     */
    public function pay(Request $request)
    {
        $orderId = (string) $request->input('order_id');

        if ($orderId === '' || strlen($orderId) > 64) {
            abort(400);
        }

        $amount = \app(\App\Services\PaymentFulfillmentService::class)->resolveAmount($orderId);
        if ($amount === null) {
            abort(404);
        }

        $payUrl = pakasir_pay_url($amount, $orderId);

        if (!$payUrl) {
            return back()->with('error', 'Gagal membuat transaksi pembayaran. Silakan coba lagi.');
        }

        return redirect()->away($payUrl);
    }
}
