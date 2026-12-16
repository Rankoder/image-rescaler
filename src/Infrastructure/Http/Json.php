<?php

declare(strict_types=1);

namespace App\Infrastructure\Http;

use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * The JSON response of every endpoint. Slashes stay unescaped, so a URL in a body can be copied as it is.
 */
final class Json
{
    /**
     * @param array<string, mixed> $body
     */
    public static function response(int $status, array $body): JsonResponse
    {
        return new JsonResponse(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $status, [], true);
    }
}
