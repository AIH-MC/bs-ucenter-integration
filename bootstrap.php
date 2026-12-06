<?php

declare(strict_types=1);

use App\Events\ConfigureRoutes;
use App\Events\PluginWasEnabled;
use App\Services\PluginManager;
use Blessing\Filter;
use Blessing\Rejection;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Routing\Events\RouteMatched;
use Integration\UCenter\AuthController;
use Integration\UCenter\BrowserLogout;
use Integration\UCenter\BrowserSync;
use Integration\UCenter\NativeLogin;
use Integration\UCenter\Settings;
use Integration\UCenter\SettingsController;
use Integration\UCenter\SinglePlayer;
use Integration\UCenter\SyncController;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

return static function (Dispatcher $events, Filter $filter, Settings $settings, PluginManager $plugins): void {
    $namespace = 'Integration\\UCenter::';
    $views = array_map(
        static fn (string $view): string => $namespace.'auth.'.$view,
        ['login', 'register', 'external-register', 'external-registration'],
    );
    $views[] = 'auth.register';
    view()->composer($views, static function ($view) use ($settings): void {
        $oldInput = array_intersect_key(
            session()->getOldInput(),
            array_flip(['account', 'username', 'email', 'player_name']),
        );

        $view->with([
            'ucenter_old_input' => array_filter($oldInput, 'is_string'),
            'ucenter_registration_url' => $settings->registrationUrl(),
            'ucenter_player_name_required' => (bool) option('register_with_player_name'),
            'ucenter_recaptcha_sitekey' => (string) option('recaptcha_sitekey', ''),
            'ucenter_recaptcha_invisible' => (bool) option('recaptcha_invisible'),
        ]);
    });
    $filter->add('auth_page_rows:register', static function (array $rows) use ($namespace, $settings): array {
        if ($settings->registrationClosed()) {
            return [$namespace.'auth.external-registration'];
        }
        if ($settings->hasRestSecret()) {
            $rows[] = $namespace.'auth.registration-link';
        }

        return $rows;
    }, PHP_INT_MAX);
    $filter->add('can_register', static function ($previous) use ($settings) {
        return $settings->registrationClosed() ? new Rejection('站内注册已关闭。') : $previous;
    }, PHP_INT_MAX);
    $events->listen(RouteMatched::class, static function (RouteMatched $event): void {
        if (($event->request->isMethod('POST') && $event->route->uri() === 'auth/logout')
            || ($event->request->isMethod('GET') && $event->route->uri() === '/')) {
            if (!in_array(BrowserLogout::class, $event->route->middleware(), true)) {
                $event->route->middleware(BrowserLogout::class);
            }
        }

        if ($event->request->isMethod('POST')
            && $event->route->uri() === 'auth/login'
            && !in_array(NativeLogin::class, $event->route->middleware(), true)) {
            $event->route->middleware(NativeLogin::class);
        }
    });
    $events->listen(ConfigureRoutes::class, static function (ConfigureRoutes $event) use ($namespace): void {
        $router = $event->router;
        $routes = $router->getRoutes();
        $routes->refreshNameLookups();
        foreach (['user.player.add', 'admin.players.owner'] as $name) {
            $routes->getByName($name)?->middleware(SinglePlayer::class);
        }
        $router->group(['prefix' => 'auth/ucenter', 'as' => 'ucenter.', 'middleware' => ['web', 'guest']], static function () use ($router, $namespace): void {
            $router->view('login', $namespace.'auth.login')->name('login');
            $router->post('login', [AuthController::class, 'login'])->middleware('throttle:12,1')->name('login.submit');
            $router->get('register', static function (Settings $settings) use ($namespace) {
                return view($namespace.($settings->registrationClosed() ? 'auth.external-register' : 'auth.register'));
            })->name('register');
            $router->post('register', [AuthController::class, 'register'])->middleware('throttle:6,1')->name('register.submit');
            $router->get('confirm-account', [AuthController::class, 'confirmPage'])->name('confirm');
            $router->post('confirm-account', [AuthController::class, 'confirmAccount'])->middleware('throttle:6,1')->name('confirm.submit');
        });
        $router->get('user/ucenter/sync', [AuthController::class, 'finishNativeSync'])
            ->middleware(['web', 'authorize'])
            ->name('ucenter.sync.complete');
        $router->get('user/ucenter/sync/next/{token}', [BrowserSync::class, 'next'])
            ->where('token', '[a-f0-9]{32}')
            ->middleware('web')
            ->name('ucenter.sync.next');
        $router->post('admin/ucenter/settings', [SettingsController::class, 'save'])
            ->middleware(['web', 'authorize', 'role:super-admin'])
            ->name('ucenter.settings.save');
        $router->get('user/ucenter/sync/background', static function () {
            $image = __DIR__.'/img/ucenter-sync-portrait-v2.jpg';
            abort_unless(is_readable($image), 404);
            return response(file_get_contents($image), 200, [
                'Content-Type' => 'image/jpeg',
                'Cache-Control' => 'private, max-age=86400',
            ]);
        })->name('ucenter.sync.background');
        $router->get('api/bs-sync', [SyncController::class, 'receive'])
            ->middleware('web')
            ->name('ucenter.sync.receive');
    });

    $events->listen(PluginWasEnabled::class, static function (PluginWasEnabled $event) use ($plugins): void {
        $integration = $plugins->get('ucenter-integration');
        if (!$integration?->isEnabled()
            || !array_key_exists($event->plugin->name, $integration->getManifestAttr('enchants.conflicts', []))) {
            return;
        }

        $plugins->disable($event->plugin);
        throw new ConflictHttpException('请先停用 UCenter 对接，再启用此插件。');
    });
};
