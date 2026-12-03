<?php

namespace OCA\NCDownloader\Settings;

use OCA\NCDownloader\Db\Settings;
use OCA\NCDownloader\Tools\Helper;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserSession;
use OCP\Settings\ISettings;

class Personal implements ISettings
{
    private $connection;
    private $timeFactory;
    private $config;
    private $uid;
    private $isAdmin;
    private $settings;

    public function __construct(
        IDBConnection $connection,
        ITimeFactory $timeFactory,
        IConfig $config,
        IUserSession $userSession,
        IGroupManager $groupManager
    ) {
        $this->connection = $connection;
        $this->timeFactory = $timeFactory;
        $this->config = $config;

        $user = $userSession->getUser();
        $this->uid = $user ? $user->getUID() : '';
        $this->isAdmin = $this->uid !== '' && $groupManager->isAdmin($this->uid);
        $this->settings = new Settings($this->uid);
    }

    public function getForm()
    {
        $path = '/apps/mediafetch/personal/save';

        $parameters = [
            'settings' => [
                'ncd_downloader_dir' => Helper::getDownloadDir(),
                'ncd_torrents_dir' => $this->settings->get('ncd_torrents_dir'),
                'ncd_seed_ratio' => $this->settings->get('ncd_seed_ratio'),
                'ncd_seed_time_unit' => $this->settings->get('ncd_seed_time_unit'),
                'ncd_seed_time' => $this->settings->get('ncd_seed_time'),
                'ncd_stop_seeding' => $this->settings->get('ncd_stop_seeding', '0'),
                'ncd_yt_cookies' => $this->settings->get('ncd_yt_cookies', ''),
                'path' => $path,
                'disallow_aria2_settings' => Helper::getAdminSettings('disallow_aria2_settings'),
                'is_admin' => $this->isAdmin,
            ],
            'options' => [
                [
                    'label' => 'Downloads Folder',
                    'id' => 'ncd_downloader_dir',
                    'value' => Helper::getDownloadDir(),
                    'placeholder' => Helper::getDownloadDir() ?? '/downloads',
                    'path' => $path,
                ],
                [
                    'label' => 'Torrents Folder',
                    'id' => 'ncd_torrents_dir',
                    'value' => $this->settings->get('ncd_torrents_dir'),
                    'placeholder' => $this->settings->get('ncd_torrents_dir') ?? '/torrents',
                    'path' => $path,
                ],
                [
                    'label' => 'YouTube cookies file (Nextcloud path)',
                    'id' => 'ncd_yt_cookies',
                    'value' => $this->settings->get('ncd_yt_cookies', ''),
                    'placeholder' => '/cookies.txt',
                    'path' => $path,
                ],
                [
                    'label' => 'Download Proxy',
                    'id' => 'ncd_download_proxy',
                    'value' => $this->settings->get('ncd_download_proxy'),
                    'placeholder' => 'socks5://127.0.0.1:1080',
                    'path' => $path,
                ],
            ],
        ];

        return new TemplateResponse('mediafetch', 'settings/Personal', $parameters, '');
    }

    public function getSection(): string
    {
        return 'mediafetch';
    }

    public function getPriority(): int
    {
        return 100;
    }
}
