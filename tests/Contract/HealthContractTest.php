<?php

declare(strict_types=1);

namespace Tests\Contract;

use PHPUnit\Framework\TestCase;
use Tests\Support\TestFiles;
use Tests\Support\Wiring;

final class HealthContractTest extends TestCase
{
    use MatchesContract;

    private TestFiles $files;
    private Wiring $wiring;

    protected function setUp(): void
    {
        $this->files = new TestFiles();
        $this->wiring = Wiring::forDirectory($this->files->directory());
    }

    protected function tearDown(): void
    {
        $this->files->remove();
    }

    public function testHealthAnswersAsTheContractSays(): void
    {
        $response = $this->wiring->httpKernel()->handle(self::request('GET', '/health'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('no-store, private', $this->header($response, 'Cache-Control'));
        $this->assertMatchesContract('get', '/health', $response);
    }
}
