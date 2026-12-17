<?php

declare(strict_types=1);

namespace App\Application\Validation;

/**
 * The form fields of openapi.yaml an error can be about.
 */
enum Field: string
{
    case File = 'file';
    case Image = 'image';
    case Name = 'name';
    case MaxWidth = 'max_width';
    case MaxHeight = 'max_height';
    case Service = 'service';
    case OutputFilename = 'output_filename';

    // A field sent empty counts as not given, as an empty form field does
    public static function given(?string $value): ?string
    {
        return $value === '' ? null : $value;
    }
}
