<?php

declare(strict_types=1);

namespace OCA\NCDownloader\Files;

use Psr\Log\LoggerInterface;

final class WorkspaceLayout
{
    private const AUDIO_EXTENSIONS = ['m4a', 'mp3', 'opus', 'flac', 'ogg', 'wav'];
    private const VIDEO_EXTENSIONS = ['mp4', 'mkv', 'webm', 'mov', 'avi'];
    private const SUBTITLE_EXTENSIONS = ['vtt', 'srt', 'ass'];
    private const ROOT_MEDIA_EXTENSIONS = ['mp4', 'mkv', 'webm', 'm4a', 'mp3', 'opus', 'flac', 'ogg'];
    private const NON_ROOT_MEDIA_EXTENSIONS = [
        'mp4', 'mkv', 'webm', 'm4a', 'mp3', 'opus', 'flac', 'ogg', 'vtt', 'srt', 'ass',
    ];

    public function __construct(private ?LoggerInterface $logger = null)
    {
    }

    public function isWorkspaceRootMedia(string $workspace, string $source): bool
    {
        $workspaceReal = realpath($workspace);
        $sourceReal = realpath($source);
        if ($workspaceReal === false || $sourceReal === false) {
            return false;
        }
        $prefix = rtrim($workspaceReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (!str_starts_with($sourceReal, $prefix)) {
            return false;
        }
        $relative = substr($sourceReal, strlen($prefix));
        if ($relative === '' || str_contains($relative, DIRECTORY_SEPARATOR)) {
            return false;
        }
        return in_array(
            strtolower(pathinfo($relative, PATHINFO_EXTENSION)),
            self::ROOT_MEDIA_EXTENSIONS,
            true
        );
    }

    public function hasNonRootMedia(string $workspace): bool
    {
        if (!is_dir($workspace)) {
            return false;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($workspace, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->isLink()) {
                continue;
            }
            $path = $file->getPathname();
            $relative = ltrim(substr($path, strlen(rtrim($workspace, '/'))), '/');
            if (!str_contains($relative, '/')
                || str_contains($path, '/.cache/')
                || str_contains($path, '/.mediafetch')) {
                continue;
            }
            if (in_array(strtolower($file->getExtension()), self::NON_ROOT_MEDIA_EXTENSIONS, true)) {
                return true;
            }
        }
        return false;
    }

    public function removeWorkspaceRootMedia(string $workspace): void
    {
        foreach (glob($workspace . '/*') ?: [] as $file) {
            if (is_file($file) && $this->isWorkspaceRootMedia($workspace, $file)) {
                @unlink($file);
            }
        }
    }

    public function removeFullAudioForSplitChapters(string $workspace): void
    {
        if (!is_dir($workspace)) {
            return;
        }

        $root = rtrim($workspace, '/');
        $videoStems = [];
        $audioFiles = [];

        foreach (glob($root . '/*') ?: [] as $file) {
            if (!is_file($file)) {
                continue;
            }
            $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            if (in_array($extension, self::VIDEO_EXTENSIONS, true)) {
                $videoStems[pathinfo($file, PATHINFO_FILENAME)] = true;
            } elseif (in_array($extension, self::AUDIO_EXTENSIONS, true)) {
                $audioFiles[] = $file;
            }
        }

        $hasChapterAudio = false;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->isLink()) {
                continue;
            }
            $path = $file->getPathname();
            if (dirname($path) === $root) {
                continue;
            }
            if (in_array(strtolower($file->getExtension()), self::AUDIO_EXTENSIONS, true)) {
                $hasChapterAudio = true;
                break;
            }
        }

        $hasRootChapterAudio = false;
        foreach ($audioFiles as $file) {
            if (!isset($videoStems[pathinfo($file, PATHINFO_FILENAME)])) {
                $hasRootChapterAudio = true;
                break;
            }
        }

        if (!$hasChapterAudio && !$hasRootChapterAudio) {
            return;
        }

        foreach ($audioFiles as $file) {
            if (isset($videoStems[pathinfo($file, PATHINFO_FILENAME)])) {
                @unlink($file);
            }
        }
    }

    public function removeIntermediateStreams(string $workspace): void
    {
        if (!is_dir($workspace)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($workspace, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->isLink()) {
                continue;
            }
            $name = $file->getFilename();
            if (preg_match('/\.f\d+\.[a-z0-9]+$/i', $name)) {
                @unlink($file->getPathname());
            }
        }
    }

    public function organizeBothMedia(string $workspace, string $audioFolder, string $videoFolder): void
    {
        if (!is_dir($workspace)) {
            return;
        }

        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($workspace, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->isLink()) {
                continue;
            }
            $path = $file->getPathname();
            if (str_contains($path, '/.cache/') || str_contains($path, '/.mediafetch')) {
                continue;
            }
            $files[] = $path;
        }

        foreach ($files as $path) {
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (in_array($extension, self::AUDIO_EXTENSIONS, true)) {
                $folder = $audioFolder;
            } elseif (in_array($extension, self::VIDEO_EXTENSIONS, true) || in_array($extension, self::SUBTITLE_EXTENSIONS, true)) {
                $folder = $videoFolder;
            } else {
                continue;
            }

            $relative = ltrim(substr($path, strlen(rtrim($workspace, '/'))), '/');
            if ($relative === '' || str_starts_with($relative, $folder . '/')) {
                continue;
            }

            $destination = rtrim($workspace, '/') . '/' . $folder . '/' . $relative;
            $directory = dirname($destination);
            if (!is_dir($directory) && !@mkdir($directory, 0770, true) && !is_dir($directory)) {
                if ($this->logger !== null) {
                    $this->logger->warning('Could not create MediaFetch layout folder: ' . $directory, ['app' => 'mediafetch']);
                }
                continue;
            }
            if (!@rename($path, $destination) && $this->logger !== null) {
                $this->logger->warning('Could not move MediaFetch file into layout folder: ' . $path, ['app' => 'mediafetch']);
            }
        }
    }
}
