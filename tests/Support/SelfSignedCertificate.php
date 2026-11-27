<?php

declare(strict_types=1);

namespace IQStream\Tests\Support;

use RuntimeException;

use function chmod;
use function file_put_contents;
use function mkdir;
use function openssl_csr_new;
use function openssl_csr_sign;
use function openssl_pkey_export;
use function openssl_pkey_new;
use function openssl_x509_export;
use function random_bytes;
use function bin2hex;
use function rmdir;
use function sys_get_temp_dir;
use function unlink;

use const OPENSSL_KEYTYPE_EC;

/**
 * A certificate for 127.0.0.1 (and host.docker.internal) that signs itself, as a company's internal CA would. It lives in a directory of its
 * own, readable by anyone, so that it can be mounted into the server's container, which runs as www-data.
 */
final class SelfSignedCertificate
{
    public readonly string $directory;

    /** The certificate: the server's TLS_CERT_FILE, and the client's CA file. */
    public readonly string $certificateFile;

    /** Its key: the server's TLS_KEY_FILE. */
    public readonly string $keyFile;

    private readonly string $configFile;

    public function __construct()
    {
        $this->directory = sys_get_temp_dir() . '/iq-stream-php-tls-' . bin2hex(random_bytes(6));
        if (!mkdir($this->directory, 0o755)) {
            throw new RuntimeException("Cannot create {$this->directory}.");
        }
        chmod($this->directory, 0o755);
        $this->certificateFile = "{$this->directory}/certificate.pem";
        $this->keyFile = "{$this->directory}/key.pem";
        $this->configFile = "{$this->directory}/openssl.cnf";

        file_put_contents($this->configFile, <<<'CNF'
            [req]
            distinguished_name = dn
            [dn]
            [v3]
            subjectAltName = IP:127.0.0.1, DNS:localhost, DNS:host.docker.internal
            basicConstraints = critical, CA:TRUE
            keyUsage = digitalSignature, keyCertSign
            CNF);
        $config = ['config' => $this->configFile, 'digest_alg' => 'sha256'];

        // Without the config: PHP 8.1 checks an EC key's length against the config's RSA default_bits.
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false) {
            throw new RuntimeException('Cannot make a key.');
        }
        $csr = openssl_csr_new(['commonName' => '127.0.0.1'], $key, $config);
        $certificate = $csr === false ? false : openssl_csr_sign($csr, null, $key, 1, ['x509_extensions' => 'v3'] + $config);
        if ($certificate === false || !openssl_x509_export($certificate, $certificatePem) || !openssl_pkey_export($key, $keyPem, null, $config)) {
            throw new RuntimeException('Cannot make a certificate.');
        }

        file_put_contents($this->certificateFile, $certificatePem);
        file_put_contents($this->keyFile, $keyPem);
        chmod($this->certificateFile, 0o644);
        chmod($this->keyFile, 0o644);
    }

    public function __destruct()
    {
        @unlink($this->certificateFile);
        @unlink($this->keyFile);
        @unlink($this->configFile);
        @rmdir($this->directory);
    }
}
