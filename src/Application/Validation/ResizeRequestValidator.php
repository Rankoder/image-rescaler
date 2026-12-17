<?php

declare(strict_types=1);

namespace App\Application\Validation;

use App\Domain\Enums\StorageType;
use App\Domain\Interfaces\ImageLibrary;
use Symfony\Component\Validator\Constraints\Choice;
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
        $image = $this->checkedSource($input, $width, $height);
        $storage = $this->storage($input->service);
        $outputFilename = $this->names->check(Field::OutputFilename, $input->outputFilename);

        ValidationFailed::throwIfAny($image, $width, $height, $storage, $outputFilename);
        assert($image instanceof CheckedImage && is_int($width) && is_int($height) && $storage instanceof StorageType);
        assert(!$outputFilename instanceof ValidationError);

        return new ResizeRequest($image->file->path, $image->file->name, $image->format, $width, $height, $storage, $outputFilename);
    }

    // An invalid frame side is not compared with the image
    private function checkedSource(ResizeInput $input, int|ValidationError $width, int|ValidationError $height): CheckedImage|ValidationError
    {
        $source = $this->sourceOf($input);

        return $source instanceof ValidationError
            ? $source
            : $this->fileRules->check($source, is_int($width) ? $width : null, is_int($height) ? $height : null);
    }

    private function sourceOf(ResizeInput $input): SourceFile|ValidationError|null
    {
        $image = Field::given($input->image);

        return match (true) {
            $image === null => $input->file,
            $input->file !== null => new ValidationError(Field::Image, ErrorCode::ConflictsWithFile, 'Give either file or image, not both.'),
            default => $this->inputImage($image),
        };
    }

    // The library answers null also for a name that is not a plain image of its directory
    private function inputImage(string $name): SourceFile|ValidationError
    {
        $path = $this->library->path($name);

        return $path === null
            ? new ValidationError(Field::Image, ErrorCode::NotFound, 'The image does not exist in the input directory.')
            : SourceFile::at($path, $name, Field::Image);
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
        $value = Field::given($value) ?? StorageType::Local->value;
        $services = array_column(StorageType::cases(), 'value');

        return ValidationError::firstOf(Field::Service, $this->validator->validate($value, new Choice(
            choices: $services,
            message: sprintf('service must be one of: %s.', implode(', ', $services)),
            payload: ErrorCode::Unsupported,
        ))) ?? StorageType::from($value);
    }
}
