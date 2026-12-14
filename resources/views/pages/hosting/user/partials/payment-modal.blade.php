    <!-- Payment Modal -->
    <div id="paymentModal" tabindex="-1" class="ui-modal-overlay hidden z-[100]">
        <div class="relative bg-white dark:bg-[#0F1D30] shadow-none w-full max-w-md overflow-hidden">
            <div class="flex items-center justify-between p-4 border-b border-[#E3EAF1] dark:border-[#2A4463]">
                <h3 class="ui-modal-title">
                    Pilih Metode Pembayaran
                </h3>
                <button type="button" onclick="closePaymentModal()" class="text-[#8A9BAE] dark:text-white/40 hover:bg-[#E8F0F9] dark:hover:bg-[#2A4463] hover:text-[#0F1A2A] dark:hover:text-white text-sm w-8 h-8 flex justify-center items-center">
                    <i class="fa-solid fa-xmark text-lg"></i>
                </button>
            </div>
            
            <div class="p-6 space-y-4">
                <div class="text-center mb-6">
                    <p class="text-sm text-[#525252] dark:text-white/50 font-medium mb-1">Total Tagihan</p>
                    <div class="text-3xl font-black text-[#0F1A2A] dark:text-white">Rp <span id="modalPaymentAmount">0</span></div>
                    <p class="text-xs text-[#8A9BAE] dark:text-white/40 mt-1">Invoice: <span id="modalPaymentInvoice" class="font-mono"></span></p>
                </div>

                <!-- Option 1: QRIS Dinamis (Rekomendasi) -->
                <a id="btnQris" href="#" onclick="closePaymentModal()" class="flex items-center justify-between p-4 border-2 border-emerald-500/40 bg-emerald-500/5 hover:border-emerald-500 hover:bg-emerald-500/10 transition-all group">
                    <div class="flex items-center gap-4">
                        <div class="w-12 h-12 bg-emerald-100 dark:bg-emerald-500/20 flex items-center justify-center shrink-0 text-emerald-600 dark:text-emerald-400 group-hover:bg-emerald-600 group-hover:text-white transition-colors">
                            <i class="fa-solid fa-qrcode text-xl"></i>
                        </div>
                        <div>
                            <div class="flex items-center gap-2">
                                <h4 class="ui-eyebrow text-[11px] text-sm">QRIS Dinamis</h4>
                                <span class="text-[10px] font-bold bg-emerald-100 dark:bg-emerald-500/20 text-emerald-700 dark:text-emerald-300 px-1.5 py-0.5 rounded">INSTAN</span>
                            </div>
                            <p class="text-xs text-[#525252] dark:text-white/50">Scan via m-Banking & e-Wallet (BCA, Mandiri, GoPay, OVO, Dana).</p>
                        </div>
                    </div>
                    <i class="fa-solid fa-chevron-right text-emerald-500"></i>
                </a>

                <!-- Option 2: DOKU Checkout -->
                <form id="formDoku" action="{{ route('payment.doku') }}" method="POST" class="m-0">
                    @csrf
                    <input type="hidden" name="order_id" id="dokuOrderId" value="">
                    <button type="submit" onclick="closePaymentModal()" class="flex w-full items-center justify-between p-4 border-2 border-[#E3EAF1] dark:border-white/10 hover:border-[#1D5B96] dark:hover:border-[#6BA8DC] transition-all group text-left">
                        <span class="flex items-center gap-4">
                            <span class="w-12 h-12 bg-[#F0F6FC] dark:bg-white/5 flex items-center justify-center shrink-0 text-[#1D5B96] dark:text-[#6BA8DC] group-hover:bg-[#1D5B96] group-hover:text-white transition-colors">
                                <i class="fa-solid fa-credit-card text-xl"></i>
                            </span>
                            <span>
                                <span class="flex items-center gap-2">
                                    <h4 class="ui-eyebrow text-[11px] text-sm">DOKU Checkout</h4>
                                    <span class="text-[10px] font-bold bg-[#E8F0F9] dark:bg-[#1D5B96]/20 text-[#1D5B96] dark:text-[#6BA8DC] px-1.5 py-0.5 rounded">SEMUA METODE</span>
                                </span>
                                <p class="text-xs text-[#525252] dark:text-white/50">VA, e-Wallet, QRIS &amp; Kartu Kredit via DOKU.</p>
                            </span>
                        </span>
                        <i class="fa-solid fa-chevron-right text-[#1D5B96] dark:text-[#6BA8DC]"></i>
                    </button>
                </form>

                <!-- Option 2: DANA -->
                <div class="p-4 border-2 border-[#EDF2F7] dark:border-[#2A4463] space-y-3 mt-4">
                    <div class="flex items-center gap-4">
                        <div class="w-12 h-12 bg-[#E8F0F9] dark:bg-[#12233A] flex items-center justify-center shrink-0 text-[#1D5B96] dark:text-[#6BA8DC]">
                            <i class="fa-solid fa-wallet text-xl"></i>
                        </div>
                        <div>
                            <h4 class="ui-eyebrow text-[11px] text-sm">Transfer DANA</h4>
                            <p class="text-xs text-[#525252] dark:text-white/50 font-mono text-lg font-bold mt-1 text-[#0F1A2A] dark:text-white/80">{{ \App\Models\Setting::val('payment_dana', '085157433395') }}</p>
                        </div>
                    </div>
                    <div class="pt-3 border-t border-[#EDF2F7] dark:border-[#2A4463]">
                        <p class="text-[11px] text-[#525252] dark:text-white/50 leading-relaxed mb-3">
                            Setelah melakukan transfer, silakan kirim bukti pembayaran melalui WhatsApp untuk diverifikasi secara manual oleh Admin.
                        </p>
                        <a id="btnWA" href="#" target="_blank" onclick="closePaymentModal()" class="ui-btn ui-btn-success w-full">
                            <i class="fa-brands fa-whatsapp mr-1"></i> Konfirmasi ke Admin
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script nonce="{{ csp_nonce() }}">
        function openPaymentModal(amount, formattedAmount, invoice) {
            document.getElementById('modalPaymentAmount').innerText = formattedAmount;
            document.getElementById('modalPaymentInvoice').innerText = invoice;
            
            let qrisUrl = "{{ url('/payment/qris') }}/" + encodeURIComponent(invoice);
            let btnQris = document.getElementById('btnQris');
            if (btnQris) btnQris.href = qrisUrl;

            let dokuOrderId = document.getElementById('dokuOrderId');
            if (dokuOrderId) dokuOrderId.value = invoice;

            let adminWa = @json(\App\Models\Setting::val('contact_whatsapp', ''));
            let waMessage = `Halo Admin, saya ingin konfirmasi pembayaran untuk Invoice *${invoice}* sebesar *Rp ${formattedAmount}* via DANA. Berikut lampiran buktinya:`;
            let waUrl = `https://wa.me/62${adminWa}?text=${encodeURIComponent(waMessage)}`;
            document.getElementById('btnWA').href = waUrl;

            document.getElementById('paymentModal').classList.remove('hidden');
        }
        function closePaymentModal() {
            document.getElementById('paymentModal').classList.add('hidden');
        }
    </script>

