<?php

declare(strict_types=1);

namespace Integration\UCenter;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class BrowserLogout
{
    public function __construct(
        private Accounts $accounts,
        private Settings $settings,
        private BrowserSync $browserSync,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('POST')) {
            $user = $request->user();
            $sync = $user !== null && $this->settings->legacyAppId() > 0
                && $this->settings->topLevelSyncOrigins() !== [] && $this->accounts->remoteId($user) !== null;
            $response = $next($request);
            if ($sync && $response->isSuccessful() && $request->user() === null) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
                $request->session()->put('ucenter.pending_logout', [
                    'instance' => $this->settings->instance(),
                    'expires' => time() + 55,
                ]);
            }

            return $response;
        }

        $pending = $request->session()->pull('ucenter.pending_logout');
        if ($pending === null || $request->user() !== null || $pending['expires'] <= time()
            || $pending['instance'] !== $this->settings->instance()) {
            return $next($request);
        }

        return $this->browserSync->logout($request, url('/'));
    }
}
