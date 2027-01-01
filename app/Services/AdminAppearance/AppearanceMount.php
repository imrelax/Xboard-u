<?php

namespace App\Services\AdminAppearance;

/** Deployment verifies the source and sharing. Here we verify the visible target on each operation. */
class AppearanceMount
{
    public function identity(string $base): ?string
    {
        $expected = config('appearance.mount') ?: $base;
        if ($expected === 'host') {
            $container = is_file('/.dockerenv') || is_file('/run/.containerenv') || getenv('container')
                || getenv('KUBERNETES_SERVICE_HOST') || filter_var(getenv('docker'), FILTER_VALIDATE_BOOL);
            return $container ? null : 'host:' . $base;
        }
        if (!is_string($expected) || $expected === '/' || !str_starts_with($expected, '/')
            || !is_readable('/proc/self/mountinfo')) {
            return null;
        }
        $lines = @file('/proc/self/mountinfo', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!$lines) {
            return null;
        }
        $selected = null;
        $length = 0;
        foreach ($lines as $line) {
            $parts = explode(' - ', $line, 2);
            if (count($parts) !== 2) {
                continue;
            }
            $fields = explode(' ', $parts[0]);
            $path = strtr($fields[4] ?? '', ['\040' => ' ', '\011' => "\t", '\012' => "\n", '\134' => '\\']);
            if (strlen($path) < $length || $path === '' || ($path !== $base && !str_starts_with($base, "$path/"))) {
                continue;
            }
            $length = strlen($path);
            $type = explode(' ', $parts[1])[0];
            $selected = $path === rtrim($expected, '/') && !in_array($type, ['tmpfs', 'ramfs', 'devtmpfs'], true)
                ? hash('sha256', $line) : null;
        }
        return $selected;
    }
}
