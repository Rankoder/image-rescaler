<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\Validation\ErrorCode;
use App\Application\Validation\Field;
use App\Application\Validation\ImageFileRules;
use App\Application\Validation\NameRule;
use App\Application\Validation\SourceFile;
use App\Application\Validation\ValidationError;
use App\Application\Validation\ValidationFailed;
use App\Domain\Enums\ImageAddOutcome;
use App\Domain\Interfaces\ImageLibrary;
use App\Domain\Interfaces\ImageProcessor;

/**
 * The images in the input directory: listing them and adding new ones under the same rules as an upload.
 */
final readonly class InputImages
{
    private const int MAX_IMAGES = 10;

    public function __construct(
        private ImageLibrary $library,
        private ImageFileRules $fileRules,
        private NameRule $names,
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
        // Early check for the whole request; the atomic one under the directory lock is in the adapter
        $limit = count($this->library->names()) >= self::MAX_IMAGES ? $this->limitReached() : null;
        $source = $this->fileRules->check($file);
        $chosenName = $this->names->check(Field::Name, $name);
        ValidationFailed::throwIfAny($limit, $source, $chosenName);
        // The call above throws on any ValidationError, which PHPStan cannot see through its variadic parameter
        assert(is_array($source) && !$chosenName instanceof ValidationError);

        [$sourceFile, $format] = $source;
        $baseName = $chosenName ?? $this->names->safeVersionOf(pathinfo($sourceFile->name, PATHINFO_FILENAME));
        $filename = $baseName . '.' . $format->extension();

        $reencodedPath = $this->processor->reencode($sourceFile->path, $format);
        $outcome = $this->library->addWithinLimit($reencodedPath, $filename, self::MAX_IMAGES);

        if ($outcome === ImageAddOutcome::AlreadyExists) {
            throw new ValidationFailed([new ValidationError(
                Field::Name,
                ErrorCode::AlreadyExists,
                sprintf('An image named %s is in the input directory already.', $filename),
            )]);
        }

        if ($outcome === ImageAddOutcome::LimitReached) {
            throw new ValidationFailed([$this->limitReached()]);
        }

        return $filename;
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
