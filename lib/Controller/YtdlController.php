<?php

namespace OCA\NCDownloader\Controller;

use OCA\NCDownloader\Aria2\Aria2;
use OCA\NCDownloader\Db\Helper as DbHelper;
use OCA\NCDownloader\Db\Settings;
use OCA\NCDownloader\Files\MediaImporter;
use OCA\NCDownloader\Tools\Helper;
use OCA\NCDownloader\Ytdl\Ytdl;
use OCA\NCDownloader\Ytdl\DownloadPresets;
use OCA\NCDownloader\Ytdl\DownloadProfiles;
use OCA\NCDownloader\Ytdl\ExistingMedia;
use OCA\NCDownloader\Ytdl\UrlNormalizer;
use OCA\NCDownloader\Ytdl\MetadataRules;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

class YtdlController extends Controller
{
    private $l10n;
    private $audio_extensions = array("mp3", "m4a", "vorbis", "opus", "flac", "best");
    private $video_extensions = array("mp4", "webm", "mkv");
    private $uid;
    private $downloadDir;
    private $dbconn;
    private $ytdl;
    private $aria2;
    private $urlGenerator;
    private $dataDir;
    private MediaImporter $mediaImporter;
    private LoggerInterface $logger;

    public function __construct(
        $appName,
        IRequest $request,
        $UserId,
        IL10N $IL10N,
        Aria2 $aria2,
        Ytdl $ytdl,
        IURLGenerator $urlGenerator,
        MediaImporter $mediaImporter,
        LoggerInterface $logger
    ) {
        parent::__construct($appName, $request);
        $this->appName = $appName;
        $this->uid = $UserId;
        $this->urlGenerator = $urlGenerator;
        $this->l10n = $IL10N;
        $this->downloadDir = Helper::getDownloadDir();
        $this->dbconn = new DbHelper();
        $this->ytdl = $ytdl;
        $this->aria2 = $aria2;
        $this->aria2->init();
        $this->mediaImporter = $mediaImporter;
        $this->logger = $logger;
    }

