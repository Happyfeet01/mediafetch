<?php

declare(strict_types=1);

namespace OCA\NCDownloader\Ytdl;

use OCA\NCDownloader\Tools\Helper as ToolsHelper;
use Symfony\Component\Process\Process;

/**
 * Update per-chapter metadata on files produced by yt-dlp or ffmpeg.
 * yt-dlp copies the parent video metadata to every split chapter file, so the
 * chapter title and chapter number have to be written separately.
 */
final class ChapterMetadata
{
    /**
     * Parse a yt-dlp "Chapter 001; Destination: /path/file.mp3" log line.
     *
     * @return array{number:int,path:string}|null
     */
    public static function parseDestinationLine(string $line): ?array
    {
        $line = trim($line);
        if (!preg_match('/^(?:\[[^\]]+\]\s*)?Chapter\s+(\d+);\s+Destination:\s+(.+)$/u', $line, $matches)) {
            return null;
        }
        $path = trim($matches[2]);
        if ($path === '') {
            return null;
        }
        return ['number' => (int) $matches[1], 'path' => $path];
    }

    /**
     * @return array{title:string,track:string}
     */
    public static function tags(string $title, int $number): array
    {
        $title = trim(str_replace(["\r", "\n", "\0"], ' ', $title));
        $number = max(1, $number);
        if ($title === '') {
            $title = 'Chapter ' . $number;
        }
        return ['title' => $title, 'track' => (string) $number];
    }

    /**
     * @return list<string>
     */
    public static function buildArgs(
        string $ffmpeg,
        string $input,
        string $output,
        string $title,
        int $number
    ): array {
        $tags = self::tags($title, $number);
        return [
            $ffmpeg,
            '-hide_banner',
            '-loglevel',
            'error',
            '-y',
            '-i',
            $input,
            '-map',
            '0',
            '-dn',
            '-ignore_unknown',
            '-map_metadata',
            '0',
            '-map_chapters',
            '0',
            '-c',
            'copy',
            '-metadata',
            'title=' . $tags['title'],
            '-metadata',
            'track=' . $tags['track'],
            $output,
        ];
    }

    /**
     * @return list<array{title:string}>
     */
    public static function chaptersFromProbe(array $probe): array
    {
        $chapters = $probe['chapters'] ?? [];
        if (!is_array($chapters)) {
            return [];
        }
        $result = [];
        foreach (array_values(array_filter($chapters, 'is_array')) as $chapter) {
            $title = (string) ($chapter['tags']['title'] ?? $chapter['title'] ?? '');
            $result[] = ['title' => trim($title)];
        }
        return $result;
    }

    /**
     * @return list<array{title:string}>
     */
    public static function probeChapters(string $path, ?string $ffprobe = null): array
    {
        $ffprobe = $ffprobe ?: (ToolsHelper::findBinaryPath('ffprobe') ?: '/usr/bin/ffprobe');
        try {
            $process = new Process([
                $ffprobe, '-v', 'error', '-print_format', 'json', '-show_chapters', $path,
            ]);
            $process->setTimeout(120);
            $process->run();
            if (!$process->isSuccessful()) {
                return [];
            }
            $data = json_decode($process->getOutput(), true);
            return is_array($data) ? self::chaptersFromProbe($data) : [];
        } catch (\Throwable) {
            return [];
        }
    }

    public static function fallbackTitle(string $path, int $number): string
    {
        $base = pathinfo($path, PATHINFO_FILENAME);
        $title = preg_replace('/^\d+\s*[-\x{2013}\x{2014}]\s*/u', '', $base) ?? $base;
        $title = trim($title);
        return $title !== '' ? $title : 'Chapter ' . max(1, $number);
    }

    public static function retagFile(
        string $path,
        string $title,
        int $number,
        ?string $ffmpeg = null
    ): bool {
        if (!is_file($path) || is_link($path)) {
            return false;
        }
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($extension === '') {
            return false;
        }
        $ffmpeg = $ffmpeg ?: (ToolsHelper::findBinaryPath('ffmpeg') ?: '/usr/bin/ffmpeg');
        $directory = dirname($path);
        $temp = '';
        try {
            $temp = $directory . DIRECTORY_SEPARATOR
                . '.mediafetch-meta-' . bin2hex(random_bytes(8)) . '.' . $extension;
            $process = new Process(self::buildArgs($ffmpeg, $path, $temp, $title, $number));
            $process->setTimeout(600);
            $process->run();
            if (!$process->isSuccessful() || !is_file($temp)) {
                @unlink($temp);
                return false;
            }
            $permissions = @fileperms($path);
            if ($permissions !== false) {
                @chmod($temp, $permissions & 0777);
            }
            if (!@rename($temp, $path)) {
                @unlink($temp);
                return false;
            }
            return true;
        } catch (\Throwable) {
            if ($temp !== '') {
                @unlink($temp);
            }
            return false;
        }
    }

    /**
     * @param list<array{title:string}> $chapters
     */
    public static function titleFor(array $chapters, int $number, string $path): string
    {
        $index = $number - 1;
        if (isset($chapters[$index]) && is_array($chapters[$index])) {
            $title = trim((string) ($chapters[$index]['title'] ?? ''));
            if ($title !== '') {
                return $title;
            }
        }
        return self::fallbackTitle($path, $number);
    }

    /**
     * Apply the title and track number of one chapter to a split file.
     *
     * Callers should pass the parent/source video's full chapter list: ffmpeg
     * filters and shifts chapters in split files, so probing the split file can
     * return shifted or missing chapter metadata. Probing the split file is
     * kept only as a last-resort fallback when $chapters is null.
     *
     * @param list<array{title:string}>|null $chapters
     */
    public static function applyToFile(string $path, int $number, ?array $chapters = null): bool
    {
        $chapters = $chapters ?? self::probeChapters($path);
        $title = self::titleFor($chapters, $number, $path);
        return self::retagFile($path, $title, $number);
    }
}
