<?php

namespace App\Domain\Reconciler;

enum TickOutcome: string
{
    /** Desired == Applied; no gateway call made. */
    case NoOp = 'no_op';

    /** Gateway call succeeded; applied_state updated. */
    case Applied = 'applied';

    /** Gateway call failed; requeued with backoff. */
    case Failed = 'failed';
}
