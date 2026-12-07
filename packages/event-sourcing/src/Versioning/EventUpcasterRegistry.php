<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Versioning;

use Futsal\Contracts\EventEnvelope;
use Futsal\Contracts\EventVersion;

final class EventUpcasterRegistry
{
    /** @var EventUpcaster[] */
    private array $upcasters = [];

    public function register(EventUpcaster $upcaster): void
    {
        $this->upcasters[] = $upcaster;
    }

    public function upcast(EventEnvelope $event): EventEnvelope
    {
        do {
            $applied = false;

            foreach ($this->upcasters as $upcaster) {
                if ($upcaster->supports($event)) {
                    $event = $upcaster->upcast($event);
                    $applied = true;
                    break;
                }
            }
        } while ($applied);

        if ($event->eventVersion !== EventVersion::CURRENT) {
            throw new UnsupportedEventVersionException(
                "Unsupported event version for {$event->eventType}:{$event->eventVersion}",
            );
        }

        return $event;
    }
}
