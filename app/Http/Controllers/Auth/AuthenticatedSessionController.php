<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\AdministrativeFee;
use App\Models\Payment;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): View
    {
        $adminWaNumbers = \App\Support\AppCache::adminWaNumbers();

        return view('auth.login', compact('adminWaNumbers'));
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $user = $request->user();

        if (! $user->isAdmin()) {
            $registration = $user->registration;

            if ($registration && $registration->reregistration_deadline) {
                $deadline = Carbon::parse($registration->reregistration_deadline)->endOfDay();

                if (now()->gt($deadline) && ! $this->hasPaidReregistration($user, $registration)) {
                    Auth::guard('web')->logout();
                    $request->session()->invalidate();
                    $request->session()->regenerateToken();

                    return back()
                        ->withInput($request->only('email', 'remember'))
                        ->with('deadline_expired', [
                            'name' => $user->full_name ?? $user->name,
                            'deadline' => Carbon::parse($registration->reregistration_deadline)
                                ->locale('id')
                                ->translatedFormat('d F Y'),
                        ]);
                }
            }
        }

        $request->session()->regenerate();

        if ($user->isAdmin()) {
            return redirect()->intended(route('admin.dashboard', absolute: false));
        }

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Check whether the student has completed any reregistration payment (sort_order > 1).
     */
    private function hasPaidReregistration($user, $registration): bool
    {
        $reregistrationFeeNames = AdministrativeFee::where('educational_level_id', $user->educational_level_id)
            ->where('sort_order', '>', 1)
            ->pluck('name');

        if ($reregistrationFeeNames->isEmpty()) {
            return false;
        }

        return $registration->payments()
            ->where('status', Payment::STATUS_SUCCESS)
            ->whereIn('fee_type', $reregistrationFeeNames)
            ->exists();
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/');
    }
}
