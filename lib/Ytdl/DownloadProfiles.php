<?php

declare(strict_types=1);

namespace OCA\NCDownloader\Ytdl;

use OCP\IConfig;

/**
 * Built-in download profiles with per-user overrides stored in app config.
 *
 * Profiles only produce allowlisted yt-dlp options. The controller applies the
 * returned options to Ytdl and keeps the chapter template/subfolder separate.
 */
final class DownloadProfiles
{
    private const SETTING_KEY = 'ncd_download_profiles';
    private const DEFAULT_CHAPTER_TEMPLATE = '%(section_number)03d - %(section_title).96s.%(ext)s';
    private const VIDEO_QUALITIES = ['best', '2160', '1080', '720', '480'];
    private const VIDEO_FORMATS = ['mp4', 'mkv', 'webm'];
    private const AUDIO_FORMATS = ['mp3', 'm4a', 'opus', 'flac', 'best'];
    private const PLAYLIST_MODES = ['auto', 'yes', 'no'];
    private const SUBTITLE_MODES = ['none', 'download', 'embed'];
    private const RETIRED_PROFILE_IDS = ['language_video', 'language_audio'];
    private const LEGACY_LANGUAGE_LABELS = ['Language (video)', 'Language (audio)'];

    public static function defaults(): array
    {
        return [
            'music' => [
                'label' => 'Music',
                'target' => '/Music',
                'media' => 'audio',
                'audio_format' => 'mp3',
                'audio_quality' => '0',
                'video_quality' => 'best',
                'video_format' => 'mp4',
                'split_chapters' => true,
                'chapter_template' => self::DEFAULT_CHAPTER_TEMPLATE,
                'subfolder' => '%(title).80s',
                'output_template' => '%(artist,creator,uploader|Unknown Artist)s - %(title)s.%(ext)s',
                'playlist' => 'yes',
                'embed_metadata' => true,
                'embed_thumbnail' => true,
                'embed_chapters' => false,
                'subtitles' => 'none',
                'subtitle_languages' => '',
                'keep_original' => false,
            ],
            'movie' => [
                'label' => 'Movie',
                'target' => '/Movies',
                'media' => 'video',
                'audio_format' => 'mp3',
                'audio_quality' => '0',
                'video_quality' => '1080',
                'video_format' => 'mp4',
                'split_chapters' => false,
                'chapter_template' => self::DEFAULT_CHAPTER_TEMPLATE,
                'subfolder' => '',
                'output_template' => '%(title)s (%(release_year,upload_date>%Y)s).%(ext)s',
                'playlist' => 'no',
                'embed_metadata' => true,
                'embed_thumbnail' => true,
                'embed_chapters' => true,
                'subtitles' => 'none',
                'subtitle_languages' => '',
                'keep_original' => true,
            ],
            'education' => [
                'label' => 'Education',
                'target' => '/Education',
                'media' => 'video',
                'audio_format' => 'mp3',
                'audio_quality' => '0',
                'video_quality' => '1080',
                'video_format' => 'mp4',
                'split_chapters' => true,
                'chapter_template' => self::DEFAULT_CHAPTER_TEMPLATE,
                'subfolder' => '%(title).80s',
                'output_template' => '%(title)s.%(ext)s',
                'playlist' => 'no',
                'embed_metadata' => true,
                'embed_thumbnail' => true,
                'embed_chapters' => true,
                'subtitles' => 'download',
                'subtitle_languages' => '',
                'keep_original' => true,
            ],
            'language' => [
                'label' => 'Language',
                'target' => '/Languages',
                'media' => 'video',
                'audio_format' => 'mp3',
                'audio_quality' => '0',
                'video_quality' => '720',
                'video_format' => 'mp4',
                'split_chapters' => true,
                'chapter_template' => self::DEFAULT_CHAPTER_TEMPLATE,
                'subfolder' => '%(title).80s',
                'output_template' => '%(title)s.%(ext)s',
                'playlist' => 'no',
                'embed_metadata' => true,
                'embed_thumbnail' => true,
                'embed_chapters' => true,
                'subtitles' => 'embed',
                'subtitle_languages' => 'en',
                'keep_original' => true,
            ],
            'entertainment' => [
                'label' => 'Entertainment',
                'target' => '/Entertainment',
                'media' => 'video',
                'audio_format' => 'mp3',
                'audio_quality' => '0',
                'video_quality' => '1080',
                'video_format' => 'mp4',
                'split_chapters' => false,
                'chapter_template' => self::DEFAULT_CHAPTER_TEMPLATE,
                'subfolder' => '',
                'output_template' => '%(title)s.%(ext)s',
                'playlist' => 'yes',
                'embed_metadata' => true,
                'embed_thumbnail' => true,
                'embed_chapters' => true,
                'subtitles' => 'none',
                'subtitle_languages' => '',
                'keep_original' => true,
            ],
        ];
    }

