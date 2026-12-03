<?php

declare(strict_types=1);

namespace App\Application\Validation;

use App\Domain\Enums\ImageFormat;

/**
 * File names of the service: the name a client chooses (letters, digits, - and _, up to 100 characters),
 * the plain name of an image in the input directory, and the name a resized image is stored under.
 */
final readonly class NameRule
{
    private const int MAX_LENGTH = 100;

    /**
     * @return string|null|ValidationError null when no name is given
     */
    public function check(Field $field, ?string $value): string|ValidationError|null
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (preg_match('/^[A-Za-z0-9_-]+\z/', $value) !== 1) {
            return new ValidationError(
                $field,
                ErrorCode::InvalidCharacters,
                sprintf('%s may hold only letters, digits, - and _.', $field->value),
            );
        }
        if (strlen($value) > self::MAX_LENGTH) {
            return new ValidationError(
                $field,
                ErrorCode::TooLong,
                sprintf('%s can be at most %d characters long.', $field->value, self::MAX_LENGTH),
            );
        }

        return $value;
    }

    // Only a plain name counts: a safe base name and the extension of a supported format
    public function isInputImage(string $name): bool
    {
        $extensions = array_merge(...array_map(
            static fn(ImageFormat $format): array => $format->extensions(),
            ImageFormat::cases(),
        ));

        return preg_match(sprintf('/^[A-Za-z0-9_-]{1,%d}\.(%s)\z/', self::MAX_LENGTH, implode('|', $extensions)), $name) === 1;
    }

    // The chosen name, or a generated one that only takes its shape from the uploaded file's name
    public function outputFilenameFor(ResizeRequest $request): string
    {
        $baseName = $request->outputFilename
            ?? 'resized_' . $this->safeVersionOf(pathinfo($request->sourceName, PATHINFO_FILENAME)) . '_' . uniqid();

        return $baseName . '.' . $request->format->extension();
    }

    // A name taken from somewhere the client controls only loosely, such as an uploaded file's own name
    public function safeVersionOf(string $value): string
    {
        $safe = substr(preg_replace('/[^A-Za-z0-9_-]/', '_', $value) ?? '', 0, self::MAX_LENGTH);

        return $safe === '' ? 'image' : $safe;
    }
}
