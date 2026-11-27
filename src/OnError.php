<?php

declare(strict_types=1);

namespace IQStream;

/**
 * What a publisher does with the error it gives up on.
 */
enum OnError
{
    /**
     * The error goes to the ErrorReporter, once, and the publisher goes inert: send() returns false, and the
     * agent finishes its run and saves its answer. Publishing never breaks the run.
     */
    case Report;

    /** The send() or close() that meets the error throws it, and so does every one after. */
    case Throw;
}