    public static function ids(): array
    {
        return array_keys(self::defaults());
    }

    public static function all(string $uid, ?IConfig $config = null): array
    {
        $defaults = self::defaults();
        $stored = self::migrateStored(self::load($uid, $config));
        $profiles = [];
        $position = 10;

        foreach ($defaults as $id => $default) {
            $candidate = isset($stored[$id]) && is_array($stored[$id]) ? $stored[$id] : [];
            $profile = self::sanitize($candidate, $default, $id);
            $profile['id'] = $id;
            $profile['label'] = self::label($candidate['label'] ?? '', $default['label']);
            $profile['order'] = isset($candidate['order']) ? (int) $candidate['order'] : $position;
            $profile['hidden'] = (bool) ($candidate['hidden'] ?? false);
            $profiles[$id] = $profile;
            $position += 10;
        }

        foreach ($stored as $id => $candidate) {
            if (isset($defaults[$id]) || !is_array($candidate)
                || !preg_match('/^[a-z0-9][a-z0-9_-]{1,32}$/', (string) $id)) {
                continue;
            }
            $base = self::customBase();
            $profile = self::sanitize($candidate, $base, (string) $id);
            $profile['id'] = (string) $id;
            $profile['label'] = self::label($candidate['label'] ?? '', $base['label']);
            $profile['order'] = isset($candidate['order']) ? (int) $candidate['order'] : 1000;
            $profile['hidden'] = (bool) ($candidate['hidden'] ?? false);
            $profiles[$id] = $profile;
        }

        uasort($profiles, static function (array $a, array $b): int {
            return [$a['order'], $a['label'], $a['id']] <=> [$b['order'], $b['label'], $b['id']];
        });

        return $profiles;
    }

    /**
     * Merge the retired language_video/language_audio entries into the single
     * language profile. Legacy keys are always removed so they cannot surface
     * as custom profiles.
     */
    public static function migrateStored(array $stored): array
    {
        if (!isset($stored['language'])) {
            if (isset($stored['language_video']) && is_array($stored['language_video'])) {
                $stored['language'] = $stored['language_video'];
            } elseif (isset($stored['language_audio']) && is_array($stored['language_audio'])) {
                $stored['language'] = $stored['language_audio'];
                $stored['language']['media'] = 'audio';
            }
        }

        foreach (self::RETIRED_PROFILE_IDS as $retired) {
            unset($stored[$retired]);
        }

        if (isset($stored['language']['label'])
            && in_array((string) $stored['language']['label'], self::LEGACY_LANGUAGE_LABELS, true)) {
            unset($stored['language']['label']);
        }

        return $stored;
    }

    public static function get(string $uid, string $id, ?IConfig $config = null): ?array
    {
        $profiles = self::all($uid, $config);
        return $profiles[$id] ?? null;
    }

