<?php

declare(strict_types=1);

namespace App\Infrastructure\Config;

use Closure;
use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;
use Symfony\Component\DependencyInjection\Exception\EnvNotFoundException;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

/**
 * Resolves runtime environment variables, optional *_FILE secrets and directory paths.
 */
final readonly class RuntimeEnvironment implements EnvVarProcessorInterface
{
    public function __construct(private string $projectDir) {}

    public static function getProvidedTypes(): array
    {
        return [
            'app_secret' => 'string',
            'app_input_dir' => 'string',
            'app_storage_dir' => 'string',
            'app_dropbox_dir' => 'string',
            'app_default_uri' => 'string',
            'app_optional' => 'string',
        ];
    }

    public function getEnv(string $prefix, string $name, Closure $getEnv): string
    {
        return match ($prefix) {
            'app_secret' => $this->secret($getEnv, $name),
            'app_input_dir' => $this->directory($getEnv, $name, 'storage/input'),
            'app_storage_dir' => $this->directory($getEnv, $name, 'storage'),
            'app_dropbox_dir' => $this->dropboxDirectory($getEnv, $name),
            'app_default_uri' => $this->defaultUri($getEnv, $name),
            'app_optional' => $this->read($getEnv, $name),
            default => throw new RuntimeException(sprintf('Unsupported env var prefix "%s".', $prefix)),
        };
    }

    /**
     * @param Closure(string): mixed $getEnv
     */
    private function secret(Closure $getEnv, string $name): string
    {
        $filePath = $this->read($getEnv, $name . '_FILE');
        if ($filePath === '') {
            return $this->read($getEnv, $name);
        }

        $raw = is_file($filePath) ? @file_get_contents($filePath) : false;
        if ($raw === false) {
            throw new RuntimeException(sprintf('Secret file for "%s" cannot be read: "%s".', $name, $filePath));
        }

        $secret = rtrim($raw, "\r\n");
        if ($secret === '') {
            throw new RuntimeException(sprintf('Secret file for "%s" is empty: "%s".', $name, $filePath));
        }

        return $secret;
    }

    /**
     * @param Closure(string): mixed $getEnv
     */
    private function directory(Closure $getEnv, string $name, string $default): string
    {
        $dir = $this->read($getEnv, $name);
        if ($dir === '') {
            $dir = $default;
        }

        return str_starts_with($dir, '/') ? $dir : $this->projectDir . '/' . $dir;
    }

    /**
     * @param Closure(string): mixed $getEnv
     */
    private function dropboxDirectory(Closure $getEnv, string $name): string
    {
        $dir = $this->read($getEnv, $name);
        if ($dir === '') {
            $dir = '/Apps/image-rescaler';
        }

        return rtrim($dir, '/') ?: '/';
    }

    /**
     * The URI that generates absolute URLs outside an HTTP request (the CLI), with its scheme. Empty DEFAULT_URI means
     * http://localhost:APP_PORT, and an empty APP_PORT means 8080.
     *
     * @param Closure(string): mixed $getEnv
     */
    private function defaultUri(Closure $getEnv, string $name): string
    {
        $uri = $this->read($getEnv, $name);
        if ($uri !== '') {
            return $uri;
        }

        $port = $this->read($getEnv, 'APP_PORT');

        return sprintf('http://localhost:%s', $port !== '' ? $port : '8080');
    }

    /**
     * @param Closure(string): mixed $getEnv
     */
    private function read(Closure $getEnv, string $name): string
    {
        try {
            $value = $getEnv($name);
        } catch (EnvNotFoundException) {
            return '';
        }

        if ($value === null || $value === '') {
            return '';
        }

        if (!is_scalar($value)) {
            throw new RuntimeException(sprintf('Environment variable "%s" must be a scalar.', $name));
        }

        return (string) $value;
    }
}
