<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\Validation\CheckedImage;
use App\Application\Validation\ErrorCode;
use App\Application\Validation\Field;
use App\Application\Validation\FileNames;
use App\Application\Validation\ImageFileRules;
use App\Application\Validation\SourceFile;
use App\Application\Validation\ValidationError;
use App\Application\Validation\ValidationFailed;
use App\Domain\Enums\ImageAddOutcome;
use App\Domain\Interfaces\ImageLibrary;
use App\Domain\Interfaces\ImageProcessor;

/**
 * The images in the input directory: listing them and adding new ones under the same rules as an upload, re-encoded
 * to drop embedded metadata. The limit on their number is the one of openapi.yaml.
 */
final readonly class InputImages
{
    private const int MAX_IMAGES = 10;

    public function __construct(
        private ImageLibrary $library,
        private ImageFileRules $fileRules,
        private FileNames $names,
        private ImageProcessor $processor,
    ) {}

    /**
     * @return list<string>
     */
    public function list(): array
    {
        return $this->library->names();
    }

    /**
     * @return string the name the image is stored under
     * @throws ValidationFailed
     */
    public function add(?SourceFile $file, ?string $name): string
    {
        $roomLeft = $this->checkRoomLeft();
        $image = $this->fileRules->check($file);
        $chosenName = $this->names->check(Field::Name, $name);
        ValidationFailed::throwIfAny($roomLeft, $image, $chosenName);
        assert($image instanceof CheckedImage && !$chosenName instanceof ValidationError);

        $filename = $this->names->inputFilenameFor($image, $chosenName);
        $reencodedPath = $this->processor->reencode($image->file->path, $image->format);
        $this->rejectUnlessAdded($this->library->addWithinLimit($reencodedPath, $filename, self::MAX_IMAGES), $filename);

        return $filename;
    }

    // The adapter checks the limit again under its lock; this check answers the whole request at once
    private function checkRoomLeft(): ?ValidationError
    {
        return count($this->library->names()) >= self::MAX_IMAGES ? $this->limitReached() : null;
    }

    /**
     * @throws ValidationFailed
     */
    private function rejectUnlessAdded(ImageAddOutcome $outcome, string $filename): void
    {
        ValidationFailed::throwIfAny(match ($outcome) {
            ImageAddOutcome::Added => null,
            ImageAddOutcome::AlreadyExists => new ValidationError(
                Field::Name,
                ErrorCode::AlreadyExists,
                sprintf('An image named %s is in the input directory already.', $filename),
            ),
            ImageAddOutcome::LimitReached => $this->limitReached(),
        });
    }

    private function limitReached(): ValidationError
    {
        return new ValidationError(
            null,
            ErrorCode::LimitReached,
            sprintf('The input directory already holds %d images.', self::MAX_IMAGES),
        );
    }
}
