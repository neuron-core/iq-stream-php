<?php

declare(strict_types=1);

namespace IQStream\Tests\Support;

use RuntimeException;

/** There is no Docker to start a server with: the integration tests are skipped, rather than failed. */
final class DockerUnavailable extends RuntimeException
{
}
