<?php

declare(strict_types=1);

require __DIR__ . '/../lib/Ytdl/DownloadProfiles.php';

use OCA\NCDownloader\Ytdl\DownloadProfiles;

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function profile(string $id): array
{
    $defaults = DownloadProfiles::defaults();
    verify(isset($defaults[$id]), 'Missing profile: ' . $id);
    return ['id' => $id] + $defaults[$id];
}

$defaults = DownloadProfiles::defaults();
verify(array_keys($defaults) === [
    'music', 'movie', 'education', 'language', 'entertainment',
], 'Unexpected built-in profile set');

$music = DownloadProfiles::apply([], profile('music'));
verify($music['media'] === 'audio', 'Music must be an audio profile');
verify($music['split_chapters'] === true, 'Music must split chapters by default');
verify($music['keep_original'] === false, 'Music must not keep the unsplit original by default');
verify($music['subfolder'] === '%(title).80s', 'Music chapters must use a per-video subfolder');
verify($music['settings']['extract-audio'] === '', 'Music must extract audio');
verify($music['settings']['audio-format'] === 'mp3', 'Music must use MP3');
verify($music['settings']['split-chapters'] === '', 'Music must enable chapter splitting');
verify(!isset($music['settings']['keep-video']), 'Music must not keep intermediate video streams');
verify($music['settings']['output'] === $defaults['music']['output_template'], 'Music output template changed');

$movie = DownloadProfiles::apply([], profile('movie'));
verify($movie['media'] === 'video', 'Movie must be a video profile');
verify($movie['split_chapters'] === false, 'Movie must not split chapters by default');
verify(isset($movie['settings']['format']), 'Movie must set a video format expression');
verify($movie['settings']['merge-output-format'] === 'mp4', 'Movie must merge to MP4');
verify(!isset($movie['settings']['split-chapters']), 'Movie must not enable chapter splitting');

$language = DownloadProfiles::apply([], profile('language'));
verify($language['media'] === 'video', 'Language must default to video');
verify($language['split_chapters'] === true, 'Language must split chapters by default');
verify($language['keep_original'] === true, 'Language must keep the unsplit original by default');
verify(isset($language['settings']['write-subs']), 'Language must write subtitles');
verify(isset($language['settings']['embed-subs']), 'Language must embed subtitles');
verify($language['settings']['sub-langs'] === 'en', 'Language must default to English subtitles');

$audioLanguage = DownloadProfiles::apply([], profile('language'), [
    'media' => 'audio',
    'subtitles' => 'download',
]);
verify($audioLanguage['media'] === 'audio', 'Language media override must select audio');
verify(isset($audioLanguage['settings']['write-subs']), 'Language audio must write sidecar subtitles');
verify(!isset($audioLanguage['settings']['embed-subs']), 'Language audio must not embed subtitles');
verify($audioLanguage['split_chapters'] === true, 'Language audio must split chapters');

$migratedVideo = DownloadProfiles::migrateStored([
    'language_video' => ['media' => 'video', 'label' => 'Language (video)', 'subtitle_languages' => 'en'],
]);
verify(isset($migratedVideo['language']), 'language_video must migrate to language');
verify($migratedVideo['language']['media'] === 'video', 'language_video migration must stay video');
verify(!isset($migratedVideo['language']['label']), 'Legacy default language label must be dropped');
verify(!array_key_exists('language_video', $migratedVideo), 'language_video must be removed after migration');
verify(!array_key_exists('language_audio', $migratedVideo), 'language_audio must not appear after migration');

$migratedAudio = DownloadProfiles::migrateStored([
    'language_audio' => ['media' => 'video', 'subtitle_languages' => 'en'],
]);
verify(isset($migratedAudio['language']), 'language_audio must migrate to language');
verify($migratedAudio['language']['media'] === 'audio', 'language_audio migration must select audio');
verify(!array_key_exists('language_audio', $migratedAudio), 'language_audio must be removed after migration');

$migratedBoth = DownloadProfiles::migrateStored([
    'language_video' => ['media' => 'video'],
    'language_audio' => ['media' => 'audio'],
]);
verify($migratedBoth['language']['media'] === 'video', 'language_video must win when both legacy profiles exist');
verify(!array_key_exists('language_video', $migratedBoth), 'language_video must be removed when both exist');
verify(!array_key_exists('language_audio', $migratedBoth), 'language_audio must be removed when both exist');

$migratedExisting = DownloadProfiles::migrateStored([
    'language' => ['media' => 'audio', 'label' => 'My language'],
    'language_video' => ['media' => 'video'],
    'language_audio' => ['media' => 'audio'],
]);
verify($migratedExisting['language']['label'] === 'My language', 'Existing language profile must be preserved');
verify($migratedExisting['language']['media'] === 'audio', 'Existing language profile media must be preserved');
verify(!array_key_exists('language_video', $migratedExisting), 'Legacy language_video must be removed with an existing language profile');
verify(!array_key_exists('language_audio', $migratedExisting), 'Legacy language_audio must be removed with an existing language profile');

