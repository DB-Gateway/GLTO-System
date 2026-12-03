<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Support\VehicleBrands;
use App\Support\VehicleBranches;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(Request $request): Response
    {
        $request->session()->forget('url.intended');

        $centralAdminAccounts = collect(VehicleBranches::dealerEntries())
            ->pluck('brand')
            ->filter()
            ->map(fn ($brand) => VehicleBrands::normalize($brand))
            ->filter(fn ($brand) => $brand === 'HONDA')
            ->unique()
            ->sort()
            ->map(fn ($brand) => [
                'brand' => VehicleBranches::brandLabel($brand),
                'username' => 'CentralAdmin.'.Str::slug($brand),
            ])
            ->values();

        return response()->view('auth.login', compact('centralAdminAccounts'))
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * Read the current token without rotating tokens used by other tabs.
     */
    public function csrfToken(Request $request): JsonResponse
    {
        return response()->json(['token' => $request->session()->token()])
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();
        $request->session()->forget('url.intended');

        if ($request->user()->must_change_password) {
            return redirect()->route('password.change');
        }

        return redirect()->route('dashboard');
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
