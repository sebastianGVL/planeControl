<?php

namespace Tests\Unit\Fakes;

use App\Domain\State\AuditEvent;
use App\Domain\State\AuditWriter;

final class InMemoryAuditWriter implements AuditWriter
{
    public array $events = [];

    public function record(AuditEvent $event): void
    {
        $this->events[] = $event;
    }
}
