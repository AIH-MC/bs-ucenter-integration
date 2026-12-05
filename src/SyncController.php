<?php

declare(strict_types=1);

namespace Integration\UCenter;

use App\Events\UserLoggedIn;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

final class SyncController
{
    public function receive(Request $request, Settings $settings, LegacyCode $codec, Accounts $accounts): Response
    {
        $code = $request->query('code');
        $message = is_string($code) ? $codec->decode($code, $settings->legacyKey(), time()) : null;
        if ($message === null) {
            return $this->plain('-1', 403);
        }
        if ($message['action'] === 'test') {
            return $this->plain('1');
        }

        $user = $accounts->linkedUser($message['uid']);
        if ($user === null || $user->permission === User::BANNED) {
            return $this->plain('-1', 403);
        }
        $active = $request->user('web');
        if ($active !== null && $active->uid !== $user->uid) {
            return $this->plain('-1', 409);
        }
        if (!Cache::add('ucenter:sync:'.hash('sha256', $code), true, LegacyCode::VALIDITY_SECONDS * 2)) {
            return $this->plain('-1', 403);
        }

        event('auth.login.ready', [$user]);
        Auth::guard('web')->login($user);
        event('auth.login.succeeded', [$user]);
        event(new UserLoggedIn($user));

        return response('/* UCenter synchronized */', 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function plain(string $body, int $status = 200): Response
    {
        return response($body, $status, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
