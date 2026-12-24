<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Service\AppVersion;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * En-tête de réponse X-CodeSearch-Version: <version> sur toutes les
 * réponses HTTP (page de statut, API, badges, widget…).
 *
 * La version vient d'AppVersion (source de vérité : info.version dans
 * config/openapi.php, synchronisée avec CHANGELOG.md à chaque release).
 */
final class VersionHeaderSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly AppVersion $appVersion,
    ) {
    }

    /** @return array<string, list<array{method: string, priority: int}>> */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => [['onResponse', -128]],
        ];
    }

    public function onResponse(ResponseEvent $event): void
    {
        $event->getResponse()->headers->set('X-CodeSearch-Version', $this->appVersion->version());
    }
}
