<?php

declare(strict_types=1);

namespace OCA\NCDownloader\Ytdl;

final class UrlNormalizer
{
    /**
     * YouTube "radio" / mix watch links carry list=RD... and start_radio=1.
     * A single watch link should not expand into the whole generated mix.
     */
    public static function singleVideoUrl(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return $url;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host !== 'youtube.com' && $host !== 'www.youtube.com' && $host !== 'm.youtube.com' && $host !== 'music.youtube.com') {
            return $url;
        }
        if (($parts['path'] ?? '') !== '/watch') {
            return $url;
        }

        parse_str((string) ($parts['query'] ?? ''), $query);
        if (empty($query['v'])) {
            return $url;
        }
        $list = (string) ($query['list'] ?? '');
        if (!str_starts_with($list, 'RD') && empty($query['start_radio'])) {
            return $url;
        }

        unset($query['list'], $query['start_radio'], $query['index']);
        $queryString = http_build_query($query);
        $rebuilt = $parts['scheme'] . '://' . $parts['host'] . $parts['path'];
        if ($queryString !== '') {
            $rebuilt .= '?' . $queryString;
        }
        if (!empty($parts['fragment'])) {
            $rebuilt .= '#' . $parts['fragment'];
        }
        return $rebuilt;
    }
}
