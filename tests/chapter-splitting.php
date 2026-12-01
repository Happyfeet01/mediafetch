<?php

declare(strict_types=1);

require __DIR__ . '/../lib/Ytdl/DownloadPresets.php';
require __DIR__ . '/../lib/Ytdl/Ytdl.php';

use OCA\NCDownloader\Ytdl\DownloadPresets;
use OCA\NCDownloader\Ytdl\Ytdl;

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function argsOf(Ytdl $yt): array
{
    $prop = new ReflectionProperty(Ytdl::class, 'options');
    return $prop->getValue($yt);
}

function outputValues(array $args): array
{
    $values = [];
    foreach ($args as $index => $option) {
        if ($option === '--output') {
            $values[] = $args[$index + 1] ?? null;
        }
    }
    return $values;
}

function chapterValues(array $args): array
{
    return array_values(array_filter(
        outputValues($args),
        static fn($value): bool => is_string($value) && str_starts_with($value, 'chapter:')
    ));
}

function makeYtdl(array $settings): Ytdl
{
    return new Ytdl([
        'binary' => '/no/such/file/yt-dlp',
        'downloadDir' => '/workspace',
        'settings' => $settings,
    ]);
}

function configureChapterOutput(Ytdl $yt, string $defaultOutput): array
{
    $yt->setOption('--output', $defaultOutput);
    $method = new ReflectionMethod(Ytdl::class, 'configureChapterOutput');
    $method->setAccessible(true);
    $method->invoke($yt);
    return argsOf($yt);
}

$template = '%(title).48s - %(section_number)03d %(section_title).96s.%(ext)s';
$defaultOutput = '/workspace/%(title)s.%(ext)s';

// Splitting enabled: one chapter output is appended, the default one is kept.
$args = configureChapterOutput(makeYtdl(['split-chapters' => '']), $defaultOutput);
$chapters = chapterValues($args);
verify(count($chapters) === 1, 'Enabled splitting must add exactly one chapter output');
verify($chapters[0] === 'chapter:/workspace/' . $template,
    'Chapter output template or directory is wrong');
$outputs = outputValues($args);
verify(count($outputs) === 2 && $outputs[0] === $defaultOutput,
    'Default output must be preserved when chapter output is added');

// Disabled only: no chapter output.
$args = configureChapterOutput(makeYtdl(['no-split-chapters' => '']), $defaultOutput);
verify(chapterValues($args) === [], 'Disabled splitting must not add a chapter output');
verify(outputValues($args) === [$defaultOutput], 'Disabled splitting must keep only the default output');

// Last occurrence wins: --no-split-chapters after --split-chapters disables it.
$args = configureChapterOutput(
    makeYtdl(['split-chapters' => '', 'no-split-chapters' => '']),
    $defaultOutput
);
verify(chapterValues($args) === [], '--no-split-chapters last must disable chapter output');

// Last occurrence wins: --split-chapters after --no-split-chapters enables it.
$args = configureChapterOutput(
    makeYtdl(['no-split-chapters' => '', 'split-chapters' => '']),
    $defaultOutput
);
verify(count(chapterValues($args)) === 1,
    '--split-chapters last must enable chapter output');

// A music preset keeps the user's chapter splitting choice.
$yt = makeYtdl(['split-chapters' => '']);
$yt->applyDownloadPreset(DownloadPresets::PLAYLIST);
$args = configureChapterOutput($yt, $defaultOutput);
verify(count(chapterValues($args)) === 1,
    'Music preset must keep chapter output for the exposed split-chapters option');

echo "yt-dlp chapter splitting output regressions passed.\n";
