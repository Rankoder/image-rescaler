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
 *
 * Two shapes PHP hands over that the rules do not expect:
 * - A field sent as an array (`service[]=s3`) is read as the text `[]`. The rule of that field rejects the text with the
 *   code it gives any bad value: `ResizeRequestValidator` for the upload fields, `FileNames` for `name` on `POST /images`.
 *   So the field is never silently dropped. A file sent as an array (`file[]`) is still missing.
 * - Without a Content-Length header (a chunked upload), a file over upload_max_filesize is reported alone, even when
 *   the other fields arrived and are wrong. When the
 *   whole chunked body is over post_max_size, PHP drops the fields sent after the file, and then they would be called
 *   missing. The rule covers every such file, whatever its size, because the two cases cannot be told apart here.
 *   With a Content-Length under post_max_size, PHP keeps every field and they are checked as usual. Above post_max_size
 *   PHP drops the whole body; assertWithinPostLimit() reports that case.
 */
final readonly class MultipartRequest
{
    public function __construct(
        private Request $request,
        private int $postMaxSize,
    ) {}

    /**
     * @throws BadRequestHttpException when the form cannot be read at all
     * @throws ValidationFailed when the request is larger than post_max_size, or a chunked request carries a file over
     *                          upload_max_filesize; a larger file with a Content-Length comes back from file() instead
     */
    public function assertReadable(): void
    {
        $this->assertMultipart();
        $this->assertWithinPostLimit();
        $this->assertChunkedOversizeIsAlone();
        $this->assertFullyUploaded();
    }

    public function field(string $name): ?string
    {
        // $request->request->get() throws on an array, so read the bag as a plain array
        $value = $this->request->request->all()[$name] ?? null;

        if (is_array($value)) {
            return '[]';
        }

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
     * Without Content-Length, PHP may have dropped the fields sent after the file, which happens once the whole chunked body
     * is over post_max_size. An oversized file is then reported alone, whatever the size of the body.
     *
     * @throws ValidationFailed
     */
    private function assertChunkedOversizeIsAlone(): void
    {
        if ($this->request->headers->has('Content-Length')) {
            return;
        }

        if ($this->uploadedFile()?->getError() === UPLOAD_ERR_INI_SIZE) {
            throw new ValidationFailed([
                new ValidationError(Field::File, ErrorCode::TooLarge, 'The file is larger than the server accepts.'),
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
