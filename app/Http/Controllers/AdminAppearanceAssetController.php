<?php

namespace App\Http\Controllers;

use App\Services\AdminAppearance\AppearanceExtension;
use App\Services\AdminAppearance\AppearanceLibrary;
use App\Services\AdminAppearance\AppearanceStorage;
use Illuminate\Http\Response;
use Throwable;

final class AdminAppearanceAssetController
{
    private const HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'Cross-Origin-Resource-Policy' => 'same-origin',
        'Cache-Control' => 'no-store',
    ];

    public function __construct(private readonly AppearanceStorage $storage)
    {
    }

    private function release(string $revision, bool $activeOnly): array
    {
        $library = AppearanceLibrary::read();
        $disk = $this->storage->inspect($library['themes']);
        $ref = $disk->refs[$revision] ?? null;
        if (!$ref || !$disk->owns($revision, $ref->id) || ($activeOnly && $library['active'] !== $ref->id)) {
            AppearanceStorage::broken();
        }
        $path = $disk->root . '/releases/' . $revision;
        return [$path, $this->storage->manifest($path, $ref)];
    }

    public function __invoke(string $revision, string $asset): Response
    {
        try {
            [$path, $manifest] = $this->release($revision, false);
            if ((int) $asset < $manifest['extension']['base_image_count'] && isset($manifest['images'][$asset])) {
                return response($this->storage->image($path, $asset, $manifest['images'][$asset]), 200, [
                    'Content-Type' => 'image/webp',
                    'X-Content-Type-Options' => 'nosniff',
                    'Cache-Control' => 'private, max-age=86400, immutable',
                ]);
            }
        } catch (Throwable) {
            // Public endpoint. Do not expose paths or parse errors.
        }
        return response('', 404, ['Cache-Control' => 'no-store']);
    }

    public function extension(string $revision, string $name = ''): Response
    {
        $missing = response('', 404, ['Content-Type' => 'text/plain; charset=utf-8'] + self::HEADERS);
        if (!AppearanceLibrary::validRevision($revision)
            || (!in_array($name, ['theme.js', 'motion.css'], true) && !preg_match(AppearanceExtension::MODULE, $name)
                && !preg_match(AppearanceExtension::ASSET, $name))) {
            return $missing;
        }
        try {
            // Match logical names only. Never use the supplied route value as a filesystem path.
            [$path, $manifest] = $this->release($revision, true);
            $extension = $manifest['extension'];
            foreach ($extension['files'] as $index => $file) {
                if ($file['name'] === $name) {
                    $mime = $name === 'motion.css' ? 'text/css' : 'text/javascript';
                    return response($this->storage->extensionFile($path, $index, $file), 200, [
                        'Content-Type' => $mime . '; charset=utf-8',
                    ] + self::HEADERS);
                }
            }
            $index = array_search($name, $extension['asset_names'], true);
            if ($extension['files'] && $index !== false) {
                $key = sprintf('%02d', $index);
                return response($this->storage->image($path, $key, $manifest['images'][$key]), 200, [
                    'Content-Type' => 'image/webp',
                ] + self::HEADERS);
            }
        } catch (Throwable) {
            // No HTML fallback for failed module or stylesheet requests.
        }
        return $missing;
    }
}
