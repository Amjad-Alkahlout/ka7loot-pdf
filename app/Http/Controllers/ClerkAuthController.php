<?php

namespace App\Http\Controllers;

use App\Services\Auth\ClerkSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

class ClerkAuthController extends Controller
{
    public function sync(): JsonResponse
    {
        return response()->json(['authenticated' => auth()->check()]);
    }

    public function logout(): RedirectResponse
    {
        if ($user = Auth::user()) {
            if (! empty($user->clerk_id)) {
                app(ClerkSessionService::class)->forgetProfile($user->clerk_id);
            }
        }

        Auth::logout();
        request()->session()->invalidate();
        request()->session()->regenerateToken();

        return redirect()->route('home');
    }
}
