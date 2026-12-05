<?php

declare(strict_types=1);

namespace Integration\UCenter;

use App\Events\UserLoggedIn;
use App\Models\User;
use App\Rules\Captcha;
use App\Rules\PlayerName;
use Blessing\Filter;
use Blessing\Rejection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class AuthController
{
    public function __construct(
        private Settings $settings,
        private Accounts $accounts,
        private Filter $filter,
        private SyncTargets $syncTargets,
    ) {
    }

    public function login(Request $request): RedirectResponse|Response
    {
        $data = $request->validate($this->loginRules());
        $account = $this->authenticate($data['account'], $data['password'], $request);
        $user = $this->accounts->provision(
            $account['status'],
            $account['email'],
            $account['username'],
            $this->clientIp($request),
        );

        return $this->startSession($user, $account['status']);
    }

    public function register(Request $request, Captcha $captcha): RedirectResponse|Response
    {
        $this->checkRegistrationPermission();
        $rules = [
            'username' => ['required', 'string', 'max:50'],
            'email' => ['required', 'email', 'max:100'],
            'password' => ['required', 'string', 'min:8', 'max:32', 'confirmed'],
            'captcha' => ['required', $captcha],
        ];
        if (option('register_with_player_name')) {
            $rules['player_name'] = [
                'required',
                new PlayerName(),
                'min:'.option('player_name_length_min'),
                'max:'.option('player_name_length_max'),
            ];
        }
        $data = $request->validate($rules);
        $ip = $this->clientIp($request);
        $playerName = $data['player_name'] ?? null;
        $this->accounts->checkRegistrationAvailability($data['email'], $ip, $playerName);
        event('auth.registration.attempt', [$data]);
        event('auth.registration.ready', [$data]);

        try {
            $uid = $this->settings->client()->register($data['username'], $data['email'], $data['password'], $ip);
        } catch (RuntimeException $error) {
            report($error);
            abort(502, 'UCenter 暂时无法处理注册请求。');
        }
        if ($uid <= 0) {
            $reason = match ($uid) {
                -1, -2 => 'UCenter 不允许使用此用户名。',
                -3 => '该 UCenter 用户名已注册，请直接登录。',
                -4, -5 => 'UCenter 不允许使用此邮箱。',
                -6 => '该邮箱已在 UCenter 注册，请直接登录。',
                default => 'UCenter 未能创建账号。',
            };
            throw ValidationException::withMessages(['username' => $reason]);
        }

        $user = $this->accounts->provision($uid, $data['email'], $data['username'], $ip, $playerName);

        return $this->startSession($user, $uid);
    }

    public function bind(Request $request): RedirectResponse
    {
        $data = $request->validate($this->loginRules() + ['current_password' => ['required', 'string']]);
        $user = $request->user();
        if (!$user->verifyPassword($data['current_password'])) {
            throw ValidationException::withMessages(['current_password' => trans('auth.validation.password')]);
        }

        $account = $this->authenticate($data['account'], $data['password'], $request);
        $this->accounts->bind($user, $account['status']);

        return redirect()->route('ucenter.bind')->with('status', 'UCenter 账号绑定成功。');
    }

    private function authenticate(string $login, string $password, Request $request): array
    {
        $can = $this->filter->apply('can_login', null, [$login, $password]);
        if ($can instanceof Rejection) {
            throw ValidationException::withMessages(['account' => $can->getReason()]);
        }

        try {
            $account = $this->settings->client()->login($login, $password, $this->clientIp($request));
        } catch (RuntimeException $error) {
            report($error);
            abort(502, 'UCenter 暂时无法处理登录请求。');
        }
        if ($account['status'] <= 0) {
            throw ValidationException::withMessages(['account' => 'UCenter 账号或密码无效，或已触发登录限制。']);
        }

        return $account;
    }

    private function checkRegistrationPermission(): void
    {
        if ($this->settings->registrationClosed()) {
            abort(403, '站内注册已关闭。');
        }
        $can = $this->filter->apply('can_register', null);
        if ($can instanceof Rejection) {
            abort(403, $can->getReason());
        }
    }

    private function startSession(User $user, int $remoteId): RedirectResponse|Response
    {
        abort_if($user->permission === User::BANNED, 403);
        event('auth.login.ready', [$user]);
        Auth::guard('web')->login($user);
        event('auth.login.succeeded', [$user]);
        event(new UserLoggedIn($user));

        $origins = $this->settings->syncOrigins();
        $legacyId = $this->settings->legacyAppId();
        if ($legacyId <= 0 || $origins === []) {
            return redirect()->route('user.home');
        }

        try {
            $html = $this->settings->client()->synchronizeLogin($remoteId, $legacyId);
            $targets = $this->syncTargets->extract($html, $origins);
        } catch (RuntimeException $error) {
            report($error);

            return redirect()->route('user.home')->with('ucenter_sync_warning', '已登录皮肤站，UCenter 同步暂时不可用。');
        }

        return response()->view('Integration\\UCenter::auth.synchronize', [
            'targets' => $targets,
            'destination' => route('user.home'),
        ], 200, ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    private function clientIp(Request $request): string
    {
        return (string) $this->filter->apply('client_ip', $request->ip());
    }

    private function loginRules(): array
    {
        return [
            'account' => ['required', 'string', 'max:100'],
            'password' => ['required', 'string', 'max:255'],
        ];
    }
}
