<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Data shared by the app:image:resize tests, used through #[DataProviderExternal].
 */
final class CliResizeData
{
    /**
     * A source image size, and the options that are all valid for it.
     *
     * @return iterable<string, array{int, array<string, string>}>
     */
    public static function validOptions(): iterable
    {
        yield 'valid options' => [150, ['--file' => 'photo.png', '--mw' => '60', '--mh' => '40', '--output' => 'thumbnail']];
    }

    /**
     * Valid options for Dropbox, the environment with its directory, token and a refused proxy,
     * and the log entry and token prefix length to look for.
     *
     * @return iterable<string, array{int, array<string, string>, array<string, string>, string, int}>
     */
    public static function dropboxFailure(): iterable
    {
        foreach (self::validOptions() as [$size, $options]) {
            yield 'Dropbox through a closed proxy' => [
                $size,
                $options + ['--service' => 'dropbox'],
                [
                    'DROPBOX_DIRECTORY' => '/Apps/image-rescaler',
                    'DROPBOX_ACCESS_TOKEN' => 'tok-7f3a91c2-secret',
                    'HTTPS_PROXY' => 'http://127.0.0.1:9',
                ],
                'cli.ERROR',
                15,
            ];
        }
    }
}
