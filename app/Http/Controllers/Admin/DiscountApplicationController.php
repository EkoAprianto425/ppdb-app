<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Discount;
use App\Models\DiscountApplication;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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
            'status' => 'required|in:approved,rejected',
            'notes' => 'nullable|string',
        ]);

        DB::transaction(function () use ($request, $application) {
            $lockedApplication = DiscountApplication::where('id', $application->id)
                ->lockForUpdate()
                ->firstOrFail();

            $previousStatus = $lockedApplication->status;

            $lockedApplication->update([
                'status' => $request->status,
                'notes' => $request->notes,
            ]);

            if ($previousStatus !== 'rejected' && $request->status === 'rejected') {
                $discount = Discount::where('id', $lockedApplication->discount_id)
                    ->lockForUpdate()
                    ->first();

                if ($discount && !is_null($discount->qty)) {
                    $discount->increment('qty');
                }
            } elseif ($previousStatus === 'rejected' && $request->status === 'approved') {
                $discount = Discount::where('id', $lockedApplication->discount_id)
                    ->lockForUpdate()
                    ->first();

                if ($discount && !is_null($discount->qty) && $discount->qty > 0) {
                    $discount->decrement('qty');
                }
            }
        });

        $message = $request->status === 'approved' 
            ? 'Pengajuan keringanan berhasil disetujui.' 
            : 'Pengajuan keringanan telah ditolak.';

        return back()->with('status', $message);
    }
}
