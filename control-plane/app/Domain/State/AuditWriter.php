<?php

namespace App\Domain\State;

interface AuditWriter
{
    /**
     * Non-blocking record (§10.2). MUST NOT do I/O on the hot path —
     * implementations buffer in-process and flush asynchronously.
     */
    public function record(AuditEvent $event): void;
}
