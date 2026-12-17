<?php

declare(strict_types=1);

namespace App\Application\Validation;

use App\Domain\Enums\ImageFormat;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * File names of the service: the name a client chooses (letters, digits, - and _, up to 100 characters),
 * the plain name of an image in the input directory (the same characters and spaces, an image extension in
 * any case), and the name a resized image is stored under.
 */
final readonly class FileNames
{
    private const int MAX_LENGTH = 100;
    private const array POLISH_TO_ASCII = [
        'ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z',
        'Ą' => 'A', 'Ć' => 'C', 'Ę' => 'E', 'Ł' => 'L', 'Ń' => 'N', 'Ó' => 'O', 'Ś' => 'S', 'Ź' => 'Z', 'Ż' => 'Z',
    ];

    public function __construct(private ValidatorInterface $validator) {}

    /**
     * @return string|null|ValidationError null when no name is given
     */
    public function check(Field $field, ?string $value): string|ValidationError|null
    {
        if ($value === null || $value === '') {
            return null;
        }

        return ValidationError::firstOf($field, $this->validator->validate($value, new Sequentially([
            new Regex(
                pattern: '/^[A-Za-z0-9_-]+\z/',
                message: sprintf('%s may hold only letters, digits, - and _.', $field->value),
                payload: ErrorCode::InvalidCharacters,
            ),
            new Length(
                max: self::MAX_LENGTH,
                maxMessage: sprintf('%s can be at most %d characters long.', $field->value, self::MAX_LENGTH),
                payload: ErrorCode::TooLong,
            ),
        ]))) ?? $value;
    }

    public function isInputImage(string $name): bool
    {
        return preg_match($this->inputImagePattern(), $name) === 1;
    }

    public function outputFilenameFor(ResizeRequest $request): string
    {
        $baseName = $request->outputFilename
            ?? 'resized_' . $this->safeVersionOf(pathinfo($request->sourceName, PATHINFO_FILENAME)) . '_' . uniqid();

        return $baseName . '.' . $request->format->extension();
    }

    // A name taken from somewhere the client controls only loosely, such as an uploaded file's own name.
    // Polish letters become ASCII, any other character one _; a name that is not UTF-8 is replaced byte by byte.
    public function safeVersionOf(string $value): string
    {
        $ascii = strtr($value, self::POLISH_TO_ASCII);
        $replaced = preg_replace('/[^A-Za-z0-9_-]/u', '_', $ascii) ?? preg_replace('/[^A-Za-z0-9_-]/', '_', $ascii);
        $safe = substr($replaced ?? '', 0, self::MAX_LENGTH);

        return $safe === '' ? 'image' : $safe;
    }

    private function inputImagePattern(): string
    {
        // Spaces only inside the name and never a leading dot, so hidden and partial files stay out; extension in any case
        return sprintf('/^[A-Za-z0-9_-][A-Za-z0-9 _-]{0,%d}\.(%s)\z/i', self::MAX_LENGTH - 1, implode('|', ImageFormat::allExtensions()));
    }
}
