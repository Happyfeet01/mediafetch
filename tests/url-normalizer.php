<?php

declare(strict_types=1);

require __DIR__ . '/../lib/Ytdl/UrlNormalizer.php';

use OCA\NCDownloader\Ytdl\UrlNormalizer;

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$radio = 'https://www.youtube.com/watch?v=KG9-1kCxIKU&list=RDKG9-1kCxIKU&start_radio=1';
$single = UrlNormalizer::singleVideoUrl($radio);
verify(!str_contains($single, 'list='), 'Radio list was not removed');
verify(!str_contains($single, 'start_radio'), 'start_radio was not removed');
verify(str_contains($single, 'v=KG9-1kCxIKU'), 'Video id was lost');

$playlist = 'https://www.youtube.com/watch?v=KG9-1kCxIKU&list=PL123&index=4';
verify(UrlNormalizer::singleVideoUrl($playlist) === $playlist, 'Explicit playlist URL must be unchanged');
$plain = 'https://www.youtube.com/watch?v=KG9-1kCxIKU';
verify(UrlNormalizer::singleVideoUrl($plain) === $plain, 'Plain video URL must be unchanged');
$other = 'https://example.com/watch?v=x&list=RD1&start_radio=1';
verify(UrlNormalizer::singleVideoUrl($other) === $other, 'Non-YouTube URL must be unchanged');

echo "YouTube radio URL normalization passed.\n";
