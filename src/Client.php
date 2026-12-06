<?php

declare(strict_types=1);

namespace Integration\UCenter;

use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockProvider;
use RuntimeException;

final class Client
{
    private string $endpoint;
    private string $tokenKey;
    private ?array $token = null;

    public function __construct(
        string $url,
        private string $appId,
        private string $secret,
        private ?string $caBundle = null,
        private ?Repository $cache = null,
    ) {
        $parts = parse_url($url);
        if (!$parts || ($parts['scheme'] ?? null) !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new RuntimeException('UCenter requires an HTTPS endpoint without credentials, query or fragment.');
        }
        if (!ctype_digit($appId) || $secret === '') {
            throw new RuntimeException('UCenter REST credentials are incomplete.');
        }

        $root = rtrim($url, '/');
        $this->endpoint = (str_ends_with($root, '/api') ? $root : $root.'/api').'/?';
        $this->tokenKey = 'ucenter:rest:'.hash('sha256', $this->endpoint."\0".$appId."\0".$secret);
    }

    /** @return array{status: int, username?: string, email?: string} */
    public function login(string $account, string $password, string $ip, bool $recordFailure = true): array
    {
        $response = $this->authenticatedRequest('/user/login', [
            'username' => $account,
            'isuid' => filter_var($account, FILTER_VALIDATE_EMAIL) === false ? 0 : 2,
            'password' => $password,
            'ip' => $ip,
            'nolog' => $recordFailure ? 0 : 1,
        ]);
        $data = $response['data'] ?? null;
        if (!is_array($data) || !is_numeric($data['status'] ?? null)) {
            throw new RuntimeException('UCenter returned an invalid login response.');
        }

        $status = (int) $data['status'];
        if ($status <= 0) {
            return ['status' => $status];
        }
        if (!is_string($data['username'] ?? null) || !is_string($data['email'] ?? null)) {
            throw new RuntimeException('UCenter returned an incomplete account.');
        }

        return ['status' => $status, 'username' => $data['username'], 'email' => $data['email']];
    }

    /** @return array{username: string, email: string} */
    public function profile(int $uid): array
    {
        $response = $this->authenticatedRequest('/user/get_user', ['username' => $uid, 'isuid' => 1]);
        $profile = $response['data'] ?? null;
        if ($response['ret'] !== 0 || !is_array($profile) || (string) ($profile['uid'] ?? '') !== (string) $uid
            || !is_string($profile['username'] ?? null) || $profile['username'] === ''
            || !is_string($profile['email'] ?? null)) {
            throw new RuntimeException('UCenter did not return the requested account.');
        }

        return ['username' => $profile['username'], 'email' => $profile['email']];
    }

    public function register(string $username, string $email, string $password, string $ip): int
    {
        $response = $this->authenticatedRequest('/user/register', [
            'username' => $username,
            'email' => $email,
            'password' => $password,
            'regip' => $ip,
        ]);

        return $response['ret'];
    }

    public function synchronizeLogin(int $uid, int $legacyAppId): string
    {
        if ($uid <= 0 || $legacyAppId <= 0) {
            throw new RuntimeException('UCenter synchronization requires a valid UID and legacy application ID.');
        }

        return $this->authenticatedRequest('/user/synlogin/'.$legacyAppId, ['uid' => $uid], true);
    }

    public function synchronizeLogout(int $legacyAppId): string
    {
        if ($legacyAppId <= 0) {
            throw new RuntimeException('UCenter synchronization requires a valid legacy application ID.');
        }

        return $this->authenticatedRequest('/user/synlogout/'.$legacyAppId, [], true);
    }

    private function authenticatedRequest(string $action, array $fields, bool $allowHtml = false): array|string
    {
        $token = $this->getToken();
        $response = $this->decode($this->request($action, $fields, $token), $allowHtml);
        if (is_array($response) && in_array($response['ret'], [-105, -106, -108], true)) {
            $response = $this->decode($this->request($action, $fields, $this->getToken($token)), $allowHtml);
        }
        if (is_array($response) && ($allowHtml || $response['ret'] <= -100)) {
            throw new RuntimeException('UCenter API error '.$response['ret'].'.');
        }

        return $response;
    }

    private function getToken(?string $rejected = null): string
    {
        if ($this->usableToken($this->token, $rejected)) {
            return $this->token['token'];
        }

        $store = $this->cache?->getStore();
        if ($store instanceof LockProvider) {
            $this->token = $store->lock($this->tokenKey.':lock', 20)->block(7, function () use ($rejected): array {
                $cached = $this->cache->get($this->tokenKey);
                if ($this->usableToken($cached, $rejected)) {
                    return $cached;
                }
                $created = $this->issueToken();
                $this->cache->put($this->tokenKey, $created, max(1, $created['expires_in'] - time()));

                return $created;
            });
        } else {
            $this->token = $this->issueToken();
        }

        return $this->token['token'];
    }

    private function issueToken(): array
    {
        $response = $this->decode($this->request('/token', []));
        if ($response['ret'] !== 0 || !is_string($response['token'] ?? null) || $response['token'] === ''
            || !is_numeric($response['expires_in'] ?? null) || (int) $response['expires_in'] <= time()) {
            throw new RuntimeException('UCenter rejected application authentication ('.$response['ret'].').');
        }

        return ['token' => $response['token'], 'expires_in' => (int) $response['expires_in']];
    }

    private function usableToken(mixed $entry, ?string $rejected): bool
    {
        return is_array($entry) && is_string($entry['token'] ?? null)
            && $entry['token'] !== $rejected && ($entry['expires_in'] ?? 0) > time() + 30;
    }

    private function decode(string $body, bool $allowHtml = false): array|string
    {
        $decoded = json_decode($body, true);
        if (is_array($decoded) && is_numeric($decoded['ret'] ?? null)) {
            $decoded['ret'] = (int) $decoded['ret'];

            return $decoded;
        }
        if (is_int($decoded)) {
            return ['ret' => $decoded];
        }
        if ($allowHtml && ($body === '' || str_starts_with(ltrim($body), '<script '))) {
            return $body;
        }

        throw new RuntimeException('UCenter returned an unexpected response.');
    }

    private function request(string $action, array $fields, ?string $token = null): string
    {
        $nonce = bin2hex(random_bytes(16));
        $timestamp = time();
        $headers = [
            'Content-Type: application/x-www-form-urlencoded',
            'appid: '.$this->appId,
            'nonce: '.$nonce,
            't: '.$timestamp,
            'sign: '.base64_encode(hash('sha256', $nonce.$timestamp.$this->secret)),
        ];
        if ($token !== null) {
            $headers[] = 'token: '.$token;
        }

        $handle = curl_init($this->endpoint.$action);
        $options = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields, '', '&', PHP_QUERY_RFC3986),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($this->caBundle !== null) {
            $options[CURLOPT_CAINFO] = $this->caBundle;
        }

        curl_setopt_array($handle, $options);
        $body = curl_exec($handle);
        $httpStatus = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if (!is_string($body) || $httpStatus < 200 || $httpStatus >= 300) {
            throw new RuntimeException('UCenter request failed (HTTP '.$httpStatus.', cURL '.curl_errno($handle).').');
        }

        return $body;
    }
}