    /**
     * Merge and validate the submitted profiles. Unknown ids and invalid
     * values fall back to the server defaults; labels are never user input.
     */
    public static function save(string $uid, array $profiles, ?IConfig $config = null): array
    {
        $defaults = self::defaults();
        $candidates = [];

        foreach ($profiles as $profile) {
            if (!is_array($profile)) {
                continue;
            }
            $id = trim((string) ($profile['id'] ?? ''));
            if (!preg_match('/^[a-z0-9][a-z0-9_-]{1,32}$/', $id)) {
                continue;
            }
            $candidates[$id] = $profile;
        }

        // Retired ids are folded into the merged profile so they cannot
        // reappear as custom profiles.
        $candidates = self::migrateStored($candidates);

        $stored = [];
        foreach ($candidates as $id => $candidate) {
            $base = $defaults[$id] ?? self::customBase();
            $stored[$id] = self::sanitize($candidate, $base, (string) $id);
            $stored[$id]['label'] = self::label($candidate['label'] ?? '', $base['label']);
        }

        $config = $config ?? \OC::$server->get(IConfig::class);
        $config->setUserValue($uid, 'mediafetch', self::SETTING_KEY, json_encode($stored));

        return self::all($uid, $config);
    }

    /**
     * Turn a profile (and optional per-download overrides) into yt-dlp options.
     *
     * @return array{settings:array,chapter_template:string,subfolder:string,
     *               split_chapters:bool,keep_original:bool,media:string,target:string,profile:array}
     */
    public static function apply(array $saved, array $profile, array $overrides = []): array
    {
        $defaults = self::defaults();
        $id = trim((string) ($profile['id'] ?? ''));
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{1,32}$/', $id)) {
            throw new \InvalidArgumentException('Unknown download profile.');
        }
        $base = $defaults[$id] ?? self::customBase();

        $profile = self::sanitize(array_merge($profile, $overrides), $base, $id);
        $profile['id'] = $id;
        $profile['label'] = self::label($profile['label'] ?? '', $base['label']);

        foreach ([
            'extract-audio', 'audio-format', 'audio-quality', 'format',
            'merge-output-format', 'recode-video', 'remux-video', 'keep-video',
            'no-keep-video', 'yes-playlist', 'no-playlist', 'flat-playlist',
            'no-flat-playlist', 'output', 'split-chapters', 'no-split-chapters',
            'write-subs', 'no-write-subs', 'write-auto-subs', 'no-write-auto-subs',
            'embed-subs', 'no-embed-subs', 'sub-langs', 'embed-metadata',
            'no-embed-metadata', 'embed-thumbnail', 'no-embed-thumbnail',
            'embed-chapters', 'no-embed-chapters',
        ] as $key) {
            unset($saved[$key]);
        }

        if ($profile['media'] === 'audio') {
            $saved['extract-audio'] = '';
            $saved['audio-format'] = $profile['audio_format'];
            $saved['audio-quality'] = $profile['audio_quality'];
        } else {
            $height = $profile['video_quality'];
            $saved['format'] = $height === 'best'
                ? 'bv*+ba/b'
                : 'bv*[height<=' . $height . ']+ba/b[height<=' . $height . ']';
            $saved['merge-output-format'] = $profile['video_format'];
            if ($profile['media'] === 'both') {
                $saved['extract-audio'] = '';
                $saved['audio-format'] = $profile['audio_format'];
                $saved['audio-quality'] = $profile['audio_quality'];
                $saved['keep-video'] = '';
            }
        }

        if ($profile['playlist'] === 'yes') {
            $saved['yes-playlist'] = '';
        } elseif ($profile['playlist'] === 'no') {
            $saved['no-playlist'] = '';
        }

        if ($profile['embed_metadata']) {
            $saved['embed-metadata'] = '';
        }
        if ($profile['embed_thumbnail']) {
            $saved['embed-thumbnail'] = '';
        }
        if ($profile['embed_chapters']) {
            $saved['embed-chapters'] = '';
        }

        if ($profile['subtitles'] !== 'none') {
            $saved['write-subs'] = '';
            $saved['write-auto-subs'] = '';
            if ($profile['subtitles'] === 'embed') {
                $saved['embed-subs'] = '';
            }
            if ($profile['subtitle_languages'] !== '') {
                $saved['sub-langs'] = $profile['subtitle_languages'];
            }
        }

