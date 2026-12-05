<?php

declare(strict_types=1);

namespace Integration\UCenter;

use DOMDocument;

final class SyncTargets
{
    public const PEER_CALLBACK_PATHS = [
        '/api/acgnai-sync',
        '/api/aih-uc-sync',
        '/api/discuz-sync.php',
    ];

    public static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        if (!$parts || ($parts['scheme'] ?? null) !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return null;
        }

        $port = $parts['port'] ?? 443;

        return 'https://'.strtolower($parts['host']).($port === 443 ? '' : ':'.$port);
    }

    public function extract(string $html, array $origins): array
    {
        if ($html === '' || $origins === []) {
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
            if (!in_array($origin, $origins, true)) {
                continue;
            }
            $path = parse_url($url, PHP_URL_PATH) ?? '';
            if (str_contains($path, '/api/')) {
                $targets[$url] = $url;
            }
        }

        return array_values($targets);
    }
}
