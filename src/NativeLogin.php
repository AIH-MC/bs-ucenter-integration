<?php

declare(strict_types=1);

namespace Integration\UCenter;

use App\Events\UserLoggedIn;
use App\Events\UserTryToLogin;
use App\Models\Player;
use App\Models\User;
use App\Rules\Captcha;
use Blessing\Filter;
use Blessing\Rejection;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Vectorface\Whip\Whip;

final class NativeLogin
{
    public function __construct(
        private Settings $settings,
        private AuthController $controller,
        private Accounts $accounts,
        private Filter $filter,
        private Captcha $captcha,
    ) {
    }

    public function handle(Request $request, Closure $next): JsonResponse
    {
        ['identification' => $identification, 'password' => $password] = $request->validate([
            'identification' => 'required|string',
            'password' => 'required|string|min:6|max:32',
        ]);
        $can = $this->filter->apply('can_login', null, [$identification, $password]);
        if ($can instanceof Rejection) {
            return json($can->getReason(), 1);
        }

        $isEmail = filter_var($identification, FILTER_VALIDATE_EMAIL) !== false;
        $authType = $isEmail ? 'email' : 'username';
        event('auth.login.attempt', [$identification, $password, $authType]);
        event(new UserTryToLogin($identification, $authType));

        $ip = (string) $this->filter->apply('client_ip', (new Whip())->getValidIpAddress());
        $key = sha1('login_fails_'.$ip);
        $failures = (int) Cache::get($key, 0);
        if ($failures > 3) {
            $request->validate(['captcha' => ['required', $this->captcha]]);
        }

        $user = $isEmail
            ? User::where('email', $identification)->first()
            : Player::where('name', $identification)->first()?->user;
        // A successful local-only login should not consume a UCenter failure attempt.
        $localHashMatches = $user !== null && $this->accounts->remoteId($user) === null
            && app('cipher')->verify($password, $user->password, config('secure.salt'));
        try {
            $account = $this->settings->client()->login(
                $identification,
                $password,
                (string) $this->filter->apply('client_ip', $request->ip()),
                !$localHashMatches,
            );
        } catch (RuntimeException $error) {
            report($error);

            return json('UCenter 暂时无法处理登录请求。', 1);
        }

        if ($account['status'] > 0) {
            $response = $this->controller->completeNativeLogin($request, $account);
            Cache::forget($key);
            $request->session()->forget('login_fails');

            return $response;
        }

        if ($account['status'] === -1 && $user === null) {
            return json(trans('auth.validation.user'), 2);
        }
        if ($account['status'] === -1 && $user !== null && $this->accounts->remoteId($user) === null) {
            event('auth.login.ready', [$user]);
            if ($user->verifyPassword($password)) {
                Cache::forget($key);
                $request->session()->forget('login_fails');
                Auth::login($user, $request->boolean('keep'));
                event('auth.login.succeeded', [$user]);
                event(new UserLoggedIn($user));

                return json(trans('auth.login.success'), 0, [
                    'redirectTo' => $request->session()->pull('last_requested_path', url('/user')),
                ]);
            }
        }

        $failures++;
        Cache::put($key, $failures, 3600);
        if ($user !== null) {
            event('auth.login.failed', [$user, $failures]);
        }

        $message = $account['status'] === -4 ? 'UCenter 登录尝试过多，请稍后重试。' : trans('auth.validation.password');

        return json($message, 1, ['login_fails' => $failures]);
    }
}