    /**
     * @NoAdminRequired
     */
    public function Index()
    {
        $rows = $this->dbconn->getYtdlByUidAndStatus($this->uid, [
            Helper::STATUS['ACTIVE'],
            Helper::STATUS['WAITING'],
            Helper::STATUS['COMPLETE'],
        ]);

        $data = [];
        $completeCutoff = time() - 8;
        foreach ($rows as $row) {
            $status = (int) ($row['status'] ?? Helper::STATUS['ACTIVE']);
            $extra = isset($row['data']) ? $this->dbconn->getExtra($row['data']) : [];
            if (!is_array($extra)) {
                $extra = [];
            }

            $filename = (string) ($row['filename'] ?? '');
            if ($filename === 'Preparing download…' && in_array($status, [Helper::STATUS['COMPLETE'], Helper::STATUS['ERROR']], true)) {
                $this->dbconn->deleteByGid((string) ($row['gid'] ?? ''));
                continue;
            }

            if (in_array($status, [Helper::STATUS['ACTIVE'], Helper::STATUS['WAITING']], true)) {
                $pid = (int) ($extra['pid'] ?? 0);
                $age = time() - (int) ($row['timestamp'] ?? 0);
                if ($pid > 0 && $age > 20 && !Helper::isRunning($pid)) {
                    $this->dbconn->updateStatus((string) ($row['gid'] ?? ''), Helper::STATUS['ERROR']);
                    continue;
                }
            }

            if ($status === Helper::STATUS['COMPLETE']
                && (int) ($extra['finished_at'] ?? 0) < $completeCutoff) {
                continue;
            }
            $data[] = $row;
        }

        if (count($data) < 1) {
            return new JSONResponse([]);
        }

        $resp = ['title' => [], 'row' => []];
        foreach ($data as $value) {
            $extra = isset($value['data']) ? $this->dbconn->getExtra($value['data']) : [];
            if (!is_array($extra)) {
                $extra = [];
            }

            $folder = (string) ($extra['path'] ?? $this->downloadDir);
            $folderLink = $this->urlGenerator->linkToRoute('files.view.index', ['dir' => $folder]);
            $safeFilename = htmlspecialchars((string) ($value['filename'] ?? 'unknown'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $filename = sprintf('<a class="download-file-folder" href="%s">%s</a>', htmlspecialchars($folderLink, ENT_QUOTES, 'UTF-8'), $safeFilename);
            $link = htmlspecialchars((string) ($extra['link'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $filesize = htmlspecialchars((string) ($value['filesize'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $timestamp = isset($value['timestamp']) ? date("Y-m-d H:i:s", (int) $value['timestamp']) : '';
            $fileInfo = sprintf('<div class="ncd-file-info"><button id="icon-clipboard" class="icon-clipboard" data-text="%s"></button> %s | %s</div>', $link, $filesize, $timestamp);

            $status = (int) ($value['status'] ?? Helper::STATUS['ACTIVE']);
            $tmp = [];
            $tmp['filename'] = [$filename, $fileInfo];
            $tmp['speed'] = explode("|", (string) ($value['speed'] ?? ''));
            $tmp['progress'] = (string) ($value['progress'] ?? '0%');
            $statusText = $this->statusLabel($status);
            if ($status === Helper::STATUS['ACTIVE']
                && (float) rtrim((string) ($value['progress'] ?? '0%'), '%') >= 100) {
                $statusText = $this->l10n->t('Processing…');
            }
            $tmp['status'] = $statusText;
            $tmp['actions'] = [];

            if (in_array($status, [Helper::STATUS['ACTIVE'], Helper::STATUS['WAITING']], true) && !empty($extra['pid'])) {
                $tmp['actions'][] = [
                    'name' => 'cancel',
                    'path' => $this->urlGenerator->linkToRoute('mediafetch.Ytdl.Delete'),
                ];
            }

            $tmp['data_gid'] = (string) ($value['gid'] ?? '');
            $resp['row'][] = $tmp;
        }

        $resp['title'] = ['filename', 'speed', 'progress', 'status', 'actions'];
        $resp['counter'] = ['ytdl' => count($data)];
        return new JSONResponse($resp);
    }

    /**
     * @NoAdminRequired
     */
    public function Recent(): JSONResponse
    {
        $rows = array_slice($this->dbconn->getYtdlByUid($this->uid), 0, 20);
        $profiles = DownloadProfiles::all($this->uid);
        $profileOptions = [];
        foreach ($profiles as $profile) {
            if (!empty($profile['hidden'])) {
                continue;
            }
            $profileOptions[] = $profile;
        }

        $data = [];
        foreach ($rows as $row) {
            $status = (int) ($row['status'] ?? Helper::STATUS['ACTIVE']);
            $extra = isset($row['data']) ? $this->dbconn->getExtra($row['data']) : [];
            if (!is_array($extra)) {
                $extra = [];
            }
            if ((string) ($row['filename'] ?? '') === 'Preparing download…'
                && in_array($status, [Helper::STATUS['COMPLETE'], Helper::STATUS['ERROR']], true)) {
                continue;
            }
            $data[] = $row;
        }

        if ($data === []) {
            return new JSONResponse([]);
        }

        $resp = ['title' => ['filename', 'url', 'profile', 'status', 'date', 'actions'], 'row' => []];
        foreach ($data as $value) {
            $extra = isset($value['data']) ? $this->dbconn->getExtra($value['data']) : [];
            if (!is_array($extra)) {
                $extra = [];
            }
            $folder = (string) ($extra['path'] ?? $this->downloadDir);
            $link = (string) ($extra['link'] ?? '');
            $currentProfile = (string) ($extra['profile'] ?? '');
            $folderLink = $this->urlGenerator->linkToRoute('files.view.index', ['dir' => $folder]);
            $safeFilename = htmlspecialchars((string) ($value['filename'] ?? 'unknown'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $filename = sprintf('<a class="download-file-folder" href="%s">%s</a>', htmlspecialchars($folderLink, ENT_QUOTES, 'UTF-8'), $safeFilename);
            $linkSafe = htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $urlLink = $link !== ''
                ? sprintf('<a class="recent-url" href="%s" target="_blank" rel="noopener noreferrer">%s</a>', $linkSafe, $this->l10n->t('Open URL'))
                : '';
            $options = [];
            $selectedFound = false;
            foreach ($profileOptions as $profile) {
                $selected = (string) $profile['id'] === $currentProfile;
                $selectedFound = $selectedFound || $selected;
                $options[] = sprintf(
                    '<option value="%s"%s>%s</option>',
                    htmlspecialchars((string) $profile['id'], ENT_QUOTES, 'UTF-8'),
                    $selected ? ' selected' : '',
                    htmlspecialchars((string) $profile['label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                );
            }
            if (!$selectedFound && $currentProfile !== '') {
                $options[] = sprintf(
                    '<option value="%s" selected>%s</option>',
                    htmlspecialchars($currentProfile, ENT_QUOTES, 'UTF-8'),
                    htmlspecialchars($currentProfile, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                );
            }
            $profileSelect = '<select class="recent-profile-select">' . implode('', $options) . '</select>';

            $statusText = $this->statusLabel($status);
            if ($status === Helper::STATUS['ACTIVE']
                && (float) rtrim((string) ($value['progress'] ?? '0%'), '%') >= 100) {
                $statusText = $this->l10n->t('Processing…');
            }
            $actions = [
                ['name' => 'external', 'path' => ''],
                ['name' => 'refresh', 'path' => $this->urlGenerator->linkToRoute('mediafetch.Ytdl.Redownload')],
                ['name' => 'play', 'path' => ''],
                ['name' => 'delete', 'path' => $this->urlGenerator->linkToRoute('mediafetch.Ytdl.Delete')],
            ];
            $resp['row'][] = [
                'filename' => [$filename],
                'url' => [$urlLink],
                'profile' => [$profileSelect],
                'status' => $statusText,
                'date' => date('Y-m-d H:i', (int) ($value['timestamp'] ?? 0)),
                'actions' => $actions,
                'data_gid' => (string) ($value['gid'] ?? ''),
                'data_link' => $link,
                'data_path' => $folder,
                'data_profile' => $currentProfile,
            ];
        }
        $resp['counter'] = ['recent' => count($data), 'ytdl' => count($data)];
        return new JSONResponse($resp);
    }

    /**
     * @NoAdminRequired
     */
    public function Download(?string $url = null, ?string $extension = null)
    {
        $source = trim((string) ($this->request->getParam('source') ?? ''));
        if ($source !== '') {
            return $this->downloadExisting($source);
        }

        $url = $url ?? $this->request->getParam('url') ?? $this->request->getParam('text-input-value');
        $preset = (string) ($this->request->getParam('preset') ?? DownloadPresets::PERSONAL);
        if (!DownloadPresets::isValid($preset)) {
            return new JSONResponse(['error' => 'Unknown download preset.'], 400);
        }
        if (!$url || !is_string($url)) {
            return new JSONResponse(['error' => 'no url value is received!'], 400);
        }

        $url = UrlNormalizer::singleVideoUrl(trim($url));

        $targetParam = $this->request->getParam('target');
        $explicitTarget = null;
        if ($targetParam !== null) {
            $explicitTarget = DownloadProfiles::normalizeTarget($targetParam);
            if ($explicitTarget === null) {
                return new JSONResponse(['error' => 'Invalid download folder.'], 400);
            }
        }

        $profileId = (string) ($this->request->getParam('profile') ?? '');
        $profile = null;
        $applied = null;
        if ($profileId !== '' && $profileId !== 'personal') {
            $profile = DownloadProfiles::get($this->uid, $profileId);
            if ($profile === null) {
                return new JSONResponse(['error' => 'Unknown download profile.'], 400);
            }
            $overrides = $this->request->getParam('overrides');
            if (is_string($overrides) && $overrides !== '') {
                $decoded = json_decode($overrides, true);
                $overrides = is_array($decoded) ? $decoded : [];
            } elseif (!is_array($overrides)) {
                $overrides = [];
            }
            $saved = (new Settings($this->uid))->getYtdl();
            $applied = DownloadProfiles::apply($saved, $profile, $overrides);
        }

        // Old saved settings may predate save-time validation. Catch malformed
        // --parse-metadata before spawning yt-dlp so users get actionable
        // feedback instead of a long raw command-line usage error.
        $savedMetadataRule = (new Settings($this->uid))->getYtdl()['parse-metadata'] ?? null;
        if ($savedMetadataRule !== null && !MetadataRules::validParseMetadata($savedMetadataRule)) {
            // The existing download UI shows JSON errors from successful HTTP responses.
            return new JSONResponse(['error' => MetadataRules::message()]);
        }

        $yt = $this->ytdl;
        $deleteOriginal = false;

        if ($applied !== null) {
            $yt->applyDownloadSettings($applied['settings']);
            $yt->setChapterOutput($applied['chapter_template'], $applied['subfolder']);
            $yt->setKeepOriginal($applied['keep_original']);
            $yt->audioOnly = $applied['media'] === 'audio';
            $yt->audioFormat = $applied['profile']['audio_format'];
            $yt->videoFormat = null;
            $yt->downloadProfile = $profileId;
            $targetPath = $explicitTarget ?? $applied['target'];
            $deleteOriginal = $applied['split_chapters']
                && !$applied['keep_original']
                && $applied['subfolder'] !== '';
        } else {
            $yt->downloadProfile = null;
            $targetPath = $explicitTarget ?? Helper::getDownloadDir();

            if ($preset !== DownloadPresets::PERSONAL) {
                $yt->applyDownloadPreset($preset);
            } else {
                // Keep previously saved yt-dlp settings as the default.
                // Extension remains supported for legacy API callers only.
                $extension = trim((string) ($extension ?? $this->request->getParam('extension') ?? ''));
                if ($extension === '') {
                    // The visible "My personal settings" preset must really honor
                    // the configured yt-dlp output rather than force MP4 recoding.
                    $personalOptions = (new Settings($this->uid))->getYtdl();
                    if (array_key_exists('extract-audio', $personalOptions)) {
                        $yt->audioOnly = true;
                        $preferredAudio = (string) ($personalOptions['audio-format'] ?? 'best');
                        $yt->audioFormat = in_array($preferredAudio, $this->audio_extensions, true)
                            ? $preferredAudio : 'best';
                    }
                } elseif (in_array($extension, $this->audio_extensions, true)) {
                    $yt->audioOnly = true;
                    $yt->audioFormat = $extension;
                } elseif (in_array($extension, $this->video_extensions, true)) {
                    $yt->videoFormat = $extension;
                } else {
                    return new JSONResponse(['error' => 'Unknown download format.'], 400);
                }
            }
        }

        if (!$yt->isInstalled()) {
            return new JSONResponse(["error" => "Please install the latest yt-dlp or configure an administrator-managed yt-dlp binary."]);
        }

        if (Helper::isGetUrlSite($url)) {
            return new JSONResponse($this->downloadUrlSite($url));
        }

        $layout = $applied !== null
            ? [
                'both' => $applied['media'] === 'both',
                'separate' => $applied['media'] === 'both' && $applied['media_layout'] === 'separate',
                'split_chapters' => $applied['split_chapters'],
                'audio_subfolder' => $applied['audio_subfolder'],
                'video_subfolder' => $applied['video_subfolder'],
            ]
            : [];

        return new JSONResponse($this->executeYtdlDownload($yt, $url, $targetPath, $profileId !== '' ? $profileId : null, $deleteOriginal, $layout));
    }

    private function downloadExisting(string $source): JSONResponse
    {
        $source = trim(str_replace('\\', '/', $source));
        if ($source === '' || $source[0] !== '/' || str_contains($source, '..') || str_contains($source, "\0")) {
            return new JSONResponse(['error' => 'Invalid existing-file path.'], 400);
        }

        $profileId = (string) ($this->request->getParam('profile') ?? '');
        if ($profileId === '' || $profileId === 'personal') {
            return new JSONResponse(['error' => 'Choose a profile for the existing file.'], 400);
        }
        $profile = DownloadProfiles::get($this->uid, $profileId);
        if ($profile === null) {
            return new JSONResponse(['error' => 'Unknown download profile.'], 400);
        }

        $overrides = $this->request->getParam('overrides');
        if (is_string($overrides) && $overrides !== '') {
            $decoded = json_decode($overrides, true);
            $overrides = is_array($decoded) ? $decoded : [];
        } elseif (!is_array($overrides)) {
            $overrides = [];
        }

        $targetParam = $this->request->getParam('target');
        $target = $targetParam !== null ? DownloadProfiles::normalizeTarget($targetParam) : $profile['target'];
        if ($target === null) {
            return new JSONResponse(['error' => 'Invalid download folder.'], 400);
        }

        try {
            $folder = \OC::$server->get(\OCP\Files\IRootFolder::class)->getUserFolder($this->uid);
            $node = $folder->get(ltrim($source, '/'));
            if (!$node instanceof \OCP\Files\File) {
                return new JSONResponse(['error' => 'The selected source is not a file.'], 400);
            }
            $local = $node->getStorage()->getLocalFile($node->getInternalPath());
            if ($local === false || !is_file($local)) {
                return new JSONResponse(['error' => 'This file is not locally available for processing.'], 400);
            }
        } catch (\Throwable $e) {
            return new JSONResponse(['error' => 'The selected source file could not be read.'], 400);
        }

        $processor = new ExistingMedia($this->mediaImporter, $this->logger);
        $result = $processor->process($this->uid, $local, $source, $profile, $target, $profileId, $overrides);
        if (!isset($result['error'])) {
            $this->notifyDownload((string) ($result['message'] ?? 'Existing file processed'), $target);
        }
        return new JSONResponse($result);
    }

    private function notifyDownload(string $message, string $targetPath): void
    {
        try {
            $manager = \OC::$server->get(\OCP\Notification\IManager::class);
            $notification = $manager->createNotification();
            $notification
                ->setApp('mediafetch')
                ->setUser($this->uid)
                ->setDateTime(new \DateTime())
                ->setObject('download', (string) microtime(true))
                ->setSubject('finished', [
                    'message' => $message,
                    'link' => $this->urlGenerator->linkToRouteAbsolute('files.view.index', ['dir' => $targetPath]),
                ]);
            $manager->notify($notification);
        } catch (\Throwable $e) {
            $this->logger->warning('Could not send MediaFetch notification: ' . $e->getMessage(), ['app' => 'mediafetch']);
        }
    }

    private function isWorkspaceRootMedia(string $workspace, string $source): bool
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
        return in_array(strtolower(pathinfo($relative, PATHINFO_EXTENSION)), [
            'mp4', 'mkv', 'webm', 'm4a', 'mp3', 'opus', 'flac', 'ogg',
        ], true);
    }

    private function hasNonRootMedia(string $workspace): bool
    {
        if (!is_dir($workspace)) {
            return false;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($workspace, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        $allowed = ['mp4', 'mkv', 'webm', 'm4a', 'mp3', 'opus', 'flac', 'ogg', 'vtt', 'srt', 'ass'];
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
            if (in_array(strtolower($file->getExtension()), $allowed, true)) {
                return true;
            }
        }
        return false;
    }

    private function removeWorkspaceRootMedia(string $workspace): void
    {
        foreach (glob($workspace . '/*') ?: [] as $file) {
            if (is_file($file) && $this->isWorkspaceRootMedia($workspace, $file)) {
                @unlink($file);
            }
        }
    }

    private function removeFullAudioForSplitChapters(string $workspace): void
    {
        if (!is_dir($workspace)) {
            return;
        }

        $audioExtensions = ['m4a', 'mp3', 'opus', 'flac', 'ogg', 'wav'];
        $videoExtensions = ['mp4', 'mkv', 'webm', 'mov', 'avi'];
        $root = rtrim($workspace, '/');
        $videoStems = [];
        $audioFiles = [];

        foreach (glob($root . '/*') ?: [] as $file) {
            if (!is_file($file)) {
                continue;
            }
            $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            if (in_array($extension, $videoExtensions, true)) {
                $videoStems[pathinfo($file, PATHINFO_FILENAME)] = true;
            } elseif (in_array($extension, $audioExtensions, true)) {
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
            if (in_array(strtolower($file->getExtension()), $audioExtensions, true)) {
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

    private function removeIntermediateStreams(string $workspace): void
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

    private function organizeBothMedia(string $workspace, string $audioFolder, string $videoFolder): void
    {
        if (!is_dir($workspace)) {
            return;
        }

        $audioExtensions = ['m4a', 'mp3', 'opus', 'flac', 'ogg', 'wav'];
        $videoExtensions = ['mp4', 'mkv', 'webm', 'mov', 'avi'];
        $subtitleExtensions = ['vtt', 'srt', 'ass'];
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
            if (in_array($extension, $audioExtensions, true)) {
                $folder = $audioFolder;
            } elseif (in_array($extension, $videoExtensions, true) || in_array($extension, $subtitleExtensions, true)) {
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
                $this->logger->warning('Could not create MediaFetch layout folder: ' . $directory, ['app' => 'mediafetch']);
                continue;
            }
            if (!@rename($path, $destination)) {
                $this->logger->warning('Could not move MediaFetch file into layout folder: ' . $path, ['app' => 'mediafetch']);
            }
        }
    }

    private function executeYtdlDownload(Ytdl $yt, string $url, string $targetPath, ?string $profileId = null, bool $deleteOriginal = false, array $layout = []): array
    {
        try {
            $workspace = $this->mediaImporter->createWorkspace($this->uid);
        } catch (\Throwable $e) {
            $this->logger->error('Could not create MediaFetch workspace: ' . $e->getMessage(), ['app' => 'mediafetch']);
            return ['error' => 'MediaFetch could not create a private download workspace.'];
        }

        $directImported = [];
        $directImportFailed = false;

        $yt->setDownloadDir($workspace);
        $yt->dbDlPath = $targetPath;
        $yt->downloadProfile = $profileId;
        $deferImport = !empty($layout['both']);
        $yt->setCompletedFileHandler(function (string $source) use ($yt, $workspace, $targetPath, $deleteOriginal, $deferImport, &$directImported, &$directImportFailed): void {
            if ($deferImport || isset($directImported[$source])) {
                return;
            }

            if ($deleteOriginal && $this->isWorkspaceRootMedia($workspace, $source)) {
                // Keep the root source until yt-dlp/ffmpeg has finished. The
                // final cleanup removes it only when chapter outputs exist.
                return;
            }

            $yt->markCurrentImporting($source);

            try {
                $item = $this->mediaImporter->importFile(
                    $this->uid,
                    $workspace,
                    $source,
                    $targetPath,
                    false
                );
                if (!empty($item['skipped'])) {
                    return;
                }
                $directImported[$source] = $item;
                $yt->markCurrentImported($source, (string) $item['name']);
            } catch (\Throwable $e) {
                $directImportFailed = true;
                $this->logger->error(
                    'Could not import completed yt-dlp item immediately: ' . $e->getMessage(),
                    ['app' => 'mediafetch', 'workspace' => $workspace, 'source' => $source, 'user' => $this->uid]
                );
            }
        });

        try {
            $resp = $yt->forceIPV4()->download($url);
        } finally {
            $yt->setCompletedFileHandler(null);
        }

        if ($deleteOriginal && $this->hasNonRootMedia($workspace)) {
            $this->removeWorkspaceRootMedia($workspace);
        }

        if (!empty($layout['both'])) {
            $this->removeIntermediateStreams($workspace);
            if (!empty($layout['split_chapters'])) {
                $this->removeFullAudioForSplitChapters($workspace);
            }
        }

        if (!empty($layout['separate'])) {
            $this->organizeBothMedia(
                $workspace,
                (string) ($layout['audio_subfolder'] ?? 'Audio'),
                (string) ($layout['video_subfolder'] ?? 'Video')
            );
        }

        if (isset($resp['error'])
            && (stripos((string) $resp['error'], 'Sign in to confirm') !== false
                || stripos((string) $resp['error'], 'not a bot') !== false)) {
            $resp['error'] = 'YouTube requires authentication for this video. Upload a cookies.txt file to Nextcloud Files and set Personal Settings → MediaFetch → YouTube cookies file (Nextcloud path).';
        }

        $alreadyImportedSources = array_keys($directImported);

        if (isset($resp['error'])) {
            try {
                $remaining = $this->mediaImporter->importWorkspace(
                    $this->uid,
                    $workspace,
                    $targetPath,
                    $alreadyImportedSources
                );
                $salvaged = array_merge(array_values($directImported), $remaining);
                if ($salvaged !== []) {
                    $yt->markImported($salvaged, true);
                    $this->mediaImporter->cleanupWorkspace($workspace);
                    $names = array_values(array_map(static fn(array $item): string => (string) $item['name'], $salvaged));
                    $message = count($names) === 1
                        ? sprintf('Added %s to Nextcloud', $names[0])
                        : sprintf('Added %d files to Nextcloud', count($names));
                    $this->notifyDownload($message, $targetPath);
                    return [
                        'message' => $message,
                        'file' => $names[0] ?? '',
                        'files' => $names,
                        'path' => $targetPath,
                        'warning' => (string) $resp['error'],
                    ];
                }
                $this->mediaImporter->cleanupWorkspace($workspace);
            } catch (\Throwable $e) {
                $this->logger->error(
                    'yt-dlp failed and MediaFetch could not salvage all completed files: ' . $e->getMessage(),
                    ['app' => 'mediafetch', 'workspace' => $workspace, 'user' => $this->uid]
                );
            }

            $this->notifyDownload('Download failed: ' . (string) $resp['error'], $targetPath);
            return $resp;
        }

        try {
            $remaining = $this->mediaImporter->importWorkspace(
                $this->uid,
                $workspace,
                $targetPath,
                $alreadyImportedSources
            );

            $imported = array_merge(array_values($directImported), $remaining);
            $yt->markImported($imported);
            $this->mediaImporter->cleanupWorkspace($workspace);
        } catch (\Throwable $e) {
            $yt->markImportFailed();
            $this->logger->error(
                'yt-dlp download completed but Nextcloud import failed: ' . $e->getMessage(),
                ['app' => 'mediafetch', 'workspace' => $workspace, 'user' => $this->uid]
            );
            return ['error' => 'Download finished, but MediaFetch could not add all files to Nextcloud. The temporary download was kept for recovery.'];
        }

        if ($directImportFailed) {
            $this->logger->warning(
                'One or more immediate yt-dlp imports failed but were recovered by the final workspace import.',
                ['app' => 'mediafetch', 'user' => $this->uid]
            );
        }

        if ($imported === []) {
            return $resp;
        }

        $names = array_values(array_map(static fn(array $item): string => (string) $item['name'], $imported));
        $message = count($names) === 1
            ? sprintf('Added %s to Nextcloud', $names[0])
            : sprintf('Added %d files to Nextcloud', count($names));
        $this->notifyDownload($message, $targetPath);
        return [
            'message' => $message,
            'file' => $names[0] ?? '',
            'files' => $names,
            'path' => $targetPath,
        ];
    }

    private function downloadUrlSite($url)
    {
        $yt = $this->ytdl;
        if ($data = $yt->forceIPV4()->getDownloadUrl($url)) {
            return $this->_download($data['url'], $data['filename'] ?? null);
        }
        return ['error' => $this->l10n->t("failed to get any url!")];
    }

    /**
     * @NoAdminRequired
     */
    public function Delete(?string $gid = null)
    {
        $gid = $gid ?? $this->request->getParam('gid');
        if (!$gid) {
            return new JSONResponse(['error' => "no gid value is received!"]);
        }

        $row = $this->dbconn->getByGid($gid);
        if (!$row || !isset($row['data'])) {
            return new JSONResponse(['error' => sprintf("%s was not found in database!", $gid)]);
        }

        $data = $this->dbconn->getExtra($row['data']);
        if (!is_array($data)) {
            $data = [];
        }

        $status = (int) ($row['status'] ?? Helper::STATUS['ACTIVE']);
        $isRunningStatus = in_array($status, [Helper::STATUS['ACTIVE'], Helper::STATUS['WAITING']], true);

        if ($isRunningStatus) {
            if (empty($data['pid'])) {
                return new JSONResponse(['error' => 'The yt-dlp process is still starting. Please try cancelling again in a moment.']);
            }

            $pid = (int) $data['pid'];
            if (Helper::isRunning($pid) && !Helper::stop($pid)) {
                return new JSONResponse(['error' => sprintf('Failed to terminate yt-dlp process %d.', $pid)]);
            }

            $this->dbconn->updateStatus($gid, Helper::STATUS['ERROR']);
            return new JSONResponse(['message' => $this->l10n->t('Download cancelled')]);
        }

        $deleted = $this->dbconn->deleteByGid($gid);
        return new JSONResponse([
            'message' => $deleted ? $this->l10n->t('Entry removed') : $this->l10n->t('Nothing deleted'),
        ]);
    }

    /**
     * @NoAdminRequired
     */
    public function Redownload(?string $gid = null)
    {
        $gid = $gid ?? $this->request->getParam('gid');
        if (!$gid) {
            return new JSONResponse(['error' => "no gid value is received!"]);
        }
        $row = $this->dbconn->getByGid($gid);
        if (!$row || !isset($row['data'])) {
            return new JSONResponse(['error' => sprintf("%s was not found in database!", $gid)]);
        }
        $data = $this->dbconn->getExtra($row["data"]);
        if (!is_array($data) || empty($data['link'])) {
            return new JSONResponse(['error' => "no link"]);
        }

        // Re-download with the same profile/preset rather than silently
        // reverting to the user's current personal defaults.
        $profileId = (string) ($data['profile'] ?? '');
        $targetPath = (string) ($data['path'] ?? Helper::getDownloadDir());
        if ($profileId !== '' && $profileId !== 'personal') {
            $profile = DownloadProfiles::get($this->uid, $profileId);
            if ($profile !== null) {
                $applied = DownloadProfiles::apply((new Settings($this->uid))->getYtdl(), $profile);
                $this->ytdl->applyDownloadSettings($applied['settings']);
                $this->ytdl->setChapterOutput($applied['chapter_template'], $applied['subfolder']);
                $this->ytdl->setKeepOriginal($applied['keep_original']);
                $this->ytdl->audioOnly = $applied['media'] === 'audio';
                $this->ytdl->audioFormat = $applied['profile']['audio_format'];
                $this->ytdl->videoFormat = null;
                $this->ytdl->downloadProfile = $profileId;
                $deleteOriginal = $applied['split_chapters']
                    && !$applied['keep_original']
                    && $applied['subfolder'] !== '';
                $layout = [
                    'both' => $applied['media'] === 'both',
                    'separate' => $applied['media'] === 'both' && $applied['media_layout'] === 'separate',
                    'split_chapters' => $applied['split_chapters'],
                    'audio_subfolder' => $applied['audio_subfolder'],
                    'video_subfolder' => $applied['video_subfolder'],
                ];
                return new JSONResponse($this->executeYtdlDownload($this->ytdl, (string) $data['link'], $targetPath, $profileId, $deleteOriginal, $layout));
            }
        }

        $preset = (string) ($data['preset'] ?? DownloadPresets::PERSONAL);
        $this->ytdl->downloadProfile = null;
        if (DownloadPresets::isValid($preset) && $preset !== DownloadPresets::PERSONAL) {
            $this->ytdl->applyDownloadPreset($preset);
        } elseif (isset($data['ext'])) {
            if (in_array($data['ext'], $this->audio_extensions, true)) {
                $this->ytdl->audioOnly = true;
                $this->ytdl->audioFormat = $data['ext'];
            } elseif (in_array($data['ext'], $this->video_extensions, true)) {
                $this->ytdl->audioOnly = false;
                $this->ytdl->videoFormat = $data['ext'];
            }
        }

        return new JSONResponse($this->executeYtdlDownload($this->ytdl, (string) $data['link'], $targetPath, null, false));
    }

    private function _download($url, $filename = null)
    {
        if (!$filename) {
            $filename = Helper::getFileName($url);
        }
        $this->aria2->setFileName($filename);
        $result = $this->aria2->download($url);

        if (!$result) {
            return ['error' => 'failed to download the file for some reason!'];
        }
        if (isset($result['error'])) {
            return $result;
        }

        $data = [
            'uid' => $this->uid,
            'gid' => $result,
            'type' => 1,
            'filename' => $filename ?? 'unknown',
            'timestamp' => time(),
            'data' => serialize(['link' => $url]),
        ];
        $this->dbconn->save($data);
        return ['message' => $filename, 'result' => $result];
    }

    private function statusLabel(int $status): string
    {
        return match ($status) {
            Helper::STATUS['PAUSED'] => $this->l10n->t('Paused'),
            Helper::STATUS['COMPLETE'] => '✅',
            Helper::STATUS['WAITING'] => $this->l10n->t('Adding to Nextcloud…'),
            Helper::STATUS['ERROR'] => $this->l10n->t('Error'),
            default => $this->l10n->t('Downloading…'),
        };
    }
}
