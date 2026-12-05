<?php

declare(strict_types=1);

namespace Integration\UCenter;

use App\Events\UserLoggedIn;
use App\Models\User;
use App\Rules\Captcha;
use App\Rules\PlayerName;
use Blessing\Filter;
use Blessing\Rejection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Vectorface\Whip\Whip;

final class AuthController
{
    public function __construct(
        private Settings $settings,
        private Accounts $accounts,
        private Filter $filter,
        private SyncTargets $syncTargets,
    ) {
    }

    public function login(Request $request): RedirectResponse|Response|JsonResponse
    {
        $data = $request->validate($this->loginRules());
        $account = $this->authenticate($data['account'], $data['password'], $request);
        return $this->completeLogin($request, $account);
    }

    public function loginFromNativeForm(Request $request, JsonResponse $native, ?int $expectedUid = null): JsonResponse
    {
        try {
            $account = $this->settings->client()->login(
                $request->input('identification'),
                $request->input('password'),
                $this->clientIp($request),
            );
        } catch (RuntimeException $error) {
            report($error);

            return json('UCenter 暂时无法处理登录请求。', 1, (array) ($native->getData(true)['data'] ?? []));
        }
        if ($account['status'] <= 0 || ($expectedUid !== null && $account['status'] !== $expectedUid)) {
            return $native;
        }

        $response = $this->completeLogin($request, $account, true);
        $ip = (string) $this->filter->apply('client_ip', (new Whip())->getValidIpAddress());
        Cache::forget(sha1('login_fails_'.$ip));
        $request->session()->forget('login_fails');

        return $response;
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

        return $this->startSession($request, $user, $uid);
    }

    public function confirmPage(Request $request): RedirectResponse|Response
    {
        if ($this->pendingLink($request) === null) {
            return redirect()->route('auth.login');
        }

        return response()->view('Integration\\UCenter::auth.confirm-account')->header('Cache-Control', 'no-store');
    }

    public function confirmAccount(Request $request): RedirectResponse|Response|JsonResponse
    {
        $pending = $this->pendingLink($request);
        if ($pending === null) {
            return redirect()->route('auth.login');
        }
        $data = $request->validate(['current_password' => ['required', 'string', 'max:255']]);
        $user = User::findOrFail($pending['user_id']);
        abort_if($user->permission === User::BANNED || strcasecmp($user->email, $pending['email']) !== 0, 403);
        if (!$user->verifyPassword($data['current_password'])) {
            throw ValidationException::withMessages(['current_password' => trans('auth.validation.password')]);
        }

        $this->accounts->bind($user, $pending['remote_id']);
        $request->session()->forget('ucenter.pending_link');

        return $this->startSession(
            $request,
            $user,
            $pending['remote_id'],
            remember: $pending['remember'],
            username: $pending['username'] ?? null,
        );
    }

    private function completeLogin(Request $request, array $account, bool $native = false): JsonResponse|RedirectResponse|Response
    {
        $remoteId = $account['status'];
        $user = $this->accounts->linkedUser($remoteId);
        if ($user === null) {
            $existing = $this->accounts->sameEmail($account['email']);
            if ($existing !== null) {
                abort_if($existing->permission === User::BANNED, 403);
                if ($this->accounts->remoteId($existing) !== null) {
                    throw ValidationException::withMessages(['account' => '此皮肤站账号已绑定另一个 UCenter 账号。']);
                }
                $request->session()->regenerate();
                $request->session()->put('ucenter.pending_link', [
                    'instance' => $this->settings->instance(),
                    'user_id' => $existing->uid,
                    'remote_id' => $remoteId,
                    'email' => $account['email'],
                    'username' => $account['username'],
                    'remember' => $native && $request->boolean('keep'),
                    'expires' => time() + 300,
                ]);

                return $this->loginRedirect(route('ucenter.confirm'), $native);
            }
            $user = $this->accounts->provision($remoteId, $account['email'], $account['username'], $this->clientIp($request));
        }

        return $this->startSession(
            $request,
            $user,
            $remoteId,
            $native,
            $native && $request->boolean('keep'),
            $account['username'],
        );
    }

    private function pendingLink(Request $request): ?array
    {
        $pending = $request->session()->get('ucenter.pending_link');
        if (!is_array($pending) || $pending['expires'] <= time() || $pending['instance'] !== $this->settings->instance()) {
            $request->session()->forget('ucenter.pending_link');

            return null;
        }

        return $pending;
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

    private function startSession(
        Request $request,
        User $user,
        int $remoteId,
        bool $native = false,
        bool $remember = false,
        ?string $username = null,
    ): JsonResponse|RedirectResponse|Response {
        abort_if($user->permission === User::BANNED, 403);
        event('auth.login.ready', [$user]);
        if ($username !== null) {
            $this->accounts->ensureLoginPlayer($user, $username);
        }
        $request->session()->forget('ucenter.pending_link');
        Auth::guard('web')->login($user, $remember);
        event('auth.login.succeeded', [$user]);
        event(new UserLoggedIn($user));

        $destination = $request->session()->pull('last_requested_path', route('user.home'));
        if ($native && $this->settings->legacyAppId() > 0 && $this->settings->syncOrigins() !== []) {
            $request->session()->put('ucenter.sync_destination', $destination);

            return $this->loginRedirect(route('ucenter.sync.complete'), true);
        }
        if ($native) {
            return $this->loginRedirect($destination, true);
        }

        return $this->synchronize($remoteId, $destination);
    }

    public function finishNativeSync(Request $request): RedirectResponse|Response
    {
        $destination = $request->session()->pull('ucenter.sync_destination');
        $remoteId = $this->accounts->remoteId($request->user());
        if ($destination === null || $remoteId === null) {
            return redirect()->route('user.home');
        }

        return $this->synchronize($remoteId, $destination);
    }

    private function synchronize(int $remoteId, string $destination): RedirectResponse|Response
    {
        $origins = $this->settings->syncOrigins();
        $legacyId = $this->settings->legacyAppId();
        if ($legacyId <= 0 || $origins === []) {
            return redirect()->to($destination);
        }

        try {
            $html = $this->settings->client()->synchronizeLogin($remoteId, $legacyId);
            $targets = $this->syncTargets->extract($html, $origins);
        } catch (RuntimeException $error) {
            report($error);

            return redirect()->to($destination)->with('ucenter_sync_warning', '已登录皮肤站，UCenter 同步暂时不可用。');
        }

        return response()->view('Integration\\UCenter::auth.synchronize', [
            'targets' => $targets,
            'destination' => $destination,
        ], 200, ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    private function loginRedirect(string $destination, bool $native): JsonResponse|RedirectResponse
    {
        return $native ? json(trans('auth.login.success'), 0, ['redirectTo' => $destination]) : redirect()->to($destination);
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
