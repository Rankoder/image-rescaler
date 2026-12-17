<?php

declare(strict_types=1);

namespace App\Infrastructure\Controllers;

use App\Application\Services\InputImages;
use App\Application\Validation\Field;
use App\Infrastructure\Http\Json;
use App\Infrastructure\Http\MultipartRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * GET /images and POST /images: the input directory over HTTP.
 */
#[AsController]
final readonly class ImagesController
{
    public function __construct(private InputImages $inputImages) {}

    #[Route('/images', name: 'images_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return Json::response(200, ['images' => $this->inputImages->list()]);
    }

    #[Route('/images', name: 'images_add', methods: ['POST'])]
    public function add(MultipartRequest $form): JsonResponse
    {
        $name = $this->inputImages->add($form->file(), $form->field(Field::Name));

        return Json::response(201, ['status' => 'success', 'name' => $name]);
    }
}
