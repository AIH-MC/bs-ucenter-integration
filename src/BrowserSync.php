<?php

declare(strict_types=1);

namespace Integration\UCenter;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;
use AIHUCenterSyncProgress as Progress;

require_once dirname(__DIR__).'/SyncProgress.php';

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
        ?string $username = null,
    ): Response|RedirectResponse {
        return $this->synchronize($request, $remoteId, $destination, $source, $username);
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
        ?string $username = null,
    ): Response|RedirectResponse {
        $callbacks = $this->settings->syncCallbacks();
        if ($source !== null) {
            unset($callbacks[$source]);
        }
        $legacyId = $this->settings->legacyAppId();
        if ($legacyId <= 0 || $callbacks === []) {
            return redirect()->to($destination);
        }

        try {
            $client = $this->settings->client();
            $html = $remoteId === null ? $client->synchronizeLogout($legacyId) : $client->synchronizeLogin($remoteId, $legacyId);
            $targets = $this->syncTargets->extract($html, $callbacks);
        } catch (RuntimeException $error) {
            report($error);

            return redirect()->to($destination)->with('ucenter_sync_warning', '本站会话已更新，UCenter 同步暂时不可用。');
        }

        return $this->begin(
            $request, $targets, $callbacks, $destination,
            $remoteId === null ? null : ($username ?? (string) $request->user()?->nickname),
        );
    }

    private function begin(
        Request $request, array $targets, array $callbacks, string $destination, ?string $username,
    ): Response|RedirectResponse
    {
        $steps = [];
        foreach ($targets as $origin => $target) {
            parse_str(parse_url($target, PHP_URL_QUERY) ?? '', $parameters);
            $path = parse_url($target, PHP_URL_PATH);
            $steps[$origin] = ['path' => $path, 'parameters' => $parameters];
        }

        $request->session()->forget('ucenter.browser_sync');

        return $this->advance($request, [
            'uid' => $request->user()?->getAuthIdentifier(),
            'instance' => $this->settings->instance(),
            'expires' => time() + 55,
            'steps' => $steps,
            'progress' => Progress::begin(
                $request->getSchemeAndHttpHost(), (string) option_localized('site_name'), $callbacks, $targets, $username,
            ),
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

        if (isset($flow['progress'])) {
            Progress::consume($flow['progress'], $request->query('uc_result'), $request->query('uc_site'));
        }
        return $this->advance($request, $flow);
    }

    private function advance(Request $request, array $flow): Response|RedirectResponse
    {
        $origin = array_key_first($flow['steps']);
        if ($origin === null) {
            return isset($flow['progress']) && isset($flow['token'])
                ? $this->page($flow, $flow['destination'], Progress::next($flow['progress'], null))
                : redirect()->to($flow['destination']);
        }

        $step = $flow['steps'][$origin];
        if (!isset($step['path'])) {
            return redirect()->to($flow['destination']);
        }

        ['path' => $path, 'parameters' => $parameters] = $step;
        unset($flow['steps'][$origin]);
        $flow['token'] = bin2hex(random_bytes(16));
        $progress = isset($flow['progress']) ? Progress::next($flow['progress'], $origin) : [];
        $request->session()->put('ucenter.browser_sync', $flow);
        $parameters['return_path'] = route('ucenter.sync.next', ['token' => $flow['token']], false);
        $parameters['_ucenter_direct'] = '1';

        return $this->page($flow, $origin.$path.'?'.http_build_query($parameters, '', '&', PHP_QUERY_RFC3986), $progress);
    }

    private function page(array $flow, string $target, array $progress): Response
    {
        $html = Progress::page(
            dirname(__DIR__).'/views/auth/sync-progress.html',
            $target, $flow['destination'], (string) option_localized('site_name'), $this->settings->syncBackground(), $progress,
        );
        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'origin',
        ]);
    }
}
