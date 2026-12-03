<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Validation;

use App\Application\Validation\NameRule;
use App\Application\Validation\ResizeRequest;
use App\Domain\Enums\ImageFormat;
use App\Domain\Enums\StorageType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NameRuleTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ImageFormat, ?string, string}>
     */
    public static function outputNames(): iterable
    {
        yield 'chosen name of a JPEG ends with jpg' => ['photo.jpeg', ImageFormat::Jpeg, 'thumbnail', '/^thumbnail\.jpg$/'];
        yield 'generated keeps only safe characters' => ['../my photo (1).jpg', ImageFormat::Jpeg, null, '/^resized_my_photo__1__[a-z0-9]{13}\.jpg$/'];
        yield 'generated without a base name falls back to image' => ['.jpg', ImageFormat::Jpeg, null, '/^resized_image_[a-z0-9]{13}\.jpg$/'];
    }

    #[DataProvider('outputNames')]
    public function testTheOutputNameIsChosenOrGeneratedFromTheSource(string $sourceName, ImageFormat $format, ?string $chosen, string $pattern): void
    {
        $request = new ResizeRequest('/tmp/source', $sourceName, $format, 60, 40, StorageType::Local, $chosen);

        $this->assertMatchesRegularExpression($pattern, (new NameRule())->outputFilenameFor($request));
    }
}
