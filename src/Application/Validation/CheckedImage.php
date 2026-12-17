<?php

declare(strict_types=1);

namespace App\Application\Validation;

use App\Domain\Enums\ImageFormat;

/**
 * A source image that passed ImageFileRules, with the format read from its content.
 */
final readonly class CheckedImage
{
    public function __construct(
        public SourceFile $file,
        public ImageFormat $format,
    ) {}
}
