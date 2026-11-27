<?php

declare(strict_types=1);

namespace IQStream\Tests\Integration;

use IQStream\Credentials;
use IQStream\ServerUrl;
use IQStream\Tests\Support\DockerUnavailable;
use IQStream\Tests\Support\SelfSignedCertificate;
use IQStream\Tests\Support\TestServers;
use PHPUnit\Framework\TestCase;

/**
 * Tests against the real server, started from its Docker image (see TestServers). They are skipped only where
 * there is no Docker; any other failure to start a server fails them.
 */
abstract class IntegrationTestCase extends TestCase
{
    /** A server with the default settings. */
    protected function server(): ServerUrl
    {
        try {
            return TestServers::default();
        } catch (DockerUnavailable $unavailable) {
            $this->markTestSkipped($unavailable->getMessage());
        }
    }

    /** A server with short timeouts and small limits: a 2 s read timeout, 1 KiB frames, 8 KiB streams. */
    protected function shortServer(): ServerUrl
    {
        try {
            return TestServers::short();
        } catch (DockerUnavailable $unavailable) {
            $this->markTestSkipped($unavailable->getMessage());
        }
    }

    /** A server that answers HTTPS and HTTP/2 itself, with the certificate of certificate(). */
    protected function tlsServer(): ServerUrl
    {
        try {
            return TestServers::tls();
        } catch (DockerUnavailable $unavailable) {
            $this->markTestSkipped($unavailable->getMessage());
        }
    }

    protected function certificate(): SelfSignedCertificate
    {
        return TestServers::certificate();
    }

    protected function credentials(): Credentials
    {
        return new Credentials(TestServers::APP_KEY, TestServers::APP_SECRET);
    }
}
