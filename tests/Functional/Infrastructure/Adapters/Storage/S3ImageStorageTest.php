<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure\Adapters\Storage;

use App\Infrastructure\Adapters\Storage\S3ImageStorage;
use Aws\Command;
use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\S3Client;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\AppTestCase;

final class S3ImageStorageTest extends AppTestCase
{
    private MockHandler $responses;
    private S3ImageStorage $service;

    /** @var list<mixed> */
    private array $puts = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->responses = new MockHandler();
        $client = new S3Client([
            'version' => 'latest',
            'region' => 'eu-central-1',
            'credentials' => ['key' => 'test-access-key-id', 'secret' => 'test-secret-access-key'],
            'retries' => 0,
            'handler' => $this->responses,
        ]);
        $this->service = new S3ImageStorage($client, 'images', 'eu-central-1');
    }

    /**
     * @return iterable<string, array{list<int>, string}>
     */
    public static function puts(): iterable
    {
        yield 'free key' => [[200], 'thumb_v1.jpg'];
        yield 'taken key moves on to the next version' => [[412, 200], 'thumb_v2.jpg'];
    }

    /**
     * @param list<int> $statuses the answer to each put, in turn
     */
    #[DataProvider('puts')]
    public function testPutsOnlyIfTheKeyIsFreeUnderTheFirstFreeVersion(array $statuses, string $stored): void
    {
        $this->responses->append(...array_map($this->put(...), $statuses));

        $this->assertSame($stored, $this->service->upload($this->files->add('thumb.jpg', 'image'), 'thumb.jpg'));
        $this->assertSame(
            array_map(static fn(int $version): array => ['Bucket' => 'images', 'Key' => "thumb_v{$version}.jpg", 'IfNoneMatch' => '*'], range(1, count($statuses))),
            $this->puts,
        );
    }

    public function testAnyOtherFailureIsReportedWithTheCause(): void
    {
        $source = $this->files->add('thumb.jpg', 'image');
        $failure = $this->failure(403);
        $this->responses->append($failure);

        try {
            $this->service->upload($source, 'thumb.jpg');
            $this->fail('The upload did not fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception->getPrevious());
        }
    }

    /**
     * Records the put the service sends and answers it with the given status: 200 stores, anything else fails.
     */
    private function put(int $status): callable
    {
        return function (CommandInterface $command) use ($status): Result|AwsException {
            $this->puts[] = ['Bucket' => $command['Bucket'], 'Key' => $command['Key'], 'IfNoneMatch' => $command['IfNoneMatch']];

            return $status === 200 ? new Result() : $this->failure($status, $command);
        };
    }

    private function failure(int $status, ?CommandInterface $command = null): AwsException
    {
        return new AwsException("HTTP {$status}", $command ?? new Command('PutObject'), ['response' => new Response($status)]);
    }
}
