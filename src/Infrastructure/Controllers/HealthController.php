<?php

declare(strict_types=1);

namespace App\Infrastructure\Controllers;

use App\Infrastructure\Http\Json;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class HealthController
{
    #[Route('/health', name: 'health', methods: ['GET'])]
    public function check(): JsonResponse
    {
        $response = Json::response(200, ['status' => 'ok']);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
