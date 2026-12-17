<?php

declare(strict_types=1);

namespace App\Domain\Enums;

/**
 * The image formats the service accepts, backed by the MIME type read from the content.
 */
enum ImageFormat: string
{
    case Jpeg = 'image/jpeg';
    case Png = 'image/png';
    case Webp = 'image/webp';

    // The canonical extension: every name the service gives ends with it, and GET /files/{name} serves no other
    public function extension(): string
    {
        return $this->extensions()[0];
    }

    /**
     * @return non-empty-list<string>
     */
    public function extensions(): array
    {
        return match ($this) {
            self::Jpeg => ['jpg', 'jpeg'],
            self::Png => ['png'],
            self::Webp => ['webp'],
        };
    }

    /**
     * @return list<string>
     */
    public static function allExtensions(): array
    {
        return array_merge(...array_map(
            static fn(self $format): array => $format->extensions(),
            self::cases(),
        ));
    }

    public function label(): string
    {
        return match ($this) {
            self::Jpeg => 'JPEG',
            self::Png => 'PNG',
            self::Webp => 'WebP',
        };
    }
}
