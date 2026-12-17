<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure;

use App\Domain\Enums\StorageType;
use App\Domain\Interfaces\StorageRegistry;
use App\Infrastructure\Adapters\Storage\DropboxImageStorage;
use App\Infrastructure\Adapters\Storage\LocalImageStorage;
use App\Infrastructure\Adapters\Storage\S3ImageStorage;
use Aws\Credentials\CredentialsInterface;
use Aws\S3\S3Client;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Tests\Support\AppTestCase;
use Tests\Support\TestFiles;
use Throwable;

/**
 * A row names the variables it sets and the files it writes; a *_FILE variable names its file relative to the test directory.
 */
final class ContainerTest extends AppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['AWS_ACCESS_KEY_ID_FILE', 'AWS_SECRET_ACCESS_KEY_FILE', 'DROPBOX_ACCESS_TOKEN_FILE'] as $variable) {
            unset($_ENV[$variable], $_SERVER[$variable]);
        }
    }

    /**
     * @return iterable<string, array{StorageType, class-string, 2?: array<string, string>, 3?: array<string, string>}>
     */
    public static function storages(): iterable
    {
        yield 'local' => [StorageType::Local, LocalImageStorage::class];
        yield 's3' => [StorageType::S3, S3ImageStorage::class];
        yield 'dropbox' => [StorageType::Dropbox, DropboxImageStorage::class];
        yield 'Dropbox with the token in a file and none in the variable' => [
            StorageType::Dropbox,
            DropboxImageStorage::class,
            ['DROPBOX_ACCESS_TOKEN' => '', 'DROPBOX_ACCESS_TOKEN_FILE' => 'dropbox-token'],
            ['dropbox-token' => "dropbox-secret\r\n"],
        ];
    }

    /**
     * @param class-string $adapter
     * @param array<string, string> $settings
     * @param array<string, string> $files
     */
    #[DataProvider('storages')]
    public function testRegistersAnAdapterForEveryStorageType(StorageType $type, string $adapter, array $settings = [], array $files = []): void
    {
        $this->assertInstanceOf($adapter, $this->storageRegistry($settings, $files)->get($type));
    }

    /**
     * @return iterable<string, array{StorageType, class-string<Throwable>, array<string, string>, 3?: array<string, string>}>
     */
    public static function misconfiguredStorages(): iterable
    {
        yield 'S3 without a region' => [StorageType::S3, InvalidArgumentException::class, ['AWS_REGION' => '']];
        yield 'S3 with a missing key file' => [StorageType::S3, RuntimeException::class, ['AWS_ACCESS_KEY_ID_FILE' => 'missing-secret']];
        yield 'S3 with a directory as key file' => [StorageType::S3, RuntimeException::class, ['AWS_ACCESS_KEY_ID_FILE' => '.']];
        yield 'S3 with an empty secret file' => [StorageType::S3, RuntimeException::class, ['AWS_SECRET_ACCESS_KEY_FILE' => 'secret-file'], ['secret-file' => "\r\n"]];
        yield 'Dropbox without a token' => [StorageType::Dropbox, RuntimeException::class, ['DROPBOX_ACCESS_TOKEN' => '']];
        yield 'Dropbox with a missing token file' => [StorageType::Dropbox, RuntimeException::class, ['DROPBOX_ACCESS_TOKEN_FILE' => 'missing-secret']];
        yield 'Dropbox with an empty token file even when plain variable is set' => [
            StorageType::Dropbox,
            RuntimeException::class,
            ['DROPBOX_ACCESS_TOKEN' => 'plain-token', 'DROPBOX_ACCESS_TOKEN_FILE' => 'secret-file'],
            ['secret-file' => "\n"],
        ];
        yield 'Dropbox directory without a leading slash' => [StorageType::Dropbox, RuntimeException::class, ['DROPBOX_ACCESS_TOKEN' => 'token', 'DROPBOX_DIRECTORY' => 'Apps/thumbnails']];
    }

    /**
     * @param class-string<Throwable> $failure
     * @param array<string, string> $settings
     * @param array<string, string> $files
     */
    #[DataProvider('misconfiguredStorages')]
    public function testAMisconfiguredStorageFailsOnlyWhenItIsUsed(StorageType $type, string $failure, array $settings, array $files = []): void
    {
        $registry = $this->storageRegistry($settings, $files);

        $this->assertInstanceOf(LocalImageStorage::class, $registry->get(StorageType::Local));
        $this->expectException($failure);
        $registry->get($type);
    }

    public function testAnUnreadableSecretFileFailsLazilyOnlyWhenThatStorageIsUsed(): void
    {
        $registry = $this->storageRegistry(['AWS_SECRET_ACCESS_KEY_FILE' => 'locked-secret'], ['locked-secret' => "secret-value\n"]);
        chmod($this->files->directory() . '/locked-secret', 0o000);

        $this->assertInstanceOf(LocalImageStorage::class, $registry->get(StorageType::Local));
        $this->expectException(RuntimeException::class);
        TestFiles::asUnprivileged(fn() => $registry->get(StorageType::S3));
    }

    /**
     * @return iterable<string, array{array<string, string>, string, 2?: array<string, string>}>
     */
    public static function secretInputs(): iterable
    {
        yield 'file with trailing LF overrides plain variable' => [
            ['AWS_ACCESS_KEY_ID' => 'plain-key', 'AWS_ACCESS_KEY_ID_FILE' => 'aws-key-file'],
            'file-secret',
            ['aws-key-file' => "file-secret\n"],
        ];
        yield 'file with trailing CRLF trims both characters' => [['AWS_ACCESS_KEY_ID_FILE' => 'aws-key-file'], 'crlf-secret', ['aws-key-file' => "crlf-secret\r\n"]];
        yield 'empty *_FILE variable is ignored in favour of plain variable' => [['AWS_ACCESS_KEY_ID' => 'fallback-key', 'AWS_ACCESS_KEY_ID_FILE' => ''], 'fallback-key'];
    }

    /**
     * @param array<string, string> $settings
     * @param array<string, string> $files
     */
    #[DataProvider('secretInputs')]
    public function testSecretFilesTakePrecedenceStripNewlinesAndIgnoreEmptyPaths(array $settings, string $expectedSecret, array $files = []): void
    {
        $client = $this->container($settings, $files)->get(S3Client::class);

        $this->assertInstanceOf(S3Client::class, $client);
        $credentials = $client->getCredentials()->wait();
        $this->assertInstanceOf(CredentialsInterface::class, $credentials);
        $this->assertSame($expectedSecret, $credentials->getAccessKeyId());
    }

    /**
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function containerParameters(): iterable
    {
        $projectDir = dirname(__DIR__, 3);

        yield 'empty INPUT_DIR falls back to storage/input inside project' => [['INPUT_DIR' => ''], 'app.input_dir', $projectDir . '/storage/input'];
        yield 'relative INPUT_DIR resolves against project directory' => [['INPUT_DIR' => 'storage/custom'], 'app.input_dir', $projectDir . '/storage/custom'];
        yield 'absolute INPUT_DIR is kept unchanged' => [['INPUT_DIR' => '/data/input'], 'app.input_dir', '/data/input'];
        yield 'empty STORAGE_DIR falls back to storage inside project' => [['STORAGE_DIR' => ''], 'app.storage_dir', $projectDir . '/storage'];
        yield 'empty DROPBOX_DIRECTORY defaults to /Apps/image-rescaler' => [['DROPBOX_DIRECTORY' => ''], 'app.dropbox_dir', '/Apps/image-rescaler'];
        yield 'root DROPBOX_DIRECTORY stays a single slash' => [['DROPBOX_DIRECTORY' => '/'], 'app.dropbox_dir', '/'];
        yield 'DROPBOX_DIRECTORY trims trailing slash' => [['DROPBOX_DIRECTORY' => '/Apps/thumbnails/'], 'app.dropbox_dir', '/Apps/thumbnails'];
        yield 'empty DEFAULT_URI and APP_PORT default to localhost:8080' => [['DEFAULT_URI' => '', 'APP_PORT' => ''], 'router.request_context.base_url', 'http://localhost:8080'];
        yield 'empty DEFAULT_URI builds localhost on APP_PORT' => [['DEFAULT_URI' => '', 'APP_PORT' => '8081'], 'router.request_context.base_url', 'http://localhost:8081'];
        yield 'DEFAULT_URI is kept with its scheme, port and path' => [
            ['DEFAULT_URI' => 'https://cdn.test:8443/base', 'APP_PORT' => '8081'],
            'router.request_context.base_url',
            'https://cdn.test:8443/base',
        ];
    }

    /**
     * @param array<string, string> $settings
     */
    #[DataProvider('containerParameters')]
    public function testContainerParametersResolveEmptyComposeDefaultsAndPaths(array $settings, string $parameter, string $expected): void
    {
        $this->assertSame($expected, $this->container($settings)->getParameter($parameter));
    }

    /**
     * Outside an HTTP request (the CLI) the url of a stored file takes its host and port from DEFAULT_URI.
     *
     * @return iterable<string, array{StorageType, array<string, string>, string}>
     */
    public static function publicUrls(): iterable
    {
        yield 'S3 uses the configured bucket and region' => [
            StorageType::S3,
            ['AWS_REGION' => 'eu-central-1', 'AWS_BUCKET_NAME' => 'thumbs-bucket'],
            'https://thumbs-bucket.s3.eu-central-1.amazonaws.com/thumb_v1.jpg',
        ];
        yield 'a local file outside a request uses DEFAULT_URI' => [
            StorageType::Local,
            ['DEFAULT_URI' => 'https://cdn.test/base', 'APP_PORT' => '8081'],
            'https://cdn.test/base/files/thumb_v1.jpg',
        ];
    }

    /**
     * @param array<string, string> $settings
     */
    #[DataProvider('publicUrls')]
    public function testThePublicUrlOfAStoredFile(StorageType $type, array $settings, string $expected): void
    {
        $this->assertSame($expected, $this->storageRegistry($settings)->get($type)->publicUrlFor('thumb_v1.jpg'));
    }

    /**
     * @param array<string, string> $settings
     * @param array<string, string> $files
     */
    private function container(array $settings, array $files = []): ContainerInterface
    {
        foreach ($files as $name => $content) {
            $this->files->add($name, $content);
        }
        foreach ($settings as $name => $value) {
            $settings[$name] = str_ends_with($name, '_FILE') && $value !== '' ? $this->files->directory() . '/' . $value : $value;
        }
        $this->setEnvironment($settings);
        self::bootKernel();

        return self::getContainer();
    }

    /**
     * @param array<string, string> $settings
     * @param array<string, string> $files
     */
    private function storageRegistry(array $settings, array $files = []): StorageRegistry
    {
        $registry = $this->container($settings, $files)->get(StorageRegistry::class);
        $this->assertInstanceOf(StorageRegistry::class, $registry);

        return $registry;
    }
}
