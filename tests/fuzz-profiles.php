<?php

declare(strict_types=1);

require __DIR__ . '/../lib/Ytdl/DownloadPresets.php';
require __DIR__ . '/../lib/Ytdl/DownloadProfiles.php';
require __DIR__ . '/../lib/Ytdl/Ytdl.php';

use OCA\NCDownloader\Ytdl\DownloadProfiles;
use OCA\NCDownloader\Ytdl\Ytdl;

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function movieProfile(): array
{
    $defaults = DownloadProfiles::defaults();
    return ['id' => 'movie'] + $defaults['movie'];
}

function applyField(string $field, string $value): array
{
    $profile = movieProfile();
    $profile[$field] = $value;
    return DownloadProfiles::apply([], $profile);
}

function randomString(array $alphabet, int $length): string
{
    $value = '';
    for ($i = 0; $i < $length; $i++) {
        $value .= $alphabet[mt_rand(0, count($alphabet) - 1)];
    }
    return $value;
}

$marker = getcwd() . DIRECTORY_SEPARATOR . 'mf_fuzz_marker';
@unlink($marker);

$defaults = DownloadProfiles::defaults();
$defaultOutput = $defaults['movie']['output_template'];
$defaultChapter = $defaults['movie']['chapter_template'];

// Exhaustive short grammar: every string of length 1-3 from these tokens.
$tokens = [';', '&', '|', '$', '`', '"', "'", '\\', "\n", '%', '.', '/'];
$corpus = [];
for ($a = 0; $a < count($tokens); $a++) {
    $corpus[] = $tokens[$a];
    for ($b = 0; $b < count($tokens); $b++) {
        $corpus[] = $tokens[$a] . $tokens[$b];
        for ($c = 0; $c < count($tokens); $c++) {
            $corpus[] = $tokens[$a] . $tokens[$b] . $tokens[$c];
        }
    }
}

$checked = 0;
foreach ($corpus as $payload) {
    // Whole-file template: accepted only if it keeps %(ext)s and has no path.
    $template = '%(title)s' . $payload . '.%(ext)s';
    $applied = applyField('output_template', $template);
    $output = $applied['settings']['output'];
    if ($output === $template) {
        verify(!str_contains($output, "\0"), 'Accepted output template contains NUL');
        verify(!str_contains($output, '..') && !str_contains($output, '/') && !str_contains($output, '\\'),
            'Accepted output template contains a path separator');
    } else {
        verify($output === $defaultOutput, 'Rejected output template did not fall back to the default');
    }

    // Chapter template uses the same validation.
    $chapter = '%(section_number)03d' . $payload . '.%(ext)s';
    $applied = applyField('chapter_template', $chapter);
    $acceptedChapter = $applied['chapter_template'];
    if ($acceptedChapter !== $chapter) {
        verify($acceptedChapter === $defaultChapter, 'Rejected chapter template did not fall back to the default');
    }

    // Subfolders must never retain separators, traversal, or NUL.
    foreach (['subfolder', 'audio_subfolder', 'video_subfolder'] as $field) {
        $applied = applyField($field, $payload);
        $value = (string) $applied['profile'][$field];
        verify(!str_contains($value, "\0"), $field . ' retained NUL');
        verify(!str_contains($value, '..'), $field . ' retained traversal');
        verify(!str_contains($value, '/') && !str_contains($value, '\\'), $field . ' retained a path separator');
    }

    // Metadata is passed as a value, but must never contain NUL.
    foreach (['parse_metadata', 'replace_metadata'] as $field) {
        $applied = applyField($field, $payload);
        $setting = $field === 'parse_metadata' ? 'parse-metadata' : 'replace-in-metadata';
        $value = $applied['settings'][$setting] ?? null;
        if ($value !== null) {
            verify(!str_contains((string) $value, "\0"), $setting . ' retained NUL');
            verify($value === trim($payload), $setting . ' changed a value beyond trimming');
        }
    }

    // Target normalization must never accept traversal, backslashes, or NUL.
    $target = DownloadProfiles::normalizeTarget($payload);
    if ($target !== null) {
        verify(str_starts_with($target, '/'), 'Accepted target is not absolute');
        $segments = preg_split('#[/\\\\]+#', $target) ?: [];
        verify(!str_contains($target, '\\') && !str_contains($target, "\0"),
            'Accepted target contains a backslash or NUL');
        verify(!in_array('..', $segments, true) && !in_array('.', $segments, true),
            'Accepted target contains a traversal segment');
    }

    $checked++;
}

