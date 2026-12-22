<?php

declare(strict_types=1);

namespace OCA\NCDownloader\Ytdl;

use OCA\NCDownloader\Db\Helper as DbHelper;
use OCA\NCDownloader\Files\MediaImporter;
use OCA\NCDownloader\Files\WorkspaceLayout;
use OCA\NCDownloader\Tools\Helper;
use Psr\Log\LoggerInterface;
use Symfony\Component\Process\Process;

/**
 * Split/extract an existing local media file using ffmpeg. This does not use
 * yt-dlp; it is for files that already exist in the user's Nextcloud storage.
 */
final class ExistingMedia
{
    public function __construct(
        private MediaImporter $importer,
        private LoggerInterface $logger,
    ) {
    }

    private static function resolveAudioFormat(mixed $format): string
    {
        return in_array($format, ['mp3', 'm4a', 'opus', 'flac'], true) ? $format : 'mp3';
    }

    /**
     * @return list<array{kind:'audio'|'video',relative:string,start:?float,duration:?float,title:?string,track:?int}>
     */
    public static function planOutputs(string $localPath, array $probe, array $profile): array
    {
        $chapters = self::chapters($probe);
        $media = (string) ($profile['media'] ?? 'video');
        if (!in_array($media, ['audio', 'video', 'both'], true)) {
            $media = 'video';
        }
        $audioFormat = self::resolveAudioFormat($profile['audio_format'] ?? null);
        $sourceExt = strtolower(pathinfo($localPath, PATHINFO_EXTENSION));
        $videoExt = $sourceExt !== '' ? $sourceExt : 'mp4';
        $split = (bool) ($profile['split_chapters'] ?? false) && $chapters !== [];

        $jobs = [];

        if ($media === 'video') {
            if ($split) {
                $jobs = array_merge(
                    $jobs,
                    self::chapterJobs($localPath, $probe, $profile, $chapters, 'video', $videoExt)
                );
            } else {
                $fields = self::baseFields($localPath, $probe, $videoExt);
                $name = self::render(
                    (string) ($profile['output_template'] ?? ''),
                    $fields,
                    $videoExt,
                    pathinfo($localPath, PATHINFO_FILENAME)
                );
                $jobs[] = ['kind' => 'video', 'relative' => $name, 'start' => null, 'duration' => null, 'title' => null, 'track' => null];
            }
        } elseif ($media === 'both') {
            $fields = self::baseFields($localPath, $probe, $videoExt);
            $name = self::render(
                (string) ($profile['output_template'] ?? ''),
                $fields,
                $videoExt,
                pathinfo($localPath, PATHINFO_FILENAME)
            );
            $jobs[] = ['kind' => 'video', 'relative' => $name, 'start' => null, 'duration' => null, 'title' => null, 'track' => null];
        }

        if ($media === 'audio' || $media === 'both') {
            if ($split) {
                $jobs = array_merge(
                    $jobs,
                    self::chapterJobs($localPath, $probe, $profile, $chapters, 'audio', $audioFormat)
                );
            } else {
                $fields = self::baseFields($localPath, $probe, $audioFormat);
                $name = self::render(
                    (string) ($profile['output_template'] ?? ''),
                    $fields,
                    $audioFormat,
                    pathinfo($localPath, PATHINFO_FILENAME)
                );
                $jobs[] = ['kind' => 'audio', 'relative' => $name, 'start' => null, 'duration' => null, 'title' => null, 'track' => null];
            }
        }

        return $jobs;
    }

    /**
     * @return list<array{kind:'audio'|'video',relative:string,start:?float,duration:?float,title:?string,track:?int}>
     */
    private static function chapterJobs(
        string $localPath,
        array $probe,
        array $profile,
        array $chapters,
        string $kind,
        string $format
    ): array {
        $fields = self::baseFields($localPath, $probe, $format);
        $subfolderTemplate = trim((string) ($profile['subfolder'] ?? ''));
        $jobs = [];

        foreach ($chapters as $index => $chapter) {
            $start = (float) ($chapter['start_time'] ?? 0);
            $end = (float) ($chapter['end_time'] ?? 0);
            if ($end <= $start && isset($chapters[$index + 1])) {
                $end = (float) ($chapters[$index + 1]['start_time'] ?? $start);
            }
            $duration = max(0.1, $end - $start);
            $chapterFields = $fields;
            $chapterFields['section_number'] = $index + 1;
            $chapterFields['section_title'] = (string) ($chapter['tags']['title'] ?? 'Chapter ' . ($index + 1));
            $chapterFields['section_start'] = number_format($start, 3, '.', '');
            $chapterFields['section_end'] = number_format($end, 3, '.', '');
            $name = self::render(
                (string) ($profile['chapter_template'] ?? ''),
                $chapterFields,
                $format,
                'Chapter ' . ($index + 1)
            );
            $subfolder = $subfolderTemplate;
            if ($subfolder !== '') {
                $subfolder = self::render($subfolder, $chapterFields, '', '');
                $subfolder = trim(preg_replace('#[/\\\\]+#', '-', $subfolder), " .\t\n\r\0\x0B");
            }
            $relative = $subfolder !== '' ? $subfolder . '/' . $name : $name;
            $jobs[] = [
                'kind' => $kind,
                'relative' => $relative,
                'start' => $start,
                'duration' => $duration,
                'title' => $chapterFields['section_title'],
                'track' => $index + 1,
            ];
        }

        return $jobs;
    }

