<?php

declare(strict_types=1);

namespace Integration\UCenter;

use App\Events\UserTryToLogin;
use App\Models\Player;
use App\Models\User;
use App\Rules\Captcha;
use Blessing\Filter;
use Blessing\Rejection;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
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

    public function handle(Request $request, Closure $next): Response
    {
        $identification = $request->input('identification');
        $password = $request->input('password');
        if (is_string($identification) && is_string($password)) {
            $isEmail = filter_var($identification, FILTER_VALIDATE_EMAIL) !== false;
            $user = $isEmail
                ? User::where('email', $identification)->first()
                : Player::where('name', $identification)->first()?->user;
            if ($user !== null && ($remoteId = $this->accounts->remoteId($user)) !== null) {
                return $this->loginBound($request, $user, $remoteId, $identification, $password, $isEmail);
            }
        }

        $response = $next($request);
        if (!$response instanceof JsonResponse || !$response->isSuccessful() || !$this->settings->hasRestSecret()) {
            return $response;
        }

        $data = $response->getData(true);
        if (($data['code'] ?? null) !== 2 && !(($data['code'] ?? null) === 1 && isset($data['data']['login_fails']))) {
            return $response;
        }
        if (!is_string($identification) || !is_string($password)) {
            return $response;
        }

        // The native controller has already enforced login hooks and any CAPTCHA challenge.
        return $this->controller->loginFromNativeForm($request, $response);
    }

    private function loginBound(
        Request $request,
        User $user,
        int $remoteId,
        string $identification,
        string $password,
        bool $isEmail,
    ): JsonResponse {
        $request->validate(['identification' => 'required', 'password' => 'required|min:6|max:32']);
        $can = $this->filter->apply('can_login', null, [$identification, $password]);
        if ($can instanceof Rejection) {
            return json($can->getReason(), 1);
        }

        $authType = $isEmail ? 'email' : 'username';
        event('auth.login.attempt', [$identification, $password, $authType]);
        event(new UserTryToLogin($identification, $authType));

        $ip = (string) $this->filter->apply('client_ip', (new Whip())->getValidIpAddress());
        $key = sha1('login_fails_'.$ip);
        $failures = (int) Cache::get($key, 0);
        if ($failures > 3) {
            $request->validate(['captcha' => ['required', $this->captcha]]);
        }

        $failure = json(trans('auth.validation.password'), 1, ['login_fails' => $failures + 1]);
        $response = $this->controller->loginFromNativeForm($request, $failure, $remoteId);
        if ($response === $failure) {
            $failures++;
            Cache::put($key, $failures, 3600);
            event('auth.login.failed', [$user, $failures]);
        }

        return $response;
    }
}
