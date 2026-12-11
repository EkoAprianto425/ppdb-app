<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiBankLog;
use App\Models\Payment;
use App\Models\Registration;
use App\Models\AdministrativeFee;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BtnCallbackController extends Controller
{
    public function handle(Request $request)
    {
        $payload = $request->all();

        ApiBankLog::write(ApiBankLog::SOURCE_BTN, ApiBankLog::LEVEL_INFO, 'HIT', [
            'ip'      => $request->ip(),
            'payload' => $payload,
        ]);

        if (empty($payload)) {
            ApiBankLog::write(ApiBankLog::SOURCE_BTN, ApiBankLog::LEVEL_WARNING, 'EMPTY_PAYLOAD', [
                'ip' => $request->ip(),
            ]);

            return response()->json([
                'rsp' => '001',
                'rspdesc' => 'Transaction Failed'
            ]);
        }

        $vaNumber = $payload['va'] ?? null;
        $ref      = $payload['ref'] ?? null;
        $tgl      = $payload['tgl'] ?? null; // format: YYYYMMDD dari BTN
        $jam      = $payload['jam'] ?? null; // format: HHMMSS dari BTN

        if (!$vaNumber) {
            ApiBankLog::write(ApiBankLog::SOURCE_BTN, ApiBankLog::LEVEL_WARNING, 'VA_NUMBER_MISSING', [
                'ip'      => $request->ip(),
                'payload' => $payload,
            ]);

            return response()->json([
                'rsp' => '001',
                'rspdesc' => 'VA Number Missing'
            ]);
        }

        // Idempotency: cegah double-credit jika BTN mengirim retry callback dengan ref yang sama
        if (!empty($ref)) {
            $duplicateRef = ApiBankLog::where('source', ApiBankLog::SOURCE_BTN)
                ->where('event', 'SUCCESS')
                ->where('va_number', $vaNumber)
                ->where('ref', $ref)
                ->exists();

            if ($duplicateRef) {
                ApiBankLog::write(ApiBankLog::SOURCE_BTN, ApiBankLog::LEVEL_INFO, 'ALREADY_PAID', [
                    'va_number' => $vaNumber,
                    'ref'       => $ref,
                    'ip'        => $request->ip(),
                    'message'   => 'Duplicate BTN callback ref ignored',
                ]);

                return response()->json([
                    'rsp' => '000',
                    'rspdesc' => 'Transaction Already Processed'
                ]);
            }
        }

        // Cari payment yang masih terbuka untuk pembayaran (pending atau cicilan belum lunas)
        $payment = Payment::where('va_number', $vaNumber)
            ->payable()
            ->latest()
            ->first();

        if (!$payment) {
            // Check if already paid in full
            $alreadyPaid = Payment::where('va_number', $vaNumber)
                ->where('status', Payment::STATUS_SUCCESS)
                ->exists();

            if ($alreadyPaid) {
                ApiBankLog::write(ApiBankLog::SOURCE_BTN, ApiBankLog::LEVEL_INFO, 'ALREADY_PAID', [
                    'va_number' => $vaNumber,
                    'ref'       => $ref,
                    'ip'        => $request->ip(),
                ]);

                return response()->json([
                    'rsp' => '000',
                    'rspdesc' => 'Transaction Already Processed'
                ]);
            }

            ApiBankLog::write(ApiBankLog::SOURCE_BTN, ApiBankLog::LEVEL_WARNING, 'BILL_NOT_FOUND', [
                'va_number' => $vaNumber,
                'ref'       => $ref,
                'ip'        => $request->ip(),
            ]);

            return response()->json([
                'rsp' => '001',
                'rspdesc' => 'Payment Record Not Found'
            ]);
        }

        // Parse waktu bayar dari tgl+jam BTN (format: YYYYMMDD + HHMMSS)
        $verifiedAt = now();
        if ($tgl && $jam) {
            try {
                $verifiedAt = \Carbon\Carbon::createFromFormat('YmdHis', $tgl . $jam);
            } catch (\Throwable $e) {
                // fallback to now
            }
        }

        $outcome = DB::transaction(function () use ($payment, $payload, $ref, $verifiedAt, $vaNumber) {
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->first();

            if (!$locked || $locked->isFullyPaid()) {
                return ['status' => 'already_paid'];
            }

            if (!empty($ref)) {
                $duplicateRef = ApiBankLog::where('source', ApiBankLog::SOURCE_BTN)
                    ->where('event', 'SUCCESS')
                    ->where('va_number', $vaNumber)
                    ->where('ref', $ref)
                    ->exists();

                if ($duplicateRef) {
                    return ['status' => 'already_paid'];
                }
            }

            // Ambil nominal terbayar dari payload jika ada, fallback ke sisa tagihan
            $incomingAmount = (float) ($payload['terbayar'] ?? $payload['amount'] ?? $locked->remainingAmount());
            if ($incomingAmount <= 0) {
                return ['status' => 'invalid_amount'];
            }

            $previousPaid  = (float) ($locked->paid_amount ?? 0);
            $newPaidAmount = $previousPaid + $incomingAmount;

            $locked->update([
                'status'      => Payment::STATUS_SUCCESS,
                'paid_amount' => $newPaidAmount,
                'verified_at' => $verifiedAt,
                'va_ref'      => $ref ?? $locked->va_ref, // simpan ref callback BTN
                'admin_note'  => $previousPaid > 0
                    ? 'Cicilan VA BTN (+Rp ' . number_format($incomingAmount, 0, ',', '.') . ', total Rp ' . number_format($newPaidAmount, 0, ',', '.') . ')'
                    : 'Paid via BTN VA Callback',
            ]);

            return [
                'status'          => 'ok',
                'payment'         => $locked,
                'incoming_amount' => $incomingAmount,
                'new_paid_amount' => $newPaidAmount,
            ];
        });

        if ($outcome['status'] === 'already_paid') {
            ApiBankLog::write(ApiBankLog::SOURCE_BTN, ApiBankLog::LEVEL_INFO, 'ALREADY_PAID', [
                'va_number' => $vaNumber,
                'ref'       => $ref,
                'ip'        => $request->ip(),
            ]);

            return response()->json([
                'rsp' => '000',
                'rspdesc' => 'Transaction Already Processed'
            ]);
        }

        if ($outcome['status'] === 'invalid_amount') {
            return response()->json([
                'rsp' => '001',
                'rspdesc' => 'Invalid Payment Amount'
            ]);
        }

        $payment        = $outcome['payment'];
        $terbayar       = $outcome['incoming_amount'];
        $newPaidAmount  = $outcome['new_paid_amount'];

        // Check if it's the first fee (Formulir) to update registration status
        $fee = AdministrativeFee::where('name', $payment->fee_type)
            ->where('educational_level_id', $payment->registration->user->educational_level_id)
            ->first();

        if ($fee && $fee->sort_order == 1) {
            if ($payment->isFullyPaid()) {
                $payment->registration->update(['payment_status' => 'success']);
            }
        } else {
            // Post to SIDIGS for payments other than Formulir
            \App\Services\SidigsService::postStudent($payment->registration);
        }

        ApiBankLog::write(ApiBankLog::SOURCE_BTN, ApiBankLog::LEVEL_INFO, 'SUCCESS', [
            'va_number' => $vaNumber,
            'ref'       => $ref,
            'amount'    => $terbayar,
            'message'   => "BTN callback sukses: fee_type={$payment->fee_type}, masuk={$terbayar}, total_terbayar={$newPaidAmount}",
        ]);

        return response()->json([
            'rsp' => '000',
            'rspdesc' => 'Transaction Success'
        ]);
    }
}
