<?php

declare(strict_types=1);

namespace Integration\UCenter;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;

final class BrowserSync
{
    public function __construct(
        private Settings $settings,
        private SyncTargets $syncTargets,
    ) {
    }

    public function start(
        Request $request,
        int $remoteId,
        string $destination,
        ?string $source = null,
    ): Response|RedirectResponse {
        return $this->synchronize($request, $remoteId, $destination, $source);
    }

    public function logout(Request $request, string $destination, ?string $source = null): Response|RedirectResponse
    {
        return $this->synchronize($request, null, $destination, $source);
    }

    private function synchronize(
        Request $request,
        ?int $remoteId,
        string $destination,
        ?string $source,
    ): Response|RedirectResponse {
        $origins = $remoteId !== null && $source === null
            ? $this->settings->syncOrigins()
            : array_diff($this->settings->topLevelSyncOrigins(), [$source]);
        $legacyId = $this->settings->legacyAppId();
        if ($legacyId <= 0 || $origins === []) {
            return redirect()->to($destination);
        }

        try {
            $client = $this->settings->client();
            $html = $remoteId === null ? $client->synchronizeLogout($legacyId) : $client->synchronizeLogin($remoteId, $legacyId);
            $targets = $this->syncTargets->extract($html, $origins);
        } catch (RuntimeException $error) {
            report($error);

            return redirect()->to($destination)->with('ucenter_sync_warning', '本站会话已更新，UCenter 同步暂时不可用。');
        }

        return $this->begin($request, $targets, $destination);
    }

    private function begin(Request $request, array $targets, string $destination): Response|RedirectResponse
    {
        $topLevel = $this->settings->topLevelSyncOrigins();
        $steps = [];
        $iframes = [];
        foreach ($targets as $target) {
            $origin = SyncTargets::origin($target);
            if (!in_array($origin, $topLevel, true)) {
                $iframes[] = $target;

                continue;
            }

            parse_str(parse_url($target, PHP_URL_QUERY) ?? '', $parameters);
            if (parse_url($target, PHP_URL_PATH) === '/api/uc.php'
                && is_string($parameters['code'] ?? null) && $parameters['code'] !== ''
                && is_string($parameters['time'] ?? null) && ctype_digit($parameters['time'])) {
                $steps[$origin] ??= $parameters;
            }
        }

        $request->session()->forget('ucenter.browser_sync');

        return $this->advance($request, [
            'uid' => $request->user()?->getAuthIdentifier(),
            'instance' => $this->settings->instance(),
            'expires' => time() + 55,
            'steps' => $steps,
            'iframes' => $iframes,
            'destination' => $destination,
        ]);
    }

    public function next(Request $request, string $token): Response|RedirectResponse
    {
        $flow = $request->session()->get('ucenter.browser_sync');
        if ($flow === null || $flow['uid'] !== $request->user()?->getAuthIdentifier()
            || $flow['instance'] !== $this->settings->instance() || !hash_equals($flow['token'], $token)) {
            return $request->user() === null ? redirect()->to(url('/')) : redirect()->route('user.home');
        }

        $request->session()->forget('ucenter.browser_sync');
        if ($flow['expires'] <= time()) {
            return redirect()->to($flow['destination']);
        }

        return $this->advance($request, $flow);
    }

    private function advance(Request $request, array $flow): Response|RedirectResponse
    {
        $origin = array_key_first($flow['steps']);
        if ($origin === null) {
            if ($flow['iframes'] === []) {
                return redirect()->to($flow['destination']);
            }

            return response()->view('Integration\\UCenter::auth.synchronize', [
                'targets' => $flow['iframes'],
                'destination' => $flow['destination'],
            ], 200, ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
        }

        $parameters = $flow['steps'][$origin];
        unset($flow['steps'][$origin]);
        $flow['token'] = bin2hex(random_bytes(16));
        $request->session()->put('ucenter.browser_sync', $flow);
        $parameters['return_path'] = route('ucenter.sync.next', ['token' => $flow['token']], false);

        return response()->view('Integration\\UCenter::auth.sync-hop', [
            'target' => $origin.'/api/uc.php?'.http_build_query($parameters, '', '&', PHP_QUERY_RFC3986),
            'origin' => $origin,
            'destination' => $flow['destination'],
            'step_token' => $flow['token'],
        ], 200, ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'origin']);
    }
}