    public function process(
        string $uid,
        string $localPath,
        string $displaySource,
        array $profile,
        string $targetPath,
        string $profileId,
        array $overrides = [],
    ): array {
        $applied = DownloadProfiles::apply([], $profile, $overrides);
        $profile = $applied['profile'];
        $audioFormat = self::resolveAudioFormat($profile['audio_format'] ?? null);
        $embedMetadata = (bool) ($profile['embed_metadata'] ?? true);
        $workspace = null;
        $imported = [];

        try {
            $probe = $this->probe($localPath);
            $jobs = self::planOutputs($localPath, $probe, $profile);
            $workspace = $this->importer->createWorkspace($uid);
            $ffmpeg = Helper::findBinaryPath('ffmpeg') ?: '/usr/bin/ffmpeg';
            foreach ($jobs as $job) {
                $relative = $job['relative'];
                $destination = $workspace . '/' . $relative;
                $directory = dirname($destination);
                if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
                    throw new \RuntimeException('Could not create the output folder.');
                }

                $args = [$ffmpeg, '-y', '-hide_banner', '-loglevel', 'error'];
                if ($job['start'] !== null) {
                    $args[] = '-ss';
                    $args[] = (string) $job['start'];
                    $args[] = '-t';
                    $args[] = (string) $job['duration'];
                }
                $args[] = '-i';
                $args[] = $localPath;
                if ($job['kind'] === 'audio') {
                    $args[] = '-vn';
                    $codec = match ($audioFormat) {
                        'm4a' => 'aac',
                        'opus' => 'libopus',
                        'flac' => 'flac',
                        default => 'libmp3lame',
                    };
                    $args[] = '-c:a';
                    $args[] = $codec;
                    $args[] = '-q:a';
                    $args[] = (string) ($profile['audio_quality'] !== '' ? $profile['audio_quality'] : '0');
                } else {
                    $args[] = '-map';
                    $args[] = '0';
                    $args[] = '-c';
                    $args[] = 'copy';
                }
                if ($embedMetadata && isset($job['track']) && $job['track'] !== null) {
                    $tags = ChapterMetadata::tags((string) ($job['title'] ?? ''), (int) $job['track']);
                    $args[] = '-metadata';
                    $args[] = 'title=' . $tags['title'];
                    $args[] = '-metadata';
                    $args[] = 'track=' . $tags['track'];
                }
                $args[] = $destination;

                $process = new Process($args);
                $process->setTimeout(60 * 60 * 10);
                $process->run();
                if (!$process->isSuccessful()) {
                    throw new \RuntimeException($process->getErrorOutput() ?: 'ffmpeg failed');
                }
            }

            if (($profile['media'] ?? '') === 'both'
                && ($profile['media_layout'] ?? 'together') === 'separate') {
                (new WorkspaceLayout($this->logger))->organizeBothMedia(
                    $workspace,
                    (string) ($profile['audio_subfolder'] ?? 'Audio'),
                    (string) ($profile['video_subfolder'] ?? 'Video')
                );
            }

            $imported = $this->importer->importWorkspace($uid, $workspace, $targetPath);
            $this->importer->cleanupWorkspace($workspace);
        } catch (\Throwable $e) {
            if ($workspace !== null) {
                $this->importer->cleanupWorkspace($workspace);
            }
            $this->logger->error('Existing media processing failed: ' . $e->getMessage(), ['app' => 'mediafetch']);
            return ['error' => 'Could not process the existing file: ' . $e->getMessage()];
        }

        if ($imported === []) {
            return ['error' => 'No output files were created from the existing file.'];
        }

        $names = array_values(array_map(static fn(array $item): string => (string) $item['name'], $imported));
        $label = count($names) === 1 ? $names[0] : count($names) . ' files';
        $gid = Helper::generateGID('existing|' . $uid . '|' . microtime(true));
        $db = new DbHelper();
        $db->insert([
            'uid' => $uid,
            'gid' => $gid,
            'type' => Helper::DOWNLOADTYPE['YOUTUBE-DL'],
            'filename' => $label,
            'status' => Helper::STATUS['COMPLETE'],
            'timestamp' => time(),
            'speed' => 'Existing file',
            'progress' => '100.0%',
            'data' => serialize([
                'link' => $displaySource,
                'path' => $targetPath,
                'profile' => $profileId,
                'existing' => true,
                'finished_at' => time(),
            ]),
        ]);

