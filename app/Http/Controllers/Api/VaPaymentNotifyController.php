<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiBankLog;
use App\Models\Payment;
use App\Models\AdministrativeFee;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Controller: VA Payment Notification
 *
 * Menerima notifikasi pembayaran Virtual Account dari pihak bank/gateway.
 * POST /api/va/payment-notify
 *
 * Endpoint ini dilindungi middleware va.signature (HMAC-SHA256).
 */
class VaPaymentNotifyController extends Controller
{
    /**
     * Terima notifikasi pembayaran VA dan update status payment.
     *
     * Body JSON wajib:
     *   - va_number   : string  — Nomor Virtual Account
     *   - amount      : numeric — Nominal yang dibayarkan
     *   - paid_at     : string  — Waktu bayar (ISO 8601 / Y-m-d H:i:s)
     *
     * Body JSON opsional:
     *   - va_ref      : string  — Nomor referensi transaksi dari bank
     *   - notes       : string  — Catatan tambahan dari bank
     */
    public function handle(Request $request)
    {
        ApiBankLog::write(ApiBankLog::SOURCE_NOTIFY, ApiBankLog::LEVEL_INFO, 'HIT', [
            'ip'      => $request->ip(),
            'payload' => $request->all(),
        ]);

        // --- 1. Validasi input ---
        $validator = Validator::make($request->all(), [
            'va_number' => ['required', 'string', 'max:30'],
            'amount'    => ['required', 'numeric', 'min:1'],
            'paid_at'   => ['required', 'date'],
            'va_ref'    => ['nullable', 'string', 'max:100'],
            'notes'     => ['nullable', 'string', 'max:500'],
        ], [
            'va_number.required' => 'Nomor Virtual Account (va_number) wajib diisi.',
            'amount.required'    => 'Nominal pembayaran (amount) wajib diisi.',
            'amount.numeric'     => 'Nominal pembayaran (amount) harus berupa angka.',
            'amount.min'         => 'Nominal pembayaran (amount) harus lebih dari 0.',
            'paid_at.required'   => 'Waktu pembayaran (paid_at) wajib diisi.',
            'paid_at.date'       => 'Format waktu pembayaran (paid_at) tidak valid.',
        ]);

        if ($validator->fails()) {
            ApiBankLog::write(ApiBankLog::SOURCE_NOTIFY, ApiBankLog::LEVEL_WARNING, 'VALIDATION_FAILED', [
                'ip'      => $request->ip(),
                'message' => json_encode($validator->errors()->toArray()),
                'payload' => $request->all(),
            ]);

            return response()->json([
                'status'          => false,
                'responseCode'    => '4002500',
                'responseMessage' => 'Bad Request: Data tidak valid.',
                'errors'          => $validator->errors(),
                'data'            => null,
            ], 422);
        }

        $vaNumber = $request->input('va_number');
        $amount   = (float) $request->input('amount');
        $paidAt   = $request->input('paid_at');
        $vaRef    = $request->input('va_ref');
        $notes    = $request->input('notes');

        // --- 2. Idempotency check berdasarkan va_ref (jika ada) ---
        if (!empty($vaRef)) {
            $duplicateRef = ApiBankLog::where('source', ApiBankLog::SOURCE_NOTIFY)
                ->where('event', 'SUCCESS')
                ->where('va_number', $vaNumber)
                ->where('ref', $vaRef)
                ->exists();

            if ($duplicateRef) {
                ApiBankLog::write(ApiBankLog::SOURCE_NOTIFY, ApiBankLog::LEVEL_INFO, 'ALREADY_PAID', [
                    'va_number' => $vaNumber,
                    'ref'       => $vaRef,
                    'ip'        => $request->ip(),
                    'message'   => 'Duplicate VA notify ref ignored',
                ]);

                return response()->json([
                    'status'          => true,
                    'responseCode'    => '2002501',
                    'responseMessage' => 'Payment Already Processed',
                    'message'         => 'Transaksi dengan referensi ini sudah diproses sebelumnya.',
                    'data'            => null,
                ], 200);
            }
        }

        // --- 3. Cari record payment yang masih terbuka (pending atau cicilan belum lunas) ---
        $payment = Payment::with(['registration.user'])
            ->where('va_number', $vaNumber)
            ->payable()
            ->latest()
            ->first();

        if (!$payment) {
            // Cek apakah sudah lunas sebelumnya
            $alreadyPaid = Payment::where('va_number', $vaNumber)
                ->where('status', Payment::STATUS_SUCCESS)
                ->exists();

            if ($alreadyPaid) {
                ApiBankLog::write(ApiBankLog::SOURCE_NOTIFY, ApiBankLog::LEVEL_INFO, 'ALREADY_PAID', [
                    'va_number' => $vaNumber,
                    'ip'        => $request->ip(),
                ]);

                return response()->json([
                    'status'          => true,
                    'responseCode'    => '2002501',
                    'responseMessage' => 'Payment Already Processed',
                    'message'         => 'Pembayaran untuk VA ini sudah lunas sebelumnya.',
                    'data'            => null,
                ], 200);
            }

            ApiBankLog::write(ApiBankLog::SOURCE_NOTIFY, ApiBankLog::LEVEL_WARNING, 'BILL_NOT_FOUND', [
                'va_number' => $vaNumber,
                'ip'        => $request->ip(),
            ]);

            return response()->json([
                'status'          => false,
                'responseCode'    => '4042512',
                'responseMessage' => 'Bill not found',
                'message'         => 'Data Virtual Account tidak ditemukan atau sudah tidak aktif.',
                'data'            => null,
            ], 404);
        }

        // --- 4. Validasi nominal terhadap sisa tagihan & akumulasi dalam transaksi ---
        $outcome = DB::transaction(function () use ($payment, $vaNumber, $amount, $paidAt, $vaRef, $notes) {
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->first();

            if (!$locked || $locked->isFullyPaid()) {
                return ['status' => 'already_paid'];
            }

            if (!empty($vaRef)) {
                $duplicateRef = ApiBankLog::where('source', ApiBankLog::SOURCE_NOTIFY)
                    ->where('event', 'SUCCESS')
                    ->where('va_number', $vaNumber)
                    ->where('ref', $vaRef)
                    ->exists();

                if ($duplicateRef) {
                    return ['status' => 'already_paid'];
                }
            }

            $remainingAmount = $locked->remainingAmount();
            // Tolak hanya jika melebihi sisa tagihan (toleransi ±1 rupiah untuk pembulatan)
            if ($amount > $remainingAmount + 1) {
                return [
                    'status'           => 'amount_mismatch',
                    'remaining_amount' => $remainingAmount,
                ];
            }

            $previousPaid  = (float) ($locked->paid_amount ?? 0);
            $newPaidAmount = $previousPaid + $amount;

            $locked->update([
                'status'      => Payment::STATUS_SUCCESS,
                'paid_amount' => $newPaidAmount,
                'va_ref'      => $vaRef ?? $locked->va_ref,
                'verified_at' => $paidAt,
                'admin_note'  => $notes ?? ($previousPaid > 0
                    ? 'Cicilan via API notifikasi (+Rp ' . number_format($amount, 0, ',', '.') . ', total Rp ' . number_format($newPaidAmount, 0, ',', '.') . ') pada ' . $paidAt
                    : 'Dibayar via API notifikasi pada ' . $paidAt),
            ]);

            return [
                'status'          => 'ok',
                'payment'         => $locked,
                'new_paid_amount' => $newPaidAmount,
            ];
        });

        if ($outcome['status'] === 'already_paid') {
            ApiBankLog::write(ApiBankLog::SOURCE_NOTIFY, ApiBankLog::LEVEL_INFO, 'ALREADY_PAID', [
                'va_number' => $vaNumber,
                'ref'       => $vaRef,
                'ip'        => $request->ip(),
            ]);

            return response()->json([
                'status'          => true,
                'responseCode'    => '2002501',
                'responseMessage' => 'Payment Already Processed',
                'message'         => 'Pembayaran untuk VA ini sudah diproses sebelumnya.',
                'data'            => null,
            ], 200);
        }

        if ($outcome['status'] === 'amount_mismatch') {
            $remainingAmount = $outcome['remaining_amount'];

            ApiBankLog::write(ApiBankLog::SOURCE_NOTIFY, ApiBankLog::LEVEL_WARNING, 'AMOUNT_MISMATCH', [
                'va_number' => $vaNumber,
                'ip'        => $request->ip(),
                'amount'    => $amount,
                'message'   => "Remaining: {$remainingAmount}, Received: {$amount}",
            ]);

            return response()->json([
                'status'          => false,
                'responseCode'    => '4002501',
                'responseMessage' => 'Bad Request: Nominal melebihi sisa tagihan.',
                'message'         => "Nominal yang dibayarkan (Rp " . number_format($amount, 0, ',', '.') . ") melebihi sisa tagihan (Rp " . number_format($remainingAmount, 0, ',', '.') . ").",
                'data'            => null,
            ], 422);
        }

        $payment       = $outcome['payment'];
        $newPaidAmount = $outcome['new_paid_amount'];

        // --- 5. Update payment_status registration jika ini fee pertama (Formulir) ---
        $fee = AdministrativeFee::where('name', $payment->fee_type)
            ->where('educational_level_id', $payment->registration?->user?->educational_level_id)
            ->first();

        if ($fee && $fee->sort_order == 1) {
            if ($payment->isFullyPaid()) {
                $payment->registration->update(['payment_status' => 'success']);
            }
        } else {
            // Post to SIDIGS for payments other than Formulir
            \App\Services\SidigsService::postStudent($payment->registration);
        }

        $user = $payment->registration?->user;
        $namaSiswa = $user?->full_name
            ?: ($user?->name
                ?: ($payment->registration?->nama_panggilan ?? 'N/A'));

        ApiBankLog::write(ApiBankLog::SOURCE_NOTIFY, ApiBankLog::LEVEL_INFO, 'SUCCESS', [
            'va_number' => $vaNumber,
            'ip'        => $request->ip(),
            'amount'    => $amount,
            'ref'       => $vaRef,
            'message'   => "Bayar sukses: {$namaSiswa} / {$payment->fee_type} / masuk={$amount} / total={$newPaidAmount} / paid_at={$paidAt}",
        ]);

        return response()->json([
            'status'          => true,
            'responseCode'    => '2002500',
            'responseMessage' => 'Successful',
            'message'         => 'Pembayaran berhasil diproses.',
            'data'            => [
                'va_number'          => $payment->va_number,
                'nama_siswa'         => $namaSiswa,
                'fee_type'           => $payment->fee_type,
                'amount'             => (float) $payment->amount,
                'installment_amount' => $amount,
                'paid_amount'        => $newPaidAmount,
                'remaining_amount'   => $payment->remainingAmount(),
                'is_fully_paid'      => $payment->isFullyPaid(),
                'paid_at'            => $paidAt,
                'status'             => $payment->status,
            ],
        ], 200);
    }
}
