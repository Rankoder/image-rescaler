<?php

declare(strict_types=1);

namespace App\Infrastructure\Controllers;

use App\Application\Services\ResizeAndStoreImage;
use App\Application\Validation\Field;
use App\Application\Validation\ResizeInput;
use App\Infrastructure\Http\Json;
use App\Infrastructure\Http\MultipartRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * POST /upload: the resize use case over HTTP.
 */
#[AsController]
final readonly class ImageController
{
    public function __construct(private ResizeAndStoreImage $resizeAndStoreImage) {}

    #[Route('/upload', name: 'upload', methods: ['POST'])]
    public function upload(MultipartRequest $form): JsonResponse
    {
        $stored = $this->resizeAndStoreImage->handle(new ResizeInput(
            file: $form->file(),
            maxWidth: $form->field(Field::MaxWidth),
            maxHeight: $form->field(Field::MaxHeight),
            service: $form->field(Field::Service),
            outputFilename: $form->field(Field::OutputFilename),
            image: $form->field(Field::Image),
        ));

        return Json::response(200, ['status' => 'success', 'path' => $stored->storedName, 'url' => $stored->url]);
    }
}
