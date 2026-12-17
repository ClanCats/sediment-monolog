<?php

declare(strict_types=1);

namespace Sediment\Monolog;

/**
 * What became of one batch.
 *
 * @internal
 */
enum Outcome
{
    case Sent;
    /** the server will never take it */
    case Dropped;
    /** not sent now: spool it, or drop it without a spool */
    case Failed;
}
