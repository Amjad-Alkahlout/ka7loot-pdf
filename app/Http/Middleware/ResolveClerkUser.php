<?php

namespace App\Http\Middleware;

use App\Exceptions\InvalidClerkSessionException;
use App\Models\User;
use App\Services\Auth\ClerkSessionService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class ResolveClerkUser
{
    public function handle(Request $request, Closure $next, bool $required = false): Response
    {
        $clerkService = app(ClerkSessionService::class);

        $authHeader = (string) $request->header('Authorization', '');
        $hasBearer = Str::startsWith($authHeader, 'Bearer ');
        $bearerToken = $hasBearer ? trim(Str::after($authHeader, 'Bearer ')) : null;

        $localUser = Auth::user();

        // 1. If the request has an explicit Bearer token, verify it and resolve identity
        if ($bearerToken !== null) {
            try {
                $identity = $clerkService->resolve($bearerToken);
                $user = $this->resolveLocalUser($identity);

                // If a valid Clerk token identifies a different user from the authenticated
                // Laravel session, reject the request. Never silently switch identities.
                if ($localUser && ! empty($localUser->clerk_id) && $localUser->clerk_id !== $identity['subject']) {
                    Log::warning('Clerk Bearer token subject does not match active session user.', [
                        'local_clerk_id' => $localUser->clerk_id,
                        'bearer_subject' => $identity['subject'],
                    ]);

                    return $this->unauthenticated($request, $next);
                }

                Auth::login($user);

                return $next($request);
            } catch (InvalidClerkSessionException $e) {
                Log::notice('Clerk session rejected (invalid Bearer token).', ['reason' => $e->getMessage()]);

                return $this->unauthenticated($request, $next);
            }
        }

        // 2. If Bearer token is absent but a valid authenticated Laravel session exists:
        // Do not destroy that session merely because an accompanying Clerk __session cookie contains an expired JWT.
        if ($localUser !== null) {
            $cookieToken = $clerkService->token(null, $request->cookie('__session'));
            if ($cookieToken !== null) {
                try {
                    $identity = $clerkService->resolve($cookieToken);

                    // Prevent identity mismatch if cookie belongs to a different Clerk user
                    if (! empty($localUser->clerk_id) && $localUser->clerk_id !== $identity['subject']) {
                        Log::warning('Clerk cookie token subject does not match active session user.', [
                            'local_clerk_id' => $localUser->clerk_id,
                            'cookie_subject' => $identity['subject'],
                        ]);

                        return $this->unauthenticated($request, $next);
                    }
                } catch (InvalidClerkSessionException $e) {
                    // Stale or expired Clerk cookie accompanying an independently valid local session.
                    // Preserve the valid local session without calling Auth::logout().
                    Log::debug('Clerk session cookie expired/invalid; preserving authenticated Laravel session.', [
                        'user_id' => $localUser->id,
                        'reason' => $e->getMessage(),
                    ]);
                }
            }

            return $next($request);
        }

        // 3. Neither Bearer token nor active local session exists:
        $token = $clerkService->token(null, $request->cookie('__session'));

        if ($token !== null) {
            try {
                $identity = $clerkService->resolve($token);
                $user = $this->resolveLocalUser($identity);

                Auth::login($user);

                return $next($request);
            } catch (InvalidClerkSessionException $e) {
                Log::notice('Clerk cookie session rejected for unauthenticated request.', ['reason' => $e->getMessage()]);

                return $this->unauthenticated($request, $next);
            }
        }

        // 4. Missing all credentials:
        if ($required && ! Auth::check()) {
            return $this->unauthenticated($request, $next);
        }

        return $next($request);
    }

    protected function resolveLocalUser(array $identity): User
    {
        $user = User::where('clerk_id', $identity['subject'])->first();

        if (! $user) {
            $emailMatch = User::whereRaw('LOWER(email) = ?', [$identity['email']])->first();
            if ($emailMatch) {
                throw new InvalidClerkSessionException('A local account already uses this email address.');
            }

            $user = User::create([
                'name' => $identity['name'],
                'email' => $identity['email'],
                'clerk_id' => $identity['subject'],
                'email_verified_at' => now(),
                'password' => null,
            ]);
        } else {
            $user->forceFill([
                'name' => $identity['name'],
                'email' => $identity['email'],
                'email_verified_at' => $user->email_verified_at ?? now(),
            ])->save();
        }

        return $user;
    }

    protected function unauthenticated(Request $request, ?Closure $next = null): Response
    {
        if ($user = Auth::user()) {
            if (! empty($user->clerk_id)) {
                app(ClerkSessionService::class)->forgetProfile($user->clerk_id);
            }
            Auth::logout();
        }

        if ($request->expectsJson() || $request->header('X-Livewire') || $request->is('uploads/*')) {
            return response()->json(['message' => __('ui.clerk_session_invalid')], 401)
                ->withoutCookie('__session');
        }

        if (($request->routeIs('home') || $request->path() === '/') && $next !== null) {
            cookie()->queue(cookie()->forget('__session'));
            $response = $next($request);

            return $response->withoutCookie('__session');
        }

        return redirect()->route('home')->withErrors([
            'auth' => __('ui.clerk_session_invalid'),
        ])->withoutCookie('__session');
    }
}
