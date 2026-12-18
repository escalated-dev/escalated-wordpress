<?php

namespace Escalated\Mail;

final class SesStorage
{
    private const MAX_BYTES = 40 * 1024 * 1024;

    private const EMPTY_PAYLOAD_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    public function __construct(
        private string $region,
        private string $accessKey,
        private string $secretKey,
        private ?string $sessionToken = null,
    ) {}

    /** Only call after authentication of the inbound notification. */
    public static function read(array $action): ?string
    {
        $bucket = getenv('ESCALATED_SES_S3_BUCKET');
        if ('S3' !== ($action['type'] ?? null) || ! $bucket || ($action['bucketName'] ?? null) !== $bucket) {
            return null;
        }

        $key = $action['objectKey'] ?? null;
        $region = getenv('ESCALATED_SES_S3_REGION') ?: getenv('ESCALATED_SES_REGION') ?: 'us-east-1';
        $id = getenv('ESCALATED_SES_S3_KEY') ?: getenv('AWS_ACCESS_KEY_ID');
        $secret = getenv('ESCALATED_SES_S3_SECRET') ?: getenv('AWS_SECRET_ACCESS_KEY');
        $token = getenv('ESCALATED_SES_S3_SESSION_TOKEN') ?: getenv('AWS_SESSION_TOKEN') ?: null;
        if (! $id || ! $secret || ! is_string($key) || $key === ''
            || ! preg_match('/^[a-z0-9-]+$/D', $region) || ! preg_match('/^[a-z0-9][a-z0-9.-]*[a-z0-9]$/D', $bucket)
            || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $key) || preg_match('/[\r\n]/', $id.($token ?? ''))) {
            throw new \RuntimeException('Invalid SES S3 configuration or object key.');
        }

        $reader = new self($region, $id, $secret, $token);
        [$host, $path] = $reader->location($bucket, $key);
        $headers = $reader->signedHeaders('GET', $host, $path, new \DateTimeImmutable);
        unset($headers['host']);
        $headers['accept-encoding'] = 'identity';

        return self::download('https://'.$host.$path, $headers);
    }

    private static function download(string $url, array $headers): string
    {
        $response = wp_safe_remote_get($url, [
            'headers' => $headers,
            'timeout' => 30,
            'sslverify' => true,
            'redirection' => 0,
            'decompress' => false,
            'limit_response_size' => self::MAX_BYTES + 1,
        ]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            throw new \RuntimeException('Failed to read SES S3 message.');
        }

        $raw = wp_remote_retrieve_body($response);
        $length = wp_remote_retrieve_header($response, 'content-length');
        if ($raw === '' || strlen($raw) > self::MAX_BYTES || ($length !== '' && (int) $length !== strlen($raw))) {
            throw new \RuntimeException('Invalid SES S3 message size.');
        }

        return $raw;
    }

    /**
     * Host and canonical path for an object. Virtual-hosted style, except
     * for bucket names with dots, which the S3 TLS certificate does not
     * cover and which therefore use path style.
     *
     * @return array{0: string, 1: string}
     */
    private function location(string $bucket, string $key): array
    {
        $encodedKey = implode('/', array_map('rawurlencode', explode('/', $key)));

        return str_contains($bucket, '.')
            ? ["s3.{$this->region}.amazonaws.com", '/'.rawurlencode($bucket).'/'.$encodedKey]
            : ["{$bucket}.s3.{$this->region}.amazonaws.com", '/'.$encodedKey];
    }

    /**
     * The request headers, including Authorization, for an unsigned-body
     * request (GET) under AWS Signature Version 4.
     *
     * @param  array<string, string>  $extraHeaders  Further headers to sign, e.g. Range.
     * @return array<string, string> Lower-cased header names.
     */
    private function signedHeaders(string $method, string $host, string $path, \DateTimeInterface $now, array $extraHeaders = []): array
    {
        $amzDate = gmdate('Ymd\THis\Z', $now->getTimestamp());
        $date = substr($amzDate, 0, 8);

        $headers = array_change_key_case($extraHeaders, CASE_LOWER) + [
            'host' => $host,
            'x-amz-content-sha256' => self::EMPTY_PAYLOAD_HASH,
            'x-amz-date' => $amzDate,
        ];
        if ($this->sessionToken !== null) {
            $headers['x-amz-security-token'] = $this->sessionToken;
        }
        ksort($headers);

        $canonicalHeaders = '';
        foreach ($headers as $name => $value) {
            $canonicalHeaders .= $name.':'.trim((string) preg_replace('/\s+/', ' ', $value))."\n";
        }
        $signedHeaderNames = implode(';', array_keys($headers));

        $canonicalRequest = implode("\n", [
            $method, $path, '', $canonicalHeaders, $signedHeaderNames, self::EMPTY_PAYLOAD_HASH,
        ]);

        $scope = "{$date}/{$this->region}/s3/aws4_request";
        $stringToSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonicalRequest)]);

        $signingKey = hash_hmac('sha256', 'aws4_request',
            hash_hmac('sha256', 's3',
                hash_hmac('sha256', $this->region,
                    hash_hmac('sha256', $date, 'AWS4'.$this->secretKey, true), true), true), true);

        $headers['authorization'] = sprintf(
            'AWS4-HMAC-SHA256 Credential=%s/%s,SignedHeaders=%s,Signature=%s',
            $this->accessKey, $scope, $signedHeaderNames, hash_hmac('sha256', $stringToSign, $signingKey),
        );

        return $headers;
    }
}
