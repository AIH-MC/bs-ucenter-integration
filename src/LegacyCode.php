<?php

declare(strict_types=1);

namespace Integration\UCenter;

final class LegacyCode
{
    public const VALIDITY_SECONDS = 300;

    public function decode(string $code, string $secret, int $now): ?array
    {
        if ($secret === '' || strlen($code) > 4096 || !preg_match('/^[a-f0-9]{4}[a-zA-Z0-9+\/]+$/D', $code)) {
            return null;
        }
        $ciphertext = base64_decode(substr($code, 4), true);
        if ($ciphertext === false || strlen($ciphertext) < 27
            || rtrim(base64_encode($ciphertext), '=') !== substr($code, 4)) {
            return null;
        }

        $digest = md5($secret);
        $keyA = md5(substr($digest, 0, 16));
        $keyB = md5(substr($digest, 16, 16));
        $key = $keyA.md5($keyA.substr($code, 0, 4));
        $decoded = $this->transform($ciphertext, $key);
        $payload = substr($decoded, 26);
        $expiry = substr($decoded, 0, 10);
        if (!ctype_digit($expiry) || ((int) $expiry !== 0 && (int) $expiry <= $now)
            || !hash_equals(substr(md5($payload.$keyB), 0, 16), substr($decoded, 10, 16))) {
            return null;
        }

        parse_str($payload, $fields);
        $time = $fields['time'] ?? null;
        if (!is_string($time) || !ctype_digit($time) || abs($now - (int) $time) > self::VALIDITY_SECONDS) {
            return null;
        }

        $action = $fields['action'] ?? null;
        $uid = $fields['uid'] ?? null;
        if ($action === 'test' || $action === 'synlogout') {
            return ['action' => $action];
        }
        if ($action === 'synlogin' && is_string($uid) && ctype_digit($uid) && (int) $uid > 0) {
            return ['action' => 'synlogin', 'uid' => (int) $uid];
        }

        return null;
    }

    private function transform(string $input, string $key): string
    {
        $state = range(0, 255);
        $keyLength = strlen($key);
        $j = 0;
        for ($i = 0; $i < 256; ++$i) {
            $j = ($j + $state[$i] + ord($key[$i % $keyLength])) % 256;
            [$state[$i], $state[$j]] = [$state[$j], $state[$i]];
        }

        $i = 0;
        $j = 0;
        $output = '';
        $length = strlen($input);
        for ($offset = 0; $offset < $length; ++$offset) {
            $i = ($i + 1) % 256;
            $j = ($j + $state[$i]) % 256;
            [$state[$i], $state[$j]] = [$state[$j], $state[$i]];
            $output .= $input[$offset] ^ chr($state[($state[$i] + $state[$j]) % 256]);
        }

        return $output;
    }
}
