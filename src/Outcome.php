<?php

declare(strict_types=1);

namespace IQStream;

/**
 * How a stream closed: `End` when the answer finished, `Fail` when it did not.
 */
enum Outcome: string
{
    case End = 'end';
    case Fail = 'fail';
}
