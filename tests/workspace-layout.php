<?php

declare(strict_types=1);

require __DIR__ . '/../lib/Files/WorkspaceLayout.php';

use OCA\NCDownloader\Files\WorkspaceLayout;

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function removeTree(string $path): void
{
    if (!file_exists($path)) {
        return;
    }
    if (is_dir($path) && !is_link($path)) {
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            removeTree($path . '/' . $entry);
        }
        @rmdir($path);
        return;
    }
    @unlink($path);
}

function makeWorkspace(string $base, string $name): string
{
    $dir = $base . '/' . $name;
    if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not create test workspace: ' . $dir);
    }
    return $dir;
}

function writeFixture(string $path, string $contents = 'fixture'): void
{
    $directory = dirname($path);
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Could not create fixture directory: ' . $directory);
    }
    file_put_contents($path, $contents);
}

function relativeFiles(string $root): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $files[] = ltrim(substr($file->getPathname(), strlen(rtrim($root, '/'))), '/');
    }
    sort($files);
    return $files;
}

$base = sys_get_temp_dir() . '/mediafetch-workspace-layout-' . bin2hex(random_bytes(6));

try {
    $layout = new WorkspaceLayout();

    $organize = makeWorkspace($base, 'organize');
    writeFixture($organize . '/root.mp3');
    writeFixture($organize . '/root.mp4');
    writeFixture($organize . '/nested/album/song.m4a');
    writeFixture($organize . '/nested/movie.mkv');
    writeFixture($organize . '/subtitles/movie.vtt');
    writeFixture($organize . '/subtitles/movie.srt');
    writeFixture($organize . '/subtitles/movie.ass');
    writeFixture($organize . '/.cache/secret.mp3');
    writeFixture($organize . '/notes.txt');

    $layout->organizeBothMedia($organize, 'Audio', 'Video');

    verify(is_file($organize . '/Audio/root.mp3'), 'Root audio was not moved into Audio');
    verify(is_file($organize . '/Audio/nested/album/song.m4a'), 'Nested audio path was not preserved');
    verify(is_file($organize . '/Video/root.mp4'), 'Root video was not moved into Video');
    verify(is_file($organize . '/Video/nested/movie.mkv'), 'Nested video path was not preserved');
    verify(is_file($organize . '/Video/subtitles/movie.vtt'), 'VTT subtitle was not moved into Video');
    verify(is_file($organize . '/Video/subtitles/movie.srt'), 'SRT subtitle was not moved into Video');
    verify(is_file($organize . '/Video/subtitles/movie.ass'), 'ASS subtitle was not moved into Video');
    verify(is_file($organize . '/.cache/secret.mp3'), '.cache audio must not be moved');
    verify(is_file($organize . '/notes.txt'), 'Unknown extension must not be moved');
    verify(!is_file($organize . '/root.mp3') && !is_file($organize . '/root.mp4'),
        'Root media must not remain after organizing');

    $firstPass = relativeFiles($organize);
    $layout->organizeBothMedia($organize, 'Audio', 'Video');
    verify(relativeFiles($organize) === $firstPass, 'organizeBothMedia must be idempotent');

    $streams = makeWorkspace($base, 'intermediate');
    writeFixture($streams . '/clip.f137.mp4');
    writeFixture($streams . '/clip.f251.webm');
    writeFixture($streams . '/clip.mp4');
    writeFixture($streams . '/song.m4a');
    writeFixture($streams . '/nested/part.f140.m4a');

    $layout->removeIntermediateStreams($streams);

    verify(!is_file($streams . '/clip.f137.mp4'), 'Intermediate f137 stream must be deleted');
    verify(!is_file($streams . '/clip.f251.webm'), 'Intermediate f251 stream must be deleted');
    verify(!is_file($streams . '/nested/part.f140.m4a'), 'Nested intermediate stream must be deleted');
    verify(is_file($streams . '/clip.mp4'), 'Normal video must be kept');
    verify(is_file($streams . '/song.m4a'), 'Normal audio must be kept');

    $rootMedia = makeWorkspace($base, 'root-media');
    writeFixture($rootMedia . '/root.mp4');
    writeFixture($rootMedia . '/notes.txt');
    writeFixture($rootMedia . '/nested/clip.mp4');

    verify($layout->hasNonRootMedia($rootMedia), 'Nested media must be detected');
    $layout->removeWorkspaceRootMedia($rootMedia);
    verify(!is_file($rootMedia . '/root.mp4'), 'Root media must be removed when nested media exists');
    verify(is_file($rootMedia . '/nested/clip.mp4'), 'Nested media must be kept');
    verify(is_file($rootMedia . '/notes.txt'), 'Root non-media file must be ignored');

    $rootOnly = makeWorkspace($base, 'root-only');
    writeFixture($rootOnly . '/root.mp4');
    writeFixture($rootOnly . '/root.mp3');

    verify(!$layout->hasNonRootMedia($rootOnly), 'Workspace with only root media must not report nested media');
    if ($layout->hasNonRootMedia($rootOnly)) {
        $layout->removeWorkspaceRootMedia($rootOnly);
    }
    verify(is_file($rootOnly . '/root.mp4'), 'Root media must be kept when no nested media exists');
    verify(is_file($rootOnly . '/root.mp3'), 'Root audio must be kept when no nested media exists');

    $fullAudio = makeWorkspace($base, 'full-audio');
    writeFixture($fullAudio . '/Album.mp4');
    writeFixture($fullAudio . '/Album.m4a');
    writeFixture($fullAudio . '/Album/001 - Intro.mp3');

    $layout->removeFullAudioForSplitChapters($fullAudio);
    verify(!is_file($fullAudio . '/Album.m4a'), 'Matching root full audio must be removed for split chapters');
    verify(is_file($fullAudio . '/Album.mp4'), 'Video must be kept');
    verify(is_file($fullAudio . '/Album/001 - Intro.mp3'), 'Chapter audio must be kept');

    $noChapters = makeWorkspace($base, 'no-chapters');
    writeFixture($noChapters . '/Video.mp4');
    writeFixture($noChapters . '/Video.mp3');

    $layout->removeFullAudioForSplitChapters($noChapters);
    verify(is_file($noChapters . '/Video.mp3'), 'Root audio must be kept when no chapter audio exists');
    verify(is_file($noChapters . '/Video.mp4'), 'Video must be kept when no chapter audio exists');

    $unmatched = makeWorkspace($base, 'unmatched');
    writeFixture($unmatched . '/Video.mp4');
    writeFixture($unmatched . '/Unmatched.mp3');
    writeFixture($unmatched . '/Video/001 - Intro.mp3');

    $layout->removeFullAudioForSplitChapters($unmatched);
    verify(is_file($unmatched . '/Unmatched.mp3'), 'Unmatched root audio must be kept');
    verify(is_file($unmatched . '/Video/001 - Intro.mp3'), 'Chapter audio must be kept for unmatched root audio case');

    $combined = makeWorkspace($base, 'combined');
    writeFixture($combined . '/Title.mp4');
    writeFixture($combined . '/Title.mp3');
    writeFixture($combined . '/Title/001 - Intro.mp3');
    writeFixture($combined . '/Title.f137.mp4');
    writeFixture($combined . '/Title.f251.webm');

    $layout->removeIntermediateStreams($combined);
    $layout->removeFullAudioForSplitChapters($combined);
    $layout->organizeBothMedia($combined, 'Audio', 'Video');

    verify(is_file($combined . '/Video/Title.mp4'), 'Combined workspace video must be organized');
    verify(is_file($combined . '/Audio/Title/001 - Intro.mp3'), 'Combined workspace chapter audio must be organized');
    verify(!is_file($combined . '/Title.mp3'), 'Combined workspace full audio must be removed');
    verify(!is_file($combined . '/Title.f137.mp4') && !is_file($combined . '/Title.f251.webm'),
        'Combined workspace intermediate streams must be removed');

    echo "Workspace layout regressions passed.\n";
} finally {
    removeTree($base);
}
