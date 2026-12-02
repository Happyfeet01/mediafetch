<?php

declare(strict_types=1);

namespace OCA\NCDownloader\Notification;

use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

class Notifier implements INotifier
{
    private IFactory $l10nFactory;
    private IURLGenerator $urlGenerator;

    public function __construct(
        IFactory $l10nFactory,
        IURLGenerator $urlGenerator
    ) {
        $this->l10nFactory = $l10nFactory;
        $this->urlGenerator = $urlGenerator;
    }

    public function getID(): string
    {
        return 'mediafetch';
    }

    public function getName(): string
    {
        return $this->l10nFactory->get('mediafetch')->t('MediaFetch');
    }

    public function prepare(INotification $notification, string $languageCode): INotification
    {
        if ($notification->getApp() !== 'mediafetch') {
            throw new UnknownNotificationException();
        }

        $parameters = $notification->getSubjectParameters();
        $message = isset($parameters['message']) ? trim((string) $parameters['message']) : '';
        if ($message === '') {
            throw new UnknownNotificationException();
        }

        $notification->setParsedSubject($message);

        $link = isset($parameters['link']) ? trim((string) $parameters['link']) : '';
        if ($link !== '') {
            $notification->setLink($link);
        }

        $notification->setIcon(
            $this->urlGenerator->getAbsoluteURL(
                $this->urlGenerator->imagePath('mediafetch', 'mediafetch.svg')
            )
        );

        return $notification;
    }
}