// Random fuzzing over every editable profile field with a wider alphabet.
$alphabet = array_merge($tokens, ["\r", "\t", chr(0), chr(27), ' ', '(', ')', '{', '}', '[', ']', '<', '>', '*', '?', ':', '=', '+', ',', '!', '#', '~', 'ü', '日']);
$fields = [
    'label', 'target', 'media', 'media_layout', 'audio_format', 'audio_quality',
    'video_quality', 'video_format', 'split_chapters', 'chapter_template', 'subfolder',
    'output_template', 'audio_subfolder', 'video_subfolder', 'playlist',
    'embed_metadata', 'embed_thumbnail', 'embed_chapters', 'subtitles',
    'subtitle_languages', 'keep_original', 'parse_metadata', 'replace_metadata',
];
mt_srand(20261204);
for ($i = 0; $i < 2500; $i++) {
    $length = mt_rand(0, 120);
    $payload = randomString($alphabet, $length);
    foreach ($fields as $field) {
        $applied = applyField($field, $payload);
        verify(isset($applied['settings'], $applied['profile']), 'Apply failed for field ' . $field);
        verify(is_string($applied['settings']['output']), 'Output is not a string for field ' . $field);
        verify(!str_contains($applied['settings']['output'], "\0"), 'Output has NUL for field ' . $field);
    }
    $target = DownloadProfiles::normalizeTarget($payload);
    if ($target !== null) {
        $segments = preg_split('#[/\\\\]+#', $target) ?: [];
        verify(!str_contains($target, '\\') && !str_contains($target, "\0"),
            'Random target retained a backslash or NUL: ' . bin2hex($payload) . ' -> ' . bin2hex($target));
        verify(!in_array('..', $segments, true) && !in_array('.', $segments, true),
            'Random target accepted a traversal segment: ' . bin2hex($payload) . ' -> ' . bin2hex($target));
    }
    $checked++;
}
verify(!file_exists($marker), 'A profile value executed a shell command');

// Verify accepted values stay single argv elements in the yt-dlp option array.
$optionsProperty = new ReflectionProperty(Ytdl::class, 'options');
$templateProperty = new ReflectionProperty(Ytdl::class, 'outTpl');
$shellPayloads = [
    '; touch mf_fuzz_marker;',
    '$(touch mf_fuzz_marker)',
    '`touch mf_fuzz_marker`',
    '| touch mf_fuzz_marker',
    '&& touch mf_fuzz_marker',
    '$(id) %(title)s',
    "line1\nline2",
    "--exec touch mf_fuzz_marker",
    '%(title)s;touch mf_fuzz_marker.%(ext)s',
];
foreach ($shellPayloads as $payload) {
    $applied = applyField('parse_metadata', $payload);
    $expected = $applied['settings']['parse-metadata'] ?? null;
    if ($expected !== null) {
        $yt = new Ytdl([
            'binary' => '/no/such/file/yt-dlp',
            'downloadDir' => '/tmp/mediafetch-fuzz',
            'settings' => $applied['settings'],
        ]);
        $options = array_values(array_filter(
            $optionsProperty->getValue($yt),
            static fn($value): bool => is_string($value) && str_contains($value, $payload)
        ));
        verify(count($options) === 1, 'Metadata payload was split across arguments: ' . $payload);
        verify(!in_array('touch', $optionsProperty->getValue($yt), true),
            'Metadata payload leaked a separate argv element: ' . $payload);
    }

    $template = '%(title)s' . $payload . '.%(ext)s';
    $applied = applyField('output_template', $template);
    $yt = new Ytdl([
        'binary' => '/no/such/file/yt-dlp',
        'downloadDir' => '/tmp/mediafetch-fuzz',
        'settings' => $applied['settings'],
    ]);
    verify($templateProperty->getValue($yt) === $applied['settings']['output'],
        'Output template was not preserved as one value: ' . $payload);
}
verify(!file_exists($marker), 'A yt-dlp argument value executed a shell command');

echo "Profile/template/metadata fuzz passed: {$checked} deterministic cases, 2500 random cases.\n";
