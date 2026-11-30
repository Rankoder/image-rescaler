<?php

declare(strict_types=1);

namespace App\Infrastructure\Controllers;

use App\Infrastructure\Http\JsonResponses;
use Psr\Http\Message\ResponseInterface;

final readonly class HealthController
{
    public function __construct(private JsonResponses $responses) {}

    public function check(): ResponseInterface
    {
        return $this->responses->json(200, ['status' => 'ok'])
            ->withHeader('Cache-Control', 'no-store');
    }
}
