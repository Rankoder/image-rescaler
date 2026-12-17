<?php

declare(strict_types=1);

namespace App\Domain\Enums;

/**
 * The storages an image can go to. The values are the `service` field of openapi.yaml and the keys of the storage
 * registry in config/services.yaml.
 */
enum StorageType: string
{
    case Local = 'local';
    case S3 = 's3';
    case Dropbox = 'dropbox';
}
