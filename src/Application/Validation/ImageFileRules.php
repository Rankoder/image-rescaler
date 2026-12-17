<?php

declare(strict_types=1);

namespace App\Application\Validation;

use App\Domain\Enums\ImageFormat;
use App\Domain\Interfaces\ImageInspector;
use App\Domain\ValueObjects\ImageInfo;

/**
 * The rules every source image follows, uploaded or taken from the input directory: type from the
 * content matching the extension, size and dimensions, with a frame at least the frame's size, and last
 * (it takes memory) that the whole image decodes.
 */
final readonly class ImageFileRules
{
    private const int MAX_FILE_BYTES = 5 * 1024 * 1024;
    private const int MAX_SOURCE_SIDE = 5000;

    public function __construct(private ImageInspector $inspector) {}

    /**
     * @return array{SourceFile, ImageFormat}|ValidationError
     */
    public function check(?SourceFile $file, ?int $frameWidth = null, ?int $frameHeight = null): array|ValidationError
    {
        if ($file === null) {
            return $this->missing();
        }

        $unusable = $this->unavailable($file) ?? $this->checkSize($file);
        if ($unusable !== null) {
            return $unusable;
        }

        $image = $this->inspector->inspect($file->path);
        $format = $image === null ? null : ImageFormat::tryFrom($image->mimeType);
        if ($image === null || $format === null) {
            return $this->notAnImage($file);
        }

        return $this->checkExtension($file, $format)
            ?? $this->checkDimensions($file, $image)
            ?? $this->checkFrame($file, $image, $frameWidth, $frameHeight)
            ?? ($this->inspector->decodes($file->path) ? null : $this->notDecodable($file))
            ?? [$file, $format];
    }

    private function missing(): ValidationError
    {
        return new ValidationError(Field::File, ErrorCode::Required, 'The file is required.');
    }

    private function unavailable(SourceFile $file): ?ValidationError
    {
        return $file->unavailableBecause === null
            ? null
            : $this->error($file, $file->unavailableBecause, $this->messageFor($file->unavailableBecause));
    }

    private function checkSize(SourceFile $file): ?ValidationError
    {
        $bytes = $this->inspector->sizeInBytes($file->path);

        return match (true) {
            $bytes === 0 => $this->error($file, ErrorCode::Empty, 'The file is empty.'),
            $bytes > self::MAX_FILE_BYTES => $this->error($file, ErrorCode::TooLarge, $this->messageFor(ErrorCode::TooLarge)),
            default => null,
        };
    }

    private function notAnImage(SourceFile $file): ValidationError
    {
        return $this->error($file, ErrorCode::UnsupportedType, 'The file is not a JPEG, PNG or WebP image.');
    }

    private function notDecodable(SourceFile $file): ValidationError
    {
        return $this->error($file, ErrorCode::UnsupportedType, 'The file cannot be decoded as a JPEG, PNG or WebP image.');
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

    private function error(SourceFile $file, ErrorCode $code, string $message): ValidationError
    {
        return new ValidationError($file->field, $code, $message);
    }

    private function messageFor(ErrorCode $code): string
    {
        return match ($code) {
            ErrorCode::TooLarge => 'The file is larger than 5 MB.',
            ErrorCode::NotFound => 'The image does not exist in the input directory.',
            default => 'The file cannot be read.',
        };
    }
}
