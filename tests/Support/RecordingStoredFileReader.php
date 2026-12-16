<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Interfaces\StoredFileReader;
use App\Domain\ValueObjects\StoredFileInfo;

/**
 * A reader that answers with one fixed result and records every name it is asked for.
 */
final class RecordingStoredFileReader implements StoredFileReader
{
    /** @var list<string> */
    public array $asked = [];

    public function __construct(private readonly ?StoredFileInfo $found) {}

    public function find(string $name): ?StoredFileInfo
    {
        $this->asked[] = $name;

        return $this->found;
    }
}
