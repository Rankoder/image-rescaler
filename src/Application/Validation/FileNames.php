<?php

declare(strict_types=1);

namespace App\Application\Validation;

use App\Domain\Enums\ImageFormat;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The name rules of the service: names a client chooses, plain names of input images, and the names images are added
 * and stored under, before the storage adds its `_v<n>` suffix. The names GET /files/{name} serves are FindStoredFile's.
 * Patterns and lengths are those of openapi.yaml.
 */
final readonly class FileNames
{
    // The characters of every name the service gives or accepts, as a regex character-class body
    public const string SAFE_CHARACTERS = 'A-Za-z0-9_-';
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
        $value = Field::given($value);
        if ($value === null) {
            return null;
        }

        return ValidationError::firstOf($field, $this->validator->validate($value, new Sequentially([
            new Regex(
                pattern: '/^[' . self::SAFE_CHARACTERS . ']+\z/',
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

    public function inputFilenameFor(CheckedImage $image, ?string $chosenName): string
    {
        return $this->withExtension($chosenName ?? $this->safeBaseNameOf($image->file->name), $image->format);
    }

    public function outputFilenameFor(ResizeRequest $request): string
    {
        return $this->withExtension(
            $request->outputFilename ?? 'resized_' . $this->safeBaseNameOf($request->sourceName) . '_' . uniqid(),
            $request->format,
        );
    }

    private function withExtension(string $baseName, ImageFormat $format): string
    {
        return $baseName . '.' . $format->extension();
    }

    // For a name the client controls only loosely, such as an uploaded file's own name. Polish letters become ASCII,
    // any other character one _; a name that is not UTF-8 is replaced byte by byte.
    private function safeBaseNameOf(string $filename): string
    {
        $ascii = strtr(pathinfo($filename, PATHINFO_FILENAME), self::POLISH_TO_ASCII);
        $unsafe = '/[^' . self::SAFE_CHARACTERS . ']/';
        $replaced = preg_replace($unsafe . 'u', '_', $ascii) ?? preg_replace($unsafe, '_', $ascii);
        $safe = substr($replaced ?? '', 0, self::MAX_LENGTH);

        return $safe === '' ? 'image' : $safe;
    }

    private function inputImagePattern(): string
    {
        // Spaces only inside the name and never a leading dot, so hidden and partial files stay out; extension in any case
        return sprintf(
            '/^[%1$s][ %1$s]{0,%2$d}\.(%3$s)\z/i',
            self::SAFE_CHARACTERS,
            self::MAX_LENGTH - 1,
            implode('|', ImageFormat::allExtensions()),
        );
    }
}
