<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapters\Storage;

use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use RuntimeException;

/**
 * Objects in one S3 bucket, keyed by the stored name; the URL is the object's virtual-hosted-style address.
 */
final readonly class S3ImageStorage extends VersionedImageStorage
{
    public function __construct(
        private S3Client $client,
        private string $bucket,
        private string $region,
    ) {}

    public function publicUrlFor(string $storedName): string
    {
        return sprintf('https://%s.s3.%s.amazonaws.com/%s', $this->bucket, $this->region, $storedName);
    }

    protected function createIfAbsent(string $sourcePath, string $destinationFilename): bool
    {
        try {
            $this->client->putObject([
                'Bucket' => $this->bucket,
                'Key' => $destinationFilename,
                'SourceFile' => $sourcePath,
                // S3 refuses the put with 412 when the key exists, so the check and the write are one step
                'IfNoneMatch' => '*',
            ]);

            return true;
        } catch (AwsException $e) {
            if ($e->getStatusCode() === 412) {
                return false;
            }

            throw new RuntimeException('Failed to upload file to S3: ' . $e->getMessage(), (int) $e->getCode(), $e);
        }
    }
}
