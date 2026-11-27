<?php

declare(strict_types=1);

namespace IQStream;

/**
 * What a stream token allows. The scope is part of what the signature covers, so a token of one scope
 * never passes for the other.
 */
enum Scope: string
{
    case Publish = 'pub';
    case Subscribe = 'sub';
}
