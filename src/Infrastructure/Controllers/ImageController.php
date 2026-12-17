<?php

declare(strict_types=1);

namespace App\Infrastructure\Controllers;

use App\Application\Services\ResizeAndStoreImage;
use App\Application\Validation\ResizeInput;
use App\Infrastructure\Http\Json;
use App\Infrastructure\Http\MultipartRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class ImageController
{
    public function __construct(
        private ResizeAndStoreImage $resizeAndStoreImage,
        private int $postMaxSize,
    ) {}

    #[Route('/upload', name: 'upload', methods: ['POST'])]
    public function upload(Request $request): JsonResponse
    {
        $form = new MultipartRequest($request, $this->postMaxSize);
        $form->assertReadable();

        $stored = $this->resizeAndStoreImage->handle(new ResizeInput(
            $form->file(),
            $form->field('max_width'),
            $form->field('max_height'),
            $form->field('service'),
            $form->field('output_filename'),
            $form->field('image'),
        ));

        return Json::response(200, ['status' => 'success', 'path' => $stored->storedName, 'url' => $stored->url]);
    }
}
