<?php

declare(strict_types=1);

namespace Integration\UCenter;

use DOMDocument;

final class SyncTargets
{
    public static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return null;
        }

        $port = $parts['port'] ?? 443;

        return 'https://'.strtolower($parts['host']).($port === 443 ? '' : ':'.$port);
    }

    public static function endpoint(string $url, bool $signed = false): ?string
    {
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return null;
        }

        $origin = self::origin($url);
        $path = parse_url($url, PHP_URL_PATH);
        if ($origin === null || !is_string($path) || !preg_match('#^/[A-Za-z0-9._~/-]+$#D', $path)
            || str_contains($path, '//') || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path)
            || (!$signed && parse_url($url, PHP_URL_QUERY) !== null)) {
            return null;
        }

        return $origin.$path;
    }

    public static function callbacks(array $values): ?array
    {
        $callbacks = [];
        foreach ($values as $url) {
            $endpoint = is_string($url) ? self::endpoint($url) : null;
            if ($endpoint === null) {
                return null;
            }
            $origin = self::origin($endpoint);
            if (isset($callbacks[$origin])) {
                return null;
            }
            $callbacks[$origin] = $endpoint;
        }

        return $callbacks;
    }

    public function extract(string $html, array $callbacks): array
    {
        if ($html === '' || $callbacks === []) {
            return [];
        }
        $document = new DOMDocument();
        if (!$document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return [];
        }

        $targets = [];
        foreach ($document->getElementsByTagName('script') as $node) {
            $url = $node->getAttribute('src');
            $origin = self::origin($url);
            if ($origin === null || !isset($callbacks[$origin]) || self::endpoint($url, true) !== $callbacks[$origin]) {
                continue;
            }
            parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $parameters);
            if (is_string($parameters['code'] ?? null) && $parameters['code'] !== ''
                && is_string($parameters['time'] ?? null) && ctype_digit($parameters['time'])) {
                $targets[$origin] ??= $url;
            }
        }

        $ordered = [];
        foreach ($callbacks as $origin => $endpoint) {
            if (isset($targets[$origin])) {
                $ordered[$origin] = $targets[$origin];
            }
        }

        return $ordered;
    }
}
