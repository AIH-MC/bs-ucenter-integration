<?php

declare(strict_types=1);

namespace Integration\UCenter;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class NativeLogin
{
    public function __construct(private Settings $settings, private AuthController $controller)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (!$response instanceof JsonResponse || !$response->isSuccessful() || !$this->settings->hasRestSecret()) {
            return $response;
        }

        $data = $response->getData(true);
        if (($data['code'] ?? null) !== 2 && !(($data['code'] ?? null) === 1 && isset($data['data']['login_fails']))) {
            return $response;
        }
        if (!is_string($request->input('identification')) || !is_string($request->input('password'))) {
            return $response;
        }

        // The native controller has already enforced login hooks and any CAPTCHA challenge.
        return $this->controller->loginAfterNativeFailure($request, $response);
    }
}
