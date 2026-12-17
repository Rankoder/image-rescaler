<?php

declare(strict_types=1);

namespace App\Application\Validation;

use App\Domain\Enums\StorageType;
use App\Domain\Interfaces\ImageLibrary;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The one validation of a resize for every entry point; reports all invalid fields at once.
 */
final readonly class ResizeRequestValidator
{
    private const int MIN_FRAME_SIDE = 40;
    private const int MAX_FRAME_SIDE = 5000;

    public function __construct(
        private ImageFileRules $fileRules,
        private FileNames $names,
        private ImageLibrary $library,
        private ValidatorInterface $validator,
    ) {}

    /**
     * @throws ValidationFailed
     */
    public function validate(ResizeInput $input): ResizeRequest
    {
        $width = $this->frameSide(Field::MaxWidth, $input->maxWidth);
        $height = $this->frameSide(Field::MaxHeight, $input->maxHeight);
        $source = $this->sourceOf($input);
        if (!$source instanceof ValidationError) {
            $source = $this->fileRules->check($source, is_int($width) ? $width : null, is_int($height) ? $height : null);
        }
        $storage = $this->storage($input->service);
        $outputFilename = $this->names->check(Field::OutputFilename, $input->outputFilename);

        ValidationFailed::throwIfAny($source, $width, $height, $storage, $outputFilename);
        assert(is_array($source) && is_int($width) && is_int($height) && $storage instanceof StorageType);
        assert(!$outputFilename instanceof ValidationError);

        [$file, $format] = $source;

        return new ResizeRequest($file->path, $file->name, $format, $width, $height, $storage, $outputFilename);
    }

    private function sourceOf(ResizeInput $input): SourceFile|ValidationError|null
    {
        $image = $input->image === '' ? null : $input->image;
        if ($image === null) {
            return $input->file;
        }
        if ($input->file !== null) {
            return new ValidationError(Field::Image, ErrorCode::ConflictsWithFile, 'Give either file or image, not both.');
        }

        // The library answers null for a name that is not a plain image of its directory
        $path = $this->library->path($image);

        return $path === null
            ? SourceFile::rejected(ErrorCode::NotFound, $image, Field::Image)
            : SourceFile::at($path, $image, Field::Image);
    }

    private function frameSide(Field $field, ?string $value): int|ValidationError
    {
        return ValidationError::firstOf($field, $this->validator->validate($value, new Sequentially([
            new NotBlank(message: sprintf('%s is required.', $field->value), payload: ErrorCode::Required),
            // A negative whole number is a number out of range, not a malformed one
            new Regex(
                pattern: '/^-?\d+\z/',
                message: sprintf('%s must be a whole number.', $field->value),
                payload: ErrorCode::NotInteger,
            ),
            new Range(
                notInRangeMessage: sprintf('%s must be between %d and %d.', $field->value, self::MIN_FRAME_SIDE, self::MAX_FRAME_SIDE),
                min: self::MIN_FRAME_SIDE,
                max: self::MAX_FRAME_SIDE,
                payload: ErrorCode::OutOfRange,
            ),
        ]))) ?? (int) $value;
    }

    private function storage(?string $value): StorageType|ValidationError
    {
        if ($value === null || $value === '') {
            return StorageType::Local;
        }

        return StorageType::tryFrom($value) ?? new ValidationError(
            Field::Service,
            ErrorCode::Unsupported,
            sprintf('service must be one of: %s.', implode(', ', array_column(StorageType::cases(), 'value'))),
        );
    }
}
