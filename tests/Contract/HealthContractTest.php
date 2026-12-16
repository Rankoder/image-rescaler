<?php

declare(strict_types=1);

namespace Tests\Contract;

use Nyholm\Psr7\ServerRequest;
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
        $response = $this->wiring->httpKernel()->handle(new ServerRequest('GET', '/health'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('no-store, private', $response->getHeaderLine('Cache-Control'));
        $this->assertMatchesContract('get', '/health', $response);
    }
}
