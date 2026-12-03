<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DiscountApplication;
use Illuminate\Http\Request;

class DiscountApplicationController extends Controller
{
    public function index()
    {
        $applications = DiscountApplication::with(['registration.user', 'discount'])
            ->latest()
            ->get();

        return view('admin.discount-applications.index', compact('applications'));
    }

    public function update(Request $request, DiscountApplication $application)
    {
        $request->validate([
            'status' => 'required|in:pending,approved,rejected',
            'notes' => 'nullable|string',
        ]);

        // Jika mengaktifkan kembali pengajuan yang sebelumnya ditolak,
        // pastikan tidak ada pengajuan aktif lain & kuota masih tersedia.
        if ($application->status === 'rejected' && $request->status !== 'rejected') {
            $hasOtherActive = DiscountApplication::where('registration_id', $application->registration_id)
                ->where('id', '!=', $application->id)
                ->where('status', '!=', 'rejected')
                ->exists();

            if ($hasOtherActive) {
                return back()->with('error', 'Siswa ini sudah memiliki pengajuan keringanan aktif lainnya.');
            }

            $discount = $application->discount;
            if ($discount && !is_null($discount->qty)) {
                $usedCount = DiscountApplication::where('discount_id', $discount->id)
                    ->where('id', '!=', $application->id)
                    ->where('status', '!=', 'rejected')
                    ->count();

                if ($usedCount >= $discount->qty) {
                    return back()->with('error', 'Maaf, kuota untuk program keringanan biaya ini sudah habis.');
                }
            }
        }

        $application->update([
            'status' => $request->status,
            'notes' => $request->notes,
        ]);

        $message = match ($request->status) {
            'approved' => 'Pengajuan keringanan berhasil disetujui.',
            'rejected' => 'Pengajuan keringanan telah ditolak.',
            default => 'Status pengajuan keringanan berhasil diperbarui.',
        };

        return back()->with('status', $message);
    }
}