        return [
            'message' => count($names) === 1
                ? sprintf('Added %s to Nextcloud', $names[0])
                : sprintf('Added %d files to Nextcloud', count($names)),
            'file' => $names[0] ?? '',
            'files' => $names,
            'path' => $targetPath,
        ];
    }

    private function probe(string $path): array
    {
        $ffprobe = Helper::findBinaryPath('ffprobe') ?: '/usr/bin/ffprobe';
        $process = new Process([
            $ffprobe, '-v', 'error', '-print_format', 'json',
            '-show_chapters', '-show_format', '-show_streams', $path,
        ]);
        $process->setTimeout(300);
        $process->run();
        if (!$process->isSuccessful()) {
            throw new \RuntimeException($process->getErrorOutput() ?: 'ffprobe failed');
        }
        $data = json_decode($process->getOutput(), true);
        return is_array($data) ? $data : [];
    }

    private static function chapters(array $probe): array
    {
        $chapters = $probe['chapters'] ?? [];
        return is_array($chapters) ? array_values(array_filter($chapters, static fn($c): bool => is_array($c))) : [];
    }

    private static function baseFields(string $path, array $probe, string $ext): array
    {
        $tags = is_array($probe['format']['tags'] ?? null) ? $probe['format']['tags'] : [];
        $tags = array_change_key_case($tags, CASE_LOWER);
        $title = (string) ($tags['title'] ?? pathinfo($path, PATHINFO_FILENAME));
        $date = (string) ($tags['date'] ?? $tags['creation_time'] ?? '');
        $year = preg_match('/\d{4}/', $date, $m) ? $m[0] : '';
        $width = 0;
        $height = 0;
        foreach (($probe['streams'] ?? []) as $stream) {
            if (($stream['codec_type'] ?? '') === 'video') {
                $width = (int) ($stream['width'] ?? 0);
                $height = (int) ($stream['height'] ?? 0);
                break;
            }
        }
        return [
            'title' => $title,
            'id' => pathinfo($path, PATHINFO_FILENAME),
            'artist' => (string) ($tags['artist'] ?? ''),
            'album' => (string) ($tags['album'] ?? ''),
            'uploader' => (string) ($tags['artist'] ?? $tags['album_artist'] ?? ''),
            'channel' => (string) ($tags['album_artist'] ?? ''),
            'upload_date' => $date,
            'release_year' => $year,
            'playlist_index' => '',
            'resolution' => $height > 0 ? $height . 'p' : '',
            'height' => $height > 0 ? (string) $height : '',
            'width' => $width > 0 ? (string) $width : '',
            'ext' => $ext,
        ];
    }

    private static function render(string $template, array $fields, string $ext, string $fallback): string
    {
        $value = preg_replace_callback(
            '/%\(([^)]+)\)(?:\.?(\d+))?([sd])/',
            static function (array $match) use ($fields): string {
                $resolved = self::resolveTemplateSpec($match[1], $fields);
                $width = isset($match[2]) && $match[2] !== '' ? (int) $match[2] : 0;
                if (($match[3] ?? 's') === 'd') {
                    return $width > 0 ? str_pad($resolved, $width, '0', STR_PAD_LEFT) : $resolved;
                }
                return $width > 0 ? substr($resolved, 0, $width) : $resolved;
            },
            $template
        ) ?? $template;
        $value = preg_replace('/%\([^)]+\)[a-zA-Z]/', '', $value) ?? '';
        $value = trim(str_replace(["/", "\\", "\0", '..'], '-', $value), " .\t\n\r");
        if ($value === '') {
            $value = $fallback !== '' ? $fallback : 'media';
        }
        if ($ext !== '' && !str_ends_with(strtolower($value), '.' . strtolower($ext))) {
            $value .= '.' . $ext;
        }
        return mb_substr($value, 0, 240);
    }

    private static function resolveTemplateSpec(string $spec, array $fields): string
    {
        $default = '';
        $bar = strpos($spec, '|');
        if ($bar !== false) {
            $default = substr($spec, $bar + 1);
            $spec = substr($spec, 0, $bar);
        }

        foreach (explode(',', $spec) as $alternative) {
            $alternative = trim($alternative);
            if ($alternative === '') {
                continue;
            }
            $filter = null;
            $gt = strpos($alternative, '>');
            if ($gt !== false) {
                $filter = substr($alternative, $gt + 1);
                $alternative = substr($alternative, 0, $gt);
            }
            $value = (string) ($fields[trim($alternative)] ?? '');
            if ($value === '') {
                continue;
            }
            if ($filter !== null && $filter !== '') {
                $value = self::applyTemplateFilter($value, $filter);
            }
            if ($value !== '') {
                return $value;
            }
        }

        return $default;
    }

    private static function applyTemplateFilter(string $value, string $filter): string
    {
        $filter = trim($filter);
        if ($filter === '' || !str_contains($filter, '%')) {
            return $value;
        }
        if ($filter === '%Y') {
            return preg_match('/\d{4}/', $value, $match) ? $match[0] : '';
        }
        $timestamp = strtotime($value);
        if ($timestamp === false) {
            return '';
        }
        $format = strtr($filter, [
            '%Y' => 'Y', '%y' => 'y', '%m' => 'm', '%d' => 'd',
            '%H' => 'H', '%M' => 'i', '%S' => 's', '%j' => 'z',
            '%B' => 'F', '%b' => 'M', '%A' => 'l', '%a' => 'D',
            '%p' => 'A', '%I' => 'h', '%%' => '%',
        ]);
        return date($format, $timestamp);
    }
}
