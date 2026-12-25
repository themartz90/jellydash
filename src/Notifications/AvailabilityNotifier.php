<?php

declare(strict_types=1);

namespace Mk\Framework\Notifications;

use Mk\Framework\Health\WorkerStatusRepository;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Jellyfin\JellyfinLinks;

final class AvailabilityNotifier
{
    public function __construct(private readonly ?NotificationDispatcher $dispatcher = null)
    {
    }

    public function dispatch(
        WorkerStatusRepository $workers,
        JellyfinConnection $server,
        NotificationRouting $rules,
        string $pending,
        int $now,
    ): void {
        $notice = AvailabilityNotice::read($pending);
        if ($notice === null || $notice->expired($now) || !NotificationPreferences::envMasterEnabled()
            || ($rules->routes[$notice->event] ?? []) === []
            || NotificationPreferences::isQuietNow(new \DateTimeImmutable('@' . $notice->created))
            || NotificationPreferences::isQuietNow(new \DateTimeImmutable('@' . $now))) {
            $workers->replaceNotice($server, $pending, null);
            return;
        }
        if ($notice->due > $now) {
            return;
        }
        $dispatcher = ($this->dispatcher ?? new NotificationDispatcher())->forEvent($notice->event, $rules);
        if (!$dispatcher->hasAnyChannel()) {
            $workers->replaceNotice($server, $pending, null);
            return;
        }
        $claim = $notice->claim($now);
        $lease = $claim->encode();
        if (!$workers->replaceNotice($server, $pending, $lease)) {
            return;
        }
        $delivered = false;
        try {
            $translator = LocalePreference::translator();
            $name = $server->displayName($translator->text('playback.multi_primary'));
            $delivered = $dispatcher->send([
                'title' => $translator->text('settings.notify_event_' . $notice->event),
                'body' => $translator->text('settings.notify_body_' . $notice->event, ['server' => $name]),
                'tag' => 'jellydash-availability-' . $server->id,
                'url' => JellyfinLinks::scopedPath('/now-playing', $server->id, includePrimary: true),
            ]) > 0;
        } finally {
            $workers->replaceNotice($server, $lease, $delivered ? null : $claim->retry($now)?->encode());
        }
    }
}