$keep = DownloadProfiles::apply([], profile('music'), ['keep_original' => true]);
verify($keep['keep_original'] === true, 'keep_original override was lost');
verify(!isset($keep['settings']['keep-video']), 'Audio keep_original must not retain intermediate video streams');

$overridden = DownloadProfiles::apply([], profile('education'), [
    'video_quality' => '480',
    'keep_original' => false,
    'subtitle_languages' => 'en',
]);
verify($overridden['settings']['format'] === 'bv*[height<=480]+ba/b[height<=480]', 'Quality override was not applied');
verify($overridden['keep_original'] === false, 'Video keep_original override was lost');
verify($overridden['settings']['sub-langs'] === 'en', 'Subtitle language override was not applied');

$custom = profile('music');
$custom['id'] = 'custom-test';
$custom['label'] = 'Custom profile';
$custom['target'] = '/Custom';
$custom['keep_original'] = true;
$customApplied = DownloadProfiles::apply([], $custom);
verify($customApplied['profile']['id'] === 'custom-test', 'Custom profile id was lost');
verify($customApplied['profile']['label'] === 'Custom profile', 'Custom profile label was lost');
verify($customApplied['target'] === '/Custom', 'Custom profile target was lost');
verify($customApplied['keep_original'] === true, 'Custom profile keep_original was lost');

$both = profile('music');
$both['media'] = 'both';
$both['media_layout'] = 'separate';
$both['audio_subfolder'] = 'Audio';
$both['video_subfolder'] = 'Video';
$bothApplied = DownloadProfiles::apply([], $both);
verify($bothApplied['media'] === 'both', 'Both-media profile was lost');
verify($bothApplied['keep_original'] === true, 'Both-media must keep the video');
verify($bothApplied['media_layout'] === 'separate', 'Both-media layout was lost');
verify($bothApplied['audio_subfolder'] === 'Audio', 'Audio subfolder was lost');
verify($bothApplied['video_subfolder'] === 'Video', 'Video subfolder was lost');
verify(isset($bothApplied['settings']['extract-audio']), 'Both-media must extract audio');
verify(isset($bothApplied['settings']['keep-video']), 'Both-media must keep the merged video');
verify(isset($bothApplied['settings']['format']), 'Both-media must set a video format');
verify($bothApplied['settings']['audio-format'] === 'mp3', 'Both-media audio format was lost');

verify(DownloadProfiles::normalizeTarget('/A//B/') === '/A/B', 'Target normalization failed');
foreach (['/../etc', '/A/./B', 'relative', '/A\\..\\B', '/A' . "\0" . 'B'] as $bad) {
    verify(DownloadProfiles::normalizeTarget($bad) === null, 'Invalid target accepted: ' . $bad);
}

$invalidTemplate = profile('movie');
$invalidTemplate['output_template'] = '../bad/%(title)s.%(ext)s';
$invalidApplied = DownloadProfiles::apply([], $invalidTemplate);
verify($invalidApplied['settings']['output'] === $defaults['movie']['output_template'],
    'Invalid output template must fall back to the profile default');

// Shell metacharacters are passed as one yt-dlp argument (no shell), and must
// never execute through profile validation.
$markers = [];
foreach ([
    '; touch mf_pwn1.%(ext)s',
    '$(touch mf_pwn2).%(ext)s',
    '`touch mf_pwn3`.%(ext)s',
    '| touch mf_pwn4.%(ext)s',
    '&& touch mf_pwn5.%(ext)s',
] as $index => $payload) {
    $marker = getcwd() . DIRECTORY_SEPARATOR . 'mf_pwn' . ($index + 1);
    $markers[] = $marker;
    $candidate = profile('movie');
    $candidate['output_template'] = $payload;
    $applied = DownloadProfiles::apply([], $candidate);
    verify($applied['settings']['output'] === $payload,
        'Shell metacharacters must be passed literally, not rewritten: ' . $payload);
    verify(!file_exists($marker), 'Output template executed a shell command: ' . $payload);
}
foreach ($markers as $marker) {
    @unlink($marker);
}

foreach (['../bad/%(ext)s', '/abs/%(ext)s', 'a\\b.%(ext)s', "a\0b.%(ext)s", 'a/%(ext)s', 'a..%(ext)s'] as $bad) {
    $candidate = profile('movie');
    $candidate['output_template'] = $bad;
    $applied = DownloadProfiles::apply([], $candidate);
    verify($applied['settings']['output'] === $defaults['movie']['output_template'],
        'Path-like output template must fall back: ' . $bad);
}

echo "yt-dlp download profiles passed.\n";
