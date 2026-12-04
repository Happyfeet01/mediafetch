<?php

declare(strict_types=1);

require __DIR__ . '/../lib/Ytdl/DownloadProfiles.php';
require __DIR__ . '/../lib/Ytdl/ExistingMedia.php';

use OCA\NCDownloader\Ytdl\DownloadProfiles;
use OCA\NCDownloader\Ytdl\ExistingMedia;

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function profile(string $id, array $overrides = []): array
{
    $defaults = DownloadProfiles::defaults();
    verify(isset($defaults[$id]), 'Missing profile: ' . $id);
    $applied = DownloadProfiles::apply([], ['id' => $id] + $defaults[$id], $overrides);
    return $applied['profile'];
}

function extensionOf(string $relative): string
{
    return strtolower(pathinfo($relative, PATHINFO_EXTENSION));
}

$localPath = '/tmp/Sample Source.mkv';
$probe = [
    'format' => [
        'tags' => [
            'title' => 'Sample Album',
            'artist' => 'Sample Artist',
            'album' => 'Sample Album',
            'date' => '2024-05-01',
        ],
    ],
    'streams' => [
        ['codec_type' => 'video', 'width' => 1920, 'height' => 1080],
        ['codec_type' => 'audio'],
    ],
    'chapters' => [
        ['start_time' => '0.000000', 'end_time' => '30.000000', 'tags' => ['title' => 'First']],
        ['start_time' => '30.000000', 'end_time' => '75.500000', 'tags' => ['title' => 'Second']],
    ],
];
$noChaptersProbe = $probe;
unset($noChaptersProbe['chapters']);

$video = ExistingMedia::planOutputs($localPath, $probe, profile('education', ['split_chapters' => false]));
verify(count($video) === 1, 'Video mode must plan exactly one job');
verify($video[0]['kind'] === 'video', 'Video mode must plan a video job');
verify($video[0]['relative'] === 'Sample Album.mkv', 'Video job must use the output template and source extension');
verify($video[0]['start'] === null && $video[0]['duration'] === null, 'Video job must be a whole-file job');

$splitAudio = ExistingMedia::planOutputs($localPath, $probe, profile('music'));
verify(count($splitAudio) === 2, 'Split audio mode must plan one job per chapter');
foreach ($splitAudio as $job) {
    verify($job['kind'] === 'audio', 'Split audio jobs must be audio jobs');
    verify(extensionOf($job['relative']) === 'mp3', 'Split audio jobs must use the chosen audio extension');
    verify(str_starts_with($job['relative'], 'Sample Album/'), 'Split audio jobs must use the chapter subfolder');
    verify($job['start'] !== null && $job['duration'] !== null, 'Chapter jobs must carry start and duration');
}
verify(str_contains($splitAudio[0]['relative'], '001 - First'), 'First chapter name was not rendered');
verify(str_contains($splitAudio[1]['relative'], '002 - Second'), 'Second chapter name was not rendered');

$wholeAudio = ExistingMedia::planOutputs(
    $localPath,
    $noChaptersProbe,
    profile('music', ['audio_format' => 'opus', 'output_template' => '%(title)s.%(ext)s'])
);
verify(count($wholeAudio) === 1, 'Audio mode without chapters must plan exactly one job');
verify($wholeAudio[0]['kind'] === 'audio', 'Whole-file audio job must be an audio job');
verify($wholeAudio[0]['relative'] === 'Sample Album.opus', 'Whole-file audio job must use the chosen audio extension');

$bothSeparate = ExistingMedia::planOutputs(
    $localPath,
    $probe,
    profile('music', [
        'media' => 'both',
        'media_layout' => 'separate',
        'audio_subfolder' => 'Audio',
        'video_subfolder' => 'Video',
        'output_template' => '%(title)s.%(ext)s',
    ])
);
$videoJobs = array_values(array_filter($bothSeparate, static fn(array $job): bool => $job['kind'] === 'video'));
$audioJobs = array_values(array_filter($bothSeparate, static fn(array $job): bool => $job['kind'] === 'audio'));
verify(count($videoJobs) === 1, 'Both mode must plan exactly one video job');
verify(count($bothSeparate) === 3, 'Both mode with chapters must not plan an extra full audio job');
verify(count($audioJobs) === 2, 'Both mode must plan one audio job per chapter');
verify($videoJobs[0]['relative'] === 'Sample Album.mkv', 'Both mode video job must use the output template');
foreach ($audioJobs as $job) {
    verify(str_starts_with($job['relative'], 'Sample Album/'), 'Both mode chapter audio must use the chapter subfolder');
    verify(extensionOf($job['relative']) === 'mp3', 'Both mode chapter audio must use MP3');
}
foreach ($bothSeparate as $job) {
    verify($job['relative'] !== 'Sample Album.mp3', 'Both mode must not plan a full audio file when chapters exist');
}

$bothTogether = ExistingMedia::planOutputs(
    $localPath,
    $noChaptersProbe,
    profile('music', [
        'media' => 'both',
        'media_layout' => 'together',
        'output_template' => '%(title)s.%(ext)s',
    ])
);
verify(count($bothTogether) === 2, 'Together both mode must plan one video and one audio job');
verify($bothTogether[0]['kind'] === 'video', 'Together both mode must include a video job');
verify($bothTogether[1]['kind'] === 'audio', 'Together both mode must include an audio job');
verify(extensionOf($bothTogether[0]['relative']) === 'mkv', 'Together video job must use the source extension');
verify(extensionOf($bothTogether[1]['relative']) === 'mp3', 'Together audio job must use the audio extension');
verify(pathinfo($bothTogether[0]['relative'], PATHINFO_FILENAME) === pathinfo($bothTogether[1]['relative'], PATHINFO_FILENAME),
    'Together jobs must share the output template name');
verify(extensionOf($bothTogether[0]['relative']) !== extensionOf($bothTogether[1]['relative']),
    'Together jobs must not collide on the same extension');

$invalidFormat = ExistingMedia::planOutputs($localPath, $noChaptersProbe, [
    'media' => 'audio',
    'audio_format' => 'wav',
    'split_chapters' => false,
    'output_template' => '%(title)s.%(ext)s',
]);
verify(count($invalidFormat) === 1, 'Invalid audio format must still plan one audio job');
verify(extensionOf($invalidFormat[0]['relative']) === 'mp3', 'Invalid audio format must fall back to MP3');

echo "Existing media planning regressions passed.\n";
