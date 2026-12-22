<?php

declare(strict_types=1);

require __DIR__ . '/../lib/Ytdl/DownloadPresets.php';
require __DIR__ . '/../lib/Ytdl/ChapterMetadata.php';
require __DIR__ . '/../lib/Ytdl/Ytdl.php';

use OCA\NCDownloader\Ytdl\ChapterMetadata;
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

// Chapter metadata is parsed from yt-dlp's split log lines.
$parsed = ChapterMetadata::parseDestinationLine('[SplitChapters] Chapter 003; Destination: /workspace/Album/003 - Third.mp3');
verify($parsed !== null && $parsed['number'] === 3 && $parsed['path'] === '/workspace/Album/003 - Third.mp3',
    'Prefixed chapter destination line was not parsed');
$bare = ChapterMetadata::parseDestinationLine('Chapter 001; Destination: /workspace/Album/001 - First.mp3');
verify($bare !== null && $bare['number'] === 1 && $bare['path'] === '/workspace/Album/001 - First.mp3',
    'Bare chapter destination line was not parsed');
verify(ChapterMetadata::parseDestinationLine('[SplitChapters] Chapter 003; Destination: ') === null,
    'Empty chapter destination must be rejected');
verify(ChapterMetadata::parseDestinationLine('[download] 50% of 1MiB') === null,
    'Non-chapter output must not be parsed as a chapter destination');

$tags = ChapterMetadata::tags("  Third\nChapter  ", 3);
verify($tags['title'] === 'Third Chapter', 'Chapter title must be normalized');
verify($tags['track'] === '3', 'Chapter number must become the track number');
$emptyTags = ChapterMetadata::tags('', 4);
verify($emptyTags['title'] === 'Chapter 4', 'Empty chapter title must fall back to chapter number');
verify($emptyTags['track'] === '4', 'Track number must be preserved');

$args = ChapterMetadata::buildArgs('/usr/bin/ffmpeg', '/tmp/in.mp3', '/tmp/out.mp3', 'Third', 3);
verify(in_array('-metadata', $args, true), 'Metadata arguments must be present');
verify(in_array('title=Third', $args, true), 'Chapter title metadata argument is missing');
verify(in_array('track=3', $args, true), 'Chapter track metadata argument is missing');
verify(in_array('-map_metadata', $args, true) && in_array('-map_chapters', $args, true),
    'Retagging must preserve existing metadata and chapters');
verify(end($args) === '/tmp/out.mp3', 'Retag output must be the last argument');

$probe = ChapterMetadata::chaptersFromProbe([
    'chapters' => [
        ['tags' => ['title' => 'First']],
        ['tags' => ['title' => '  Second  ']],
        ['title' => 'Third'],
    ],
]);
verify(array_column($probe, 'title') === ['First', 'Second', 'Third'],
    'Chapter titles were not extracted from ffprobe output');
verify(ChapterMetadata::fallbackTitle('/tmp/Album/007 - Song Name.mp3', 7) === 'Song Name',
    'Fallback chapter title must drop the numeric prefix');

// Chapter title selection uses the parent/source chapter list by number.
verify(ChapterMetadata::titleFor($probe, 2, '/tmp/Album/007 - Song Name.mp3') === 'Second',
    'titleFor must select the chapter title at number - 1');
verify(ChapterMetadata::titleFor([['title' => 'First'], ['title' => '   ']], 2, '/tmp/Album/007 - Song Name.mp3') === 'Song Name',
    'titleFor must fall back when the chapter title is empty');
verify(ChapterMetadata::titleFor($probe, 4, '/tmp/Album/007 - Song Name.mp3') === 'Song Name',
    'titleFor must fall back when the chapter number is missing');
verify(ChapterMetadata::titleFor([], 1, '/tmp/Album/Chapter.mp3') === 'Chapter',
    'titleFor must fall back from the filename when no chapters exist');

// Chapter metadata uses the parent/source chapter list written by yt-dlp.
$yt = makeYtdl(['split-chapters' => '']);
$yt->setChapterMetadata(true);
$method = new ReflectionMethod(Ytdl::class, 'configureChapterMetadataLog');
$method->invoke($yt);
$args = argsOf($yt);
$i = array_search('--print-to-file', $args, true);
verify($i !== false && ($args[$i + 1] ?? '') === 'after_move:%(chapters)j'
    && str_ends_with((string) ($args[$i + 2] ?? ''), '.mediafetch-chapter-metadata'),
    'Chapter metadata log must request the parent chapter list');

$disabled = makeYtdl(['split-chapters' => '']);
$disabled->setChapterMetadata(false);
$method->invoke($disabled);
verify(!in_array('--print-to-file', argsOf($disabled), true),
    'Disabled chapter metadata must not request a chapter metadata log');

// Ytdl collects chapter destinations across chunked stdout buffers.
$yt = makeYtdl(['split-chapters' => '']);
$yt->setChapterMetadata(true);
$yt->helper = new class {
    public function run($buffer, $extra): void
    {
    }
};
$yt->onOutput("[SplitChapters] Chapter 001; Destination: /workspace/A - 001.mp3\r\n[SplitChapters] Chapter 002; Dest", []);
$yt->onOutput("ination: /workspace/A - 002.mp3\n", []);
$prop = new ReflectionProperty(Ytdl::class, 'chapterDestinations');
$destinations = $prop->getValue($yt);
verify($destinations === [
    ['path' => '/workspace/A - 001.mp3', 'number' => 1],
    ['path' => '/workspace/A - 002.mp3', 'number' => 2],
], 'Chapter destinations must be collected in order from chunked yt-dlp output');

echo "yt-dlp chapter splitting output regressions passed.\n";
