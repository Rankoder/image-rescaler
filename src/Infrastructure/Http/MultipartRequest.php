<?php

declare(strict_types=1);

namespace App\Infrastructure\Http;

use App\Application\Validation\ErrorCode;
use App\Application\Validation\Field;
use App\Application\Validation\SourceFile;
use App\Application\Validation\ValidationError;
use App\Application\Validation\ValidationFailed;
use RuntimeException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Reads a multipart/form-data request the way PHP hands it over: its fields, its file, and the problems of either.
 */
final readonly class MultipartRequest
{
    public function __construct(
        private Request $request,
        private int $postMaxSize,
    ) {}

    /**
     * @throws BadRequestHttpException when the form cannot be read at all
     * @throws ValidationFailed when the server dropped the request for its size
     */
    public function assertReadable(): void
    {
        $this->assertMultipart();
        $this->assertWithinPostLimit();
        $this->assertFullyUploaded();
    }

    public function field(string $name): ?string
    {
        // get() throws on an array, where a field sent as an array has to come back as a missing one
        $value = $this->request->request->all()[$name] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * @throws RuntimeException when the server could not keep the uploaded file
     */
    public function file(): ?SourceFile
    {
        $file = $this->uploadedFile();
        if ($file === null) {
            return null;
        }
        $name = $file->getClientOriginalName();

        return match ($file->getError()) {
            UPLOAD_ERR_OK => SourceFile::at($file->getPathname(), $name),
            UPLOAD_ERR_NO_FILE => null,
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => SourceFile::rejected(ErrorCode::TooLarge, $name, Field::File),
            default => throw new RuntimeException('The uploaded file could not be stored on the server.'),
        };
    }

    /**
     * @throws BadRequestHttpException
     */
    private function assertMultipart(): void
    {
        if (!str_starts_with(strtolower((string) $this->request->headers->get('Content-Type')), 'multipart/form-data')) {
            throw new BadRequestHttpException('The request must be multipart/form-data.');
        }
    }

    /**
     * PHP drops the whole body of a request over post_max_size and only logs a warning.
     *
     * @throws ValidationFailed
     */
    private function assertWithinPostLimit(): void
    {
        if ($this->postMaxSize > 0 && (int) $this->request->headers->get('Content-Length') > $this->postMaxSize) {
            throw new ValidationFailed([
                new ValidationError(Field::File, ErrorCode::TooLarge, 'The request is larger than the server accepts.'),
            ]);
        }
    }

    /**
     * @throws BadRequestHttpException
     */
    private function assertFullyUploaded(): void
    {
        if ($this->uploadedFile()?->getError() === UPLOAD_ERR_PARTIAL) {
            throw new BadRequestHttpException('The file was only partly uploaded.');
        }
    }

    private function uploadedFile(): ?UploadedFile
    {
        $file = $this->request->files->get('file');

        return $file instanceof UploadedFile ? $file : null;
    }
}
