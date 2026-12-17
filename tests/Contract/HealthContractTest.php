<?php

declare(strict_types=1);

namespace Tests\Contract;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** GET /health against openapi.yaml. */
final class HealthContractTest extends KernelTestCase
{
    use MatchesContract;

    public function testHealthAnswersAsTheContractSays(): void
    {
        $response = self::bootKernel()->handle(self::request('GET', '/health'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('no-store, private', $this->header($response, 'Cache-Control'));
        $this->assertMatchesContract('get', '/health', $response);
    }
}