        if ($profile['split_chapters']) {
            $saved['split-chapters'] = '';
        }
        if (($profile['parse_metadata'] ?? '') !== '') {
            $saved['parse-metadata'] = $profile['parse_metadata'];
        }
        if (($profile['replace_metadata'] ?? '') !== '') {
            $saved['replace-in-metadata'] = $profile['replace_metadata'];
        }

        $saved['output'] = $profile['output_template'];

        return [
            'settings' => $saved,
            'chapter_template' => $profile['chapter_template'],
            'subfolder' => $profile['subfolder'],
            'split_chapters' => (bool) $profile['split_chapters'],
            'keep_original' => $profile['media'] === 'both' ? true : (bool) $profile['keep_original'],
            'media' => $profile['media'],
            'media_layout' => $profile['media_layout'] ?? 'together',
            'audio_subfolder' => $profile['audio_subfolder'] ?? 'Audio',
            'video_subfolder' => $profile['video_subfolder'] ?? 'Video',
            'target' => $profile['target'],
            'profile' => $profile,
        ];
    }

    private static function customBase(): array
    {
        $base = self::defaults()['entertainment'];
        $base['label'] = 'Custom profile';
        $base['target'] = '/Downloads';
        $base['order'] = 1000;
        $base['hidden'] = false;
        return $base;
    }

    private static function label(mixed $value, string $default): string
    {
        if (!is_string($value)) {
            return $default;
        }
        $value = trim($value);
        if ($value === '' || strlen($value) > 60 || str_contains($value, "\0")) {
            return $default;
        }
        return $value;
    }

    public static function normalizeTarget(mixed $target): ?string
    {
        if (!is_string($target)) {
            return null;
        }

        $target = trim($target);
        if ($target === '' || $target[0] !== '/' || str_contains($target, "\0")) {
            return null;
        }

        $parts = preg_split('#[/\\\\]+#', $target);
        if ($parts === false || in_array('..', $parts, true) || in_array('.', $parts, true)) {
            return null;
        }

        $target = str_replace('\\', '/', $target);
        $target = (string) preg_replace('#/+#', '/', $target);
        $target = rtrim($target, '/');

        return $target === '' ? '/' : $target;
    }

    private static function load(string $uid, ?IConfig $config): array
    {
        $config = $config ?? \OC::$server->get(IConfig::class);
        $raw = $config->getUserValue($uid, 'mediafetch', self::SETTING_KEY, '');
        if ($raw === '') {
            return [];
        }

        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    private static function sanitize(array $candidate, array $default, string $id): array
    {
        $profile = $default;

        if (isset($candidate['target'])) {
            $target = self::normalizeTarget($candidate['target']);
            if ($target !== null) {
                $profile['target'] = $target;
            }
        }
        if (isset($candidate['media']) && in_array($candidate['media'], ['audio', 'video', 'both'], true)) {
            $profile['media'] = $candidate['media'];
        }
        if (isset($candidate['audio_format']) && in_array($candidate['audio_format'], self::AUDIO_FORMATS, true)) {
            $profile['audio_format'] = $candidate['audio_format'];
        }
        if (isset($candidate['audio_quality'])) {
            $quality = (string) $candidate['audio_quality'];
            if ($quality === '' || preg_match('/^[0-9]$/', $quality)) {
                $profile['audio_quality'] = $quality;
            }
        }
        if (isset($candidate['video_quality']) && in_array((string) $candidate['video_quality'], self::VIDEO_QUALITIES, true)) {
            $profile['video_quality'] = (string) $candidate['video_quality'];
        }
        if (isset($candidate['video_format']) && in_array($candidate['video_format'], self::VIDEO_FORMATS, true)) {
            $profile['video_format'] = $candidate['video_format'];
        }
        if (array_key_exists('split_chapters', $candidate)) {
            $profile['split_chapters'] = (bool) $candidate['split_chapters'];
        }

        $profile['chapter_template'] = self::template($candidate['chapter_template'] ?? '', $default['chapter_template']);
        $profile['output_template'] = self::template($candidate['output_template'] ?? '', $default['output_template']);
        $profile['subfolder'] = array_key_exists('subfolder', $candidate)
            ? self::subfolder($candidate['subfolder'], '')
            : $default['subfolder'];

        if (isset($candidate['playlist']) && in_array($candidate['playlist'], self::PLAYLIST_MODES, true)) {
            $profile['playlist'] = $candidate['playlist'];
        }
        foreach (['embed_metadata', 'embed_thumbnail', 'embed_chapters', 'keep_original'] as $key) {
            if (array_key_exists($key, $candidate)) {
                $profile[$key] = (bool) $candidate[$key];
            }
        }
        if (isset($candidate['subtitles']) && in_array($candidate['subtitles'], self::SUBTITLE_MODES, true)) {
            $profile['subtitles'] = $candidate['subtitles'];
        }
        if ($profile['media'] === 'audio' && $profile['subtitles'] === 'embed') {
            // Subtitles cannot be embedded into an audio-only output.
            $profile['subtitles'] = 'download';
        }
        if (isset($candidate['subtitle_languages'])) {
            $languages = trim((string) $candidate['subtitle_languages']);
            if (strlen($languages) <= 100 && !str_contains($languages, "\0")) {
                $profile['subtitle_languages'] = $languages;
            }
        }
        $profile['label'] = self::label($candidate['label'] ?? '', $default['label']);
        if (isset($candidate['order']) && is_numeric($candidate['order'])) {
            $profile['order'] = max(0, (int) $candidate['order']);
        }
        if (array_key_exists('hidden', $candidate)) {
            $profile['hidden'] = (bool) $candidate['hidden'];
        }
        if (isset($candidate['media_layout']) && in_array($candidate['media_layout'], ['together', 'separate'], true)) {
            $profile['media_layout'] = $candidate['media_layout'];
        } else {
            $profile['media_layout'] = $profile['media_layout'] ?? 'together';
        }
        $audioSubfolder = self::subfolder($candidate['audio_subfolder'] ?? 'Audio', 'Audio');
        $videoSubfolder = self::subfolder($candidate['video_subfolder'] ?? 'Video', 'Video');
        $profile['audio_subfolder'] = $audioSubfolder === '' ? 'Audio' : $audioSubfolder;
        $profile['video_subfolder'] = $videoSubfolder === '' ? 'Video' : $videoSubfolder;
        $profile['parse_metadata'] = self::metadataRule($candidate['parse_metadata'] ?? null, 'Parse metadata (FROM:TO)');
        $profile['replace_metadata'] = self::metadataRule($candidate['replace_metadata'] ?? null, 'Replace metadata');

        return $profile;
    }

    private static function template(mixed $value, string $default): string
    {
        if (!is_string($value)) {
            return $default;
        }
        $value = trim($value);
        if ($value === '' || strlen($value) > 240 || str_contains($value, "\0")
            || str_contains($value, '/') || str_contains($value, '\\')
            || str_contains($value, '..') || !str_contains($value, '%(ext)s')) {
            return $default;
        }
        return $value;
    }

    private static function metadataRule(mixed $value, string $label): string
    {
        if (!is_string($value)) {
            return '';
        }
        $value = trim($value);
        if (strlen($value) > 500 || str_contains($value, "\0")) {
            return '';
        }
        return $value;
    }

    private static function subfolder(mixed $value, string $default): string
    {
        if (!is_string($value)) {
            return $default;
        }
        $value = trim($value, "/ \t\n\r\0\x0B");
        if ($value === '') {
            return '';
        }
        if (strlen($value) > 120 || str_contains($value, "\0")
            || str_contains($value, '/') || str_contains($value, '\\')
            || str_contains($value, '..')) {
            return $default;
        }
        return $value;
    }
}
