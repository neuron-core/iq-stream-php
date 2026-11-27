<?php

declare(strict_types=1);

namespace IQStream\Transport;

use const STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
use const STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

/**
 * How an `https://` server's certificate is checked. With no CA file or directory, PHP's own trust store
 * applies: the `openssl.cafile` and `openssl.capath` settings, else OpenSSL's defaults, which follow the
 * SSL_CERT_FILE and SSL_CERT_DIR environment variables.
 */
final class TlsOptions
{
    /**
     * @param bool $verifyPeer turn off only for a local server with a self-signed certificate: anyone on the path
     *                         could then read the tokens and the frames
     * @param string|null $caFile a PEM bundle of the CAs to trust, such as a company's internal CA
     * @param string|null $caPath a directory of hashed CA certificates
     */
    public function __construct(
        public readonly bool $verifyPeer = true,
        public readonly ?string $caFile = null,
        public readonly ?string $caPath = null,
    ) {
    }

    /**
     * @internal
     *
     * @return array<string, mixed> the `ssl` options of a stream context
     */
    public function contextOptions(string $peerName): array
    {
        $options = [
            'peer_name' => $peerName,
            'verify_peer' => $this->verifyPeer,
            'verify_peer_name' => $this->verifyPeer,
            'allow_self_signed' => false,
            'SNI_enabled' => true,
            'disable_compression' => true,
            // The server speaks TLS 1.2 and 1.3.
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ];
        if ($this->caFile !== null) {
            $options['cafile'] = $this->caFile;
        }
        if ($this->caPath !== null) {
            $options['capath'] = $this->caPath;
        }

        return $options;
    }
}
