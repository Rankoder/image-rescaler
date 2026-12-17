<?php

declare(strict_types=1);

namespace Tests\Contract;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AppTestCase;
use Tests\Support\HttpTestHelpers;

final class EndpointsContractTest extends AppTestCase
{
    use HttpTestHelpers;

    /**
     * @return iterable<string, array{string, string, string, int, array<string, string>}>
     */
    public static function answers(): iterable
    {
        yield 'health' => ['GET', '/health', 'get', 200, ['Cache-Control' => 'no-store, private']];
        yield 'a method the route does not take' => ['PUT', '/upload', 'post', 405, ['Allow' => 'GET, POST, HEAD']];
    }

    /**
     * @param string $operation the method of the operation in openapi.yaml that the path belongs to
     * @param array<string, string> $headers
     */
    #[DataProvider('answers')]
    public function testAnswersAsTheContractSays(string $method, string $path, string $operation, int $status, array $headers): void
    {
        $response = $this->handle(self::request($method, $path));

        $this->assertMatchesContract($operation, $path, $response);
        $this->assertSame($status, $response->getStatusCode());
        foreach ($headers as $name => $value) {
            $this->assertSame($value, $this->header($response, $name));
        }
    }
}
