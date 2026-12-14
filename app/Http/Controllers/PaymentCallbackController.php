<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\JokiPayment;

class PaymentCallbackController extends Controller
{
    public function handleWebhook(Request $request)
    {
        // Verifikasi header secret — webhook asli dari Pakasir selalu
        // mengirim X-Secret yang cocok dengan yang di dashboard proyek.
        $webhookSecret = config('services.pakasir.webhook_secret');
        $receivedSecret = (string) $request->header('X-Secret', '');

        if (!$webhookSecret || $receivedSecret === '' || !hash_equals($webhookSecret, $receivedSecret)) {
            \Illuminate\Support\Facades\Log::warning('Pakasir webhook rejected: invalid or missing X-Secret from IP: ' . $request->ip());
            return response()->json(['success' => false, 'message' => 'Invalid webhook secret'], 401);
        }

        $notification = $request->all();
        $txnId = $notification['txn_id'] ?? null;
        $order_id = $notification['order_id'] ?? null;
        $amount = $notification['amount'] ?? null;

        if (!$txnId || !$order_id || $amount === null) {
            return response()->json(['success' => false, 'message' => 'Missing txn_id, order_id or amount'], 400);
        }

        \Illuminate\Support\Facades\Log::info('Pakasir Webhook received', [
            'order_id' => $order_id,
            'txn_id'   => $txnId,
        ]);

        // Jangan pernah percaya amount/order_id/status dari payload webhook mentah —
        // semua penentuan status berdasar hasil cross-check API v2 resmi Pakasir.
        $apiKey = config('services.pakasir.api_key');
        $projectSlug = config('services.pakasir.slug');

        if (!$apiKey || !$projectSlug) {
            \Illuminate\Support\Facades\Log::error('Pakasir API Key or Slug is missing in .env');
            return response()->json(['success' => false, 'message' => 'Server Configuration Error'], 500);
        }

        try {
            // GET /api/v2/transaction-status/{slug}/{txn_id}
            // Rate limit: 4 detik sekali per transaksi (webhook hanya dikirim
            // sekali per pembayaran, jadi aman).
            $verifyResponse = \Illuminate\Support\Facades\Http::withHeaders(['X-Api-Key' => $apiKey])
                ->timeout(15)
                ->get("https://app.pakasir.com/api/v2/transaction-status/{$projectSlug}/{$txnId}");

            if (!$verifyResponse->successful()) {
                \Illuminate\Support\Facades\Log::warning("Fake Webhook attempt detected for Order ID: {$order_id} (txn {$txnId}) from IP: " . $request->ip());
                return response()->json(['success' => false, 'message' => 'Transaction verification failed'], 401);
            }

            $transactionData = $verifyResponse->json();
            if (!$transactionData) {
                return response()->json(['success' => false, 'message' => 'Invalid transaction data from Pakasir'], 401);
            }

            // ════ SECURITY: pastikan transaksi yang dikembalikan Pakasir
            // benar-benar milik txn_id & amount yang diwebhook (anti swap/replay).
            $verifiedTxnId = $transactionData['txn_id'] ?? null;
            $verifiedOrderId = $transactionData['order_id'] ?? null;
            $verifiedAmount = $transactionData['amount'] ?? null;
            if ((string)$verifiedTxnId !== (string)$txnId) {
                \Illuminate\Support\Facades\Log::warning("Pakasir mismatch txn_id: webhook={$txnId}, verified={$verifiedTxnId}, IP=" . $request->ip());
                return response()->json(['success' => false, 'message' => 'Transaction ID mismatch'], 401);
            }
            if ((string)$verifiedOrderId !== (string)$order_id) {
                \Illuminate\Support\Facades\Log::warning("Pakasir mismatch order_id: webhook={$order_id}, verified={$verifiedOrderId}, IP=" . $request->ip());
                return response()->json(['success' => false, 'message' => 'Order ID mismatch'], 401);
            }
            if (abs((float)$verifiedAmount - (float)$amount) > 0.01) {
                \Illuminate\Support\Facades\Log::warning("Pakasir mismatch amount: webhook={$amount}, verified={$verifiedAmount}, order={$order_id}");
                return response()->json(['success' => false, 'message' => 'Amount mismatch'], 401);
            }

            // Status resmi v2: pending | completed | canceled.
            $status = $transactionData['status'] ?? null;
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Pakasir Webhook Verification Error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Internal server error during verification'], 500);
        }

        if (str_starts_with($order_id, 'HST-INV-')) {
            $payment = \App\Models\HostingPayment::where('invoice_number', $order_id)->first();
            if (!$payment) {
                return response()->json(['success' => false, 'message' => 'Hosting Invoice not found'], 404);
            }

            $statusLower = strtolower($status);
            if (in_array($statusLower, ['completed', 'paid', 'success'])) {
                // Pakai satu jalur fulfillment dengan gateway lain. Di dalamnya
                // ada transaksi + lockForUpdate agar webhook yang dikirim ulang
                // tidak mengaktifkan langganan/komisi dua kali.
                app(\App\Services\PaymentFulfillmentService::class)->fulfill($order_id, 'Pakasir');
            } elseif (in_array($statusLower, ['failed', 'cancelled', 'canceled', 'expired'])) {
                $payment->update(['status' => 'failed']);
            }
        } elseif (str_starts_with($order_id, 'HST-UPG-')) {
            $payment = \App\Models\HostingPayment::where('invoice_number', $order_id)->first();
            if ($payment) {
                $statusLower = strtolower($status);
                if (in_array($statusLower, ['completed', 'paid', 'success'])) {
                    app(\App\Services\PaymentFulfillmentService::class)->fulfill($order_id, 'Pakasir');
                } elseif (in_array($statusLower, ['failed', 'cancelled', 'canceled', 'expired'])) {
                    $payment->update(['status' => 'failed']);
                }
            } else {
                return response()->json(['success' => false, 'message' => 'Upgrade Invoice not found'], 404);
            }
        } elseif (str_starts_with($order_id, 'WLT-TOPUP-')) {
            $transaction = \App\Models\WalletTransaction::where('reference_id', $order_id)->first();
            if ($transaction) {
                $statusLower = strtolower($status);
                if (in_array($statusLower, ['completed', 'paid', 'success'])) {
                    app(\App\Services\PaymentFulfillmentService::class)->fulfill($order_id, 'Pakasir');
                } elseif (in_array($statusLower, ['failed', 'cancelled', 'canceled', 'expired'])) {
                    $transaction->update(['status' => 'failed']);
                }
            } else {
                return response()->json(['success' => false, 'message' => 'Wallet Transaction not found'], 404);
            }
        } elseif (str_starts_with($order_id, 'PRD-')) {
            $purchase = \App\Models\DigitalPurchase::where('order_id', $order_id)->first();
            if ($purchase) {
                $statusLower = strtolower($status);
                if (in_array($statusLower, ['completed', 'paid', 'success'])) {
                    app(\App\Services\PaymentFulfillmentService::class)->fulfill($order_id, 'Pakasir');
                } elseif (in_array($statusLower, ['failed', 'cancelled', 'canceled', 'expired'])) {
                    if ($purchase->status === 'pending') {
                        $purchase->update(['status' => 'failed']);
                    }
                }
            } else {
                return response()->json(['success' => false, 'message' => 'Product purchase not found'], 404);
            }
        } elseif (str_starts_with($order_id, 'TIP-')) {
            $tip = \App\Models\Tip::where('order_id', $order_id)->first();
            if ($tip) {
                $statusLower = strtolower($status);
                if (in_array($statusLower, ['completed', 'paid', 'success'])) {
                    app(\App\Services\PaymentFulfillmentService::class)->fulfill($order_id, 'Pakasir');
                } elseif (in_array($statusLower, ['failed', 'cancelled', 'canceled', 'expired'])) {
                    if ($tip->status === 'pending') {
                        $tip->update(['status' => 'failed']);
                    }
                }
            } else {
                return response()->json(['success' => false, 'message' => 'Tip not found'], 404);
            }
        } else {
            // Default ke Joki Payment
            $payment = JokiPayment::where('invoice_number', $order_id)->first();

            if ($payment) {
                $statusLower = strtolower($status);
                if (in_array($statusLower, ['completed', 'paid', 'success'])) {
                    app(\App\Services\PaymentFulfillmentService::class)->fulfill($order_id, 'Pakasir');
                } elseif (in_array($statusLower, ['failed', 'cancelled', 'canceled', 'expired'])) {
                    $payment->update(['status' => 'failed']);
                }
            } else {
                return response()->json(['success' => false, 'message' => 'Invoice not found'], 404);
            }
        }

        return response()->json(['success' => true, 'message' => 'Webhook received']);
    }
}

