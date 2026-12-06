<?php

declare(strict_types=1);

namespace Integration\UCenter;

use App\Events\UserLoggedIn;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use AIHUCenterSyncProgress as Progress;

require_once dirname(__DIR__).'/SyncProgress.php';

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
        $direct = $request->query('_ucenter_direct') === '1';
        $source = null;
        if ($returnPath !== null) {
            $source = SyncTargets::origin((string) $request->headers->get('referer'));
            $callbacks = $settings->syncCallbacks();
            if ($source === null || !isset($callbacks[$source])
                || !$this->validReturnPath($returnPath, parse_url($callbacks[$source], PHP_URL_PATH))) {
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
                    return $direct
                        ? redirect()->away(Progress::report($source, $returnPath, 'failed', (string) option_localized('site_name')), 303)
                        : $browserSync->logout($request, $destination, $source);
                }

                event('auth.logout.before', [$active]);
                Auth::guard('web')->logout();
                event('auth.logout.after', [$active]);
            }
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $direct
                ? redirect()->away(Progress::report($source, $returnPath, 'done', (string) option_localized('site_name')), 303)
                : $browserSync->logout($request, $destination, $source);
        }

        $uid = $message['uid'];
        $user = $accounts->linkedUser($uid);
        $active = $request->user('web');
        if ($active !== null && $active->uid !== $user?->uid) {
            return $this->skipOrReject($source, $returnPath, $direct, 409);
        }
        if (($user === null && $source === null) || $user?->permission === User::BANNED) {
            return $this->skipOrReject($source, $returnPath, $direct, 403);
        }
        if (!$receipts->claim($code)) {
            return $this->plain('-1', 403);
        }

        if ($user === null) {
            try {
                $profile = $settings->client()->profile($uid);
            } catch (RuntimeException $error) {
                report($error);

                return $this->skipOrReject($source, $returnPath, $direct, 502);
            }
            try {
                $user = $accounts->resolveSyncUser($uid, $profile['email'], $profile['username'], (string) $request->ip());
            } catch (ValidationException) {
                return $this->skipOrReject($source, $returnPath, $direct, 409);
            }
            if ($user === null || $user->permission === User::BANNED) {
                return $this->skipOrReject($source, $returnPath, $direct, 403);
            }
            $accounts->ensureLoginPlayer($user, $profile['username']);
        }

        event('auth.login.ready', [$user]);
        Auth::guard('web')->login($user);
        event('auth.login.succeeded', [$user]);
        event(new UserLoggedIn($user));

        if ($source !== null) {
            if ($direct) {
                return redirect()->away(Progress::report($source, $returnPath, 'done', (string) option_localized('site_name')), 303);
            }
            return $browserSync->start($request, $message['uid'], $source.$returnPath, $source);
        }

        return response('/* UCenter synchronized */', 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function validReturnPath(mixed $target, string $callbackPath): bool
    {
        if (!is_string($target) || strlen($target) > 2000 || !str_starts_with($target, '/')) {
            return false;
        }

        $decoded = rawurldecode($target);
        $path = parse_url($decoded, PHP_URL_PATH) ?: '';

        return !str_starts_with($decoded, '//') && !str_contains($decoded, '\\')
            && !preg_match('/[\x00-\x1f\x7f]/', $decoded)
            && !preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path)
            && $path !== $callbackPath;
    }

    private function skipOrReject(?string $source, mixed $path, bool $direct, int $status): RedirectResponse|Response
    {
        if ($direct && $source !== null && is_string($path)
            && preg_match('~^/(?:api/ucenter-sync-next\?flow=[a-f0-9]{32,48}|user/ucenter/sync/next/[a-f0-9]{32}|api/discuz-sync-next\.php)$~D', $path)) {
            return redirect()->away(Progress::report($source, $path, 'failed', (string) option_localized('site_name')), 303, ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
        }
        return $this->plain('-1', $status);
    }

    private function plain(string $body, int $status = 200): Response
    {
        return response($body, $status, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
