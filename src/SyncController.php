<?php

declare(strict_types=1);

namespace Integration\UCenter;

use App\Events\UserLoggedIn;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

final class SyncController
{
    public function receive(
        Request $request,
        Settings $settings,
        LegacyCode $codec,
        Accounts $accounts,
        SyncReceipts $receipts,
        BrowserSync $browserSync,
    ): Response|RedirectResponse {
        $code = $request->query('code');
        $message = is_string($code) ? $codec->decode($code, $settings->restSecret(), time()) : null;
        if ($message === null) {
            return $this->plain('-1', 403);
        }
        if ($message['action'] === 'test') {
            return $this->plain('1');
        }

        $returnPath = $request->query('return_path');
        $source = null;
        if ($returnPath !== null) {
            $source = SyncTargets::origin((string) $request->headers->get('referer'));
            if ($source === null || !in_array($source, $settings->syncOrigins(), true)
                || !$this->validReturnPath($returnPath)) {
                return $this->plain('-1', 403);
            }
        }

        if ($message['action'] === 'synlogout') {
            if ($source === null || !$receipts->claim($code)) {
                return $this->plain('-1', 403);
            }

            $destination = $source.$returnPath;
            $active = $request->user('web');
            if ($active !== null) {
                if ($accounts->remoteId($active) === null) {
                    return $browserSync->logout($request, $destination, $source);
                }

                event('auth.logout.before', [$active]);
                Auth::guard('web')->logout();
                event('auth.logout.after', [$active]);
            }
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $browserSync->logout($request, $destination, $source);
        }

        $user = $accounts->linkedUser($message['uid']);
        if ($user === null || $user->permission === User::BANNED) {
            return $this->plain('-1', 403);
        }
        $active = $request->user('web');
        if ($active !== null && $active->uid !== $user->uid) {
            return $this->plain('-1', 409);
        }
        if (!$receipts->claim($code)) {
            return $this->plain('-1', 403);
        }

        event('auth.login.ready', [$user]);
        Auth::guard('web')->login($user);
        event('auth.login.succeeded', [$user]);
        event(new UserLoggedIn($user));

        if ($source !== null) {
            return $browserSync->start($request, $message['uid'], $source.$returnPath, $source);
        }

        return response('/* UCenter synchronized */', 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function validReturnPath(mixed $target): bool
    {
        if (!is_string($target) || strlen($target) > 2000 || !str_starts_with($target, '/')) {
            return false;
        }

        $path = rawurldecode($target);

        return !str_starts_with($path, '//') && !str_contains($path, '\\')
            && !preg_match('/[\x00-\x1f\x7f]/', $path)
            && !in_array(
                parse_url($path, PHP_URL_PATH),
                ['/api/bs-sync', ...SyncTargets::PEER_CALLBACK_PATHS],
                true,
            );
    }

    private function plain(string $body, int $status = 200): Response
    {
        return response($body, $status, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
