<?php

declare(strict_types=1);

namespace App\Application\Validation;

use App\Domain\Enums\ImageFormat;
use App\Domain\Interfaces\ImageInspector;
use App\Domain\ValueObjects\ImageInfo;

/**
 * The rules every source image follows, uploaded or taken from the input directory; the first broken one is the error.
 */
final readonly class ImageFileRules
{
    private const int MAX_FILE_MEGABYTES = 5;
    private const int MAX_FILE_BYTES = self::MAX_FILE_MEGABYTES * 1024 * 1024;
    private const int MAX_SOURCE_SIDE = 5000;

    public function __construct(private ImageInspector $inspector) {}

    public function check(?SourceFile $file, ?int $frameWidth = null, ?int $frameHeight = null): CheckedImage|ValidationError
    {
        return match (true) {
            $file === null => new ValidationError(Field::File, ErrorCode::Required, 'The file is required.'),
            $file->tooLarge => $this->tooLarge($file),
            default => $this->checkSize($file) ?? $this->checkContent($file, $frameWidth, $frameHeight),
        };
    }

    private function checkSize(SourceFile $file): ?ValidationError
    {
        $bytes = $this->inspector->sizeInBytes($file->path);

        return match (true) {
            $bytes > self::MAX_FILE_BYTES => $this->tooLarge($file),
            $bytes === 0 => $this->error($file, ErrorCode::Empty, 'The file is empty.'),
            default => null,
        };
    }

    private function checkContent(SourceFile $file, ?int $frameWidth, ?int $frameHeight): CheckedImage|ValidationError
    {
        $image = $this->inspector->inspect($file->path);
        $format = ImageFormat::tryFrom($image->mimeType ?? '');
        if ($image === null || $format === null) {
            return $this->error($file, ErrorCode::UnsupportedType, sprintf('The file is not a %s image.', $this->formats()));
        }

        return $this->checkExtension($file, $format)
            ?? $this->checkDimensions($file, $image)
            ?? $this->checkFrame($file, $image, $frameWidth, $frameHeight)
            ?? $this->checkDecodes($file)
            ?? new CheckedImage($file, $format);
    }

    private function checkExtension(SourceFile $file, ImageFormat $format): ?ValidationError
    {
        $extension = strtolower(pathinfo($file->name, PATHINFO_EXTENSION));
        if (in_array($extension, $format->extensions(), true)) {
            return null;
        }

        return $this->error($file, ErrorCode::ExtensionMismatch, sprintf(
            'The file is a %s image, so its name must end with .%s.',
            $format->label(),
            implode(' or .', $format->extensions()),
        ));
    }

    private function checkDimensions(SourceFile $file, ImageInfo $image): ?ValidationError
    {
        if ($image->width <= self::MAX_SOURCE_SIDE && $image->height <= self::MAX_SOURCE_SIDE) {
            return null;
        }

        return $this->error($file, ErrorCode::DimensionsTooLarge, sprintf(
            'The image is %d × %d px; it can be at most %d × %d px.',
            $image->width,
            $image->height,
            self::MAX_SOURCE_SIDE,
            self::MAX_SOURCE_SIDE,
        ));
    }

    private function checkFrame(SourceFile $file, ImageInfo $image, ?int $frameWidth, ?int $frameHeight): ?ValidationError
    {
        if ($frameWidth === null || $frameHeight === null || ($image->width >= $frameWidth && $image->height >= $frameHeight)) {
            return null;
        }

        return $this->error($file, ErrorCode::SmallerThanFrame, sprintf(
            'The image is %d × %d px; it must be at least %d × %d px to fill the frame.',
            $image->width,
            $image->height,
            $frameWidth,
            $frameHeight,
        ));
    }

    // Last, since decoding takes memory: a valid header does not make a decodable image
    private function checkDecodes(SourceFile $file): ?ValidationError
    {
        return $this->inspector->decodes($file->path)
            ? null
            : $this->error($file, ErrorCode::UnsupportedType, sprintf('The file cannot be decoded as a %s image.', $this->formats()));
    }

    private function tooLarge(SourceFile $file): ValidationError
    {
        return $this->error($file, ErrorCode::TooLarge, sprintf('The file is larger than %d MB.', self::MAX_FILE_MEGABYTES));
    }

    // As in "JPEG, PNG or WebP"
    private function formats(): string
    {
        $labels = array_map(static fn(ImageFormat $format): string => $format->label(), ImageFormat::cases());
        $last = array_pop($labels);

        return implode(', ', $labels) . ' or ' . $last;
    }

    private function error(SourceFile $file, ErrorCode $code, string $message): ValidationError
    {
        return new ValidationError($file->field, $code, $message);
    }
}
