<?php

declare(strict_types=1);

namespace Tests\Support;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The base of the tests that boot the kernel over a storage and an input directory of their own: a test directory,
 * removed afterwards, with both directories in it and the environment pointed at them. It keeps no services and no
 * doubles; a test boots the kernel with bootKernel() and sets its doubles through getContainer().
 */
abstract class HttpKernelTestCase extends KernelTestCase
{
    use UsesTemporaryDirectories;

    protected TestFiles $files;
    protected string $storage;
    protected string $input;

    protected function setUp(): void
    {
        parent::setUp();

        $this->files = new TestFiles();
        ['storage' => $this->storage, 'input' => $this->input] = StorageLayout::create($this->files);
        $this->useTemporaryDirectories($this->storage, $this->input);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->restoreTemporaryDirectories();
        $this->files->remove();
    }
}
