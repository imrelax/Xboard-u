<?php

namespace App\Services\AdminAppearance;

use App\Exceptions\ApiException;
use Illuminate\Support\Facades\Log;
use Throwable;

final class AppearanceStorage
{
    public const MAX_MANIFEST = 262144;
    public const MAX_IMAGES = 8388608;

    public function __construct(private readonly AppearanceMount $mount)
    {
    }

    public function inspect(array $themes): AppearanceDisk
    {
        clearstatcache(true);
        try {
            $base = rtrim(storage_path('theme'), DIRECTORY_SEPARATOR);
            if (!$this->directory($base) || !($mount = $this->mount->identity($base))) {
                return new AppearanceDisk();
            }
            $baseIdentity = $mount . ':' . $this->identity($base);
            $root = $base . '/.admin-appearances';
            $releases = $root . '/releases';
            [$refs, $ambiguous] = AppearanceLibrary::references($themes);
            $hasPackages = $refs || $ambiguous;
            $visible = [];
            $identity = $baseIdentity;
            $write = is_writable($base);
            foreach ([$root, $releases] as $path) {
                if ($this->directory($path)) {
                    $identity .= ':' . $this->identity($path);
                    $write = is_writable($path);
                } elseif ($hasPackages || is_link($path) || file_exists($path)) {
                    return new AppearanceDisk();
                }
            }
            $staging = $root . '/staging';
            if (is_link($staging) || (file_exists($staging) && (!$this->directory($staging) || !is_writable($staging)))
                || (!is_dir($staging) && is_dir($root) && !is_writable($root))) {
                $write = false;
            }
            foreach ($refs as $revision => $entry) {
                $dir = $releases . '/' . $revision;
                if (is_link($dir) || (file_exists($dir) && !$this->directory($dir))) {
                    // Unknown ownership is never equivalent to an absent directory.
                    $ambiguous = true;
                } elseif (is_dir($dir) && $entry) {
                    $visible[$revision] = true;
                }
            }
            if ($hasPackages && !$visible) {
                return new AppearanceDisk();
            }
            return new AppearanceDisk($write ? 'ready' : 'read_only', $root, $identity, $refs, $visible, $ambiguous, $baseIdentity);
        } catch (Throwable $e) {
            Log::warning('Appearance storage check failed', ['exception' => $e::class]);
            return new AppearanceDisk();
        }
    }

    private function directory(string $path): bool
    {
        return is_dir($path) && !is_link($path) && is_readable($path) && is_executable($path)
            && realpath($path) === $path;
    }

    private function identity(string $path): string
    {
        $stat = stat($path);
        return $stat['dev'] . '.' . $stat['ino'];
    }

    private function ensure(string $path): void
    {
        if (!is_dir($path) && !is_link($path)) {
            @mkdir($path, 0750);
        }
        if (!$this->directory($path)) {
            throw new ApiException(__('appearance.storage'), 409);
        }
    }

    /** Only called after the entire textual package has passed validation. */
    public function begin(AppearanceDisk $initial, array $themes): array
    {
        $current = $this->inspect($themes);
        $current->writable($initial->identity);
        $root = $current->root;
        if (!$current->refs && !$current->ambiguous) {
            $this->ensure($root);
            $this->ensure($root . '/releases');
        }
        $this->ensure($root . '/staging');
        $disk = $this->inspect($themes);
        $disk->writable();
        if ($disk->baseIdentity !== $initial->baseIdentity || $disk->root !== $root
            || stat($root . '/staging')['dev'] !== stat($root . '/releases')['dev']) {
            throw new ApiException(__('appearance.storage'), 409);
        }
        $revision = bin2hex(random_bytes(16));
        $path = $root . '/staging/' . $revision;
        if (!@mkdir($path, 0750) || !$this->directory($path)) {
            throw new ApiException(__('appearance.storage'), 409);
        }
        return ['revision' => $revision, 'root' => $disk->identity, 'path' => $path, 'inode' => $this->identity($path)];
    }

    public function publish(AppearanceDisk $disk, array $stage): void
    {
        $disk->writable($stage['root']);
        $revision = $stage['revision'];
        $from = $disk->root . '/staging/' . $revision;
        $dest = $disk->root . '/releases/' . $revision;
        clearstatcache(true);
        if (!AppearanceLibrary::validRevision($revision) || array_key_exists($revision, $disk->refs)
            || $stage['path'] !== $from || !$this->directory($from) || $stage['inode'] !== $this->identity($from)
            || stat($from)['dev'] !== stat(dirname($dest))['dev'] || is_link($dest) || file_exists($dest)
            || !@rename($from, $dest)) {
            throw new ApiException(__('appearance.storage'), 409);
        }
    }

    /** Never recursively follow an untrusted directory, even when removing a damaged package. */
    public function removable(AppearanceDisk $disk, string $revision): bool
    {
        if (!$disk->mayRemove($revision)) {
            return false;
        }
        $path = $disk->root . '/releases/' . $revision;
        try {
            return (!file_exists($path) && !is_link($path)) || $this->ownedFiles($path) !== null;
        } catch (Throwable) {
            // If the directory disappears or permissions change during enumeration, defer removal.
            return false;
        }
    }

    private function ownedFiles(string $path): ?array
    {
        if (!$this->directory($path) || !is_writable($path)) {
            return null;
        }
        $files = [];
        foreach (new \FilesystemIterator($path, \FilesystemIterator::SKIP_DOTS) as $item) {
            if ($item->isLink() || !$item->isFile()
                || !preg_match('/\A(?:manifest\.json|[0-9]{2}\.webp|ext[0-9]{2}\.bin)\z/', $item->getFilename())) {
                return null;
            }
            $files[] = $item->getPathname();
        }
        return $files;
    }

    /** Re-read references after the transaction. A cleanup failure cannot change its result. */
    public function cleanup(string $rootIdentity, string $revision, bool $staged = false, ?string $inode = null): void
    {
        try {
            $disk = $this->inspect(AppearanceLibrary::read()['themes']);
            $disk->writable($rootIdentity);
            if (!AppearanceLibrary::validRevision($revision) || $disk->ambiguous || array_key_exists($revision, $disk->refs)) {
                throw new \RuntimeException();
            }
            $path = $disk->root . ($staged ? '/staging/' : '/releases/') . $revision;
            if (!file_exists($path) && !is_link($path)) {
                return;
            }
            $files = $this->ownedFiles($path);
            if ($files === null || ($inode !== null && $this->identity($path) !== $inode)) {
                throw new \RuntimeException();
            }
            foreach ($files as $file) {
                unlink($file);
            }
            rmdir($path);
        } catch (Throwable $e) {
            Log::warning('Appearance files retained for manual inspection', ['revision' => $revision, 'exception' => $e::class]);
        }
    }

    public function saveManifest(string $path, array $manifest): string
    {
        $json = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($json) > self::MAX_MANIFEST) {
            throw new ApiException(__('appearance.quota', ['file' => 'manifest.json']), 422);
        }
        if (file_put_contents($path . '/manifest.json', $json) !== strlen($json)) {
            throw new ApiException(__('appearance.storage'), 409);
        }
        return hash('sha256', $json);
    }

    public function manifest(string $path, object $ref): array
    {
        $file = $path . '/manifest.json';
        if (!$this->directory($path) || !is_file($file) || is_link($file) || !is_readable($file)
            || filesize($file) > self::MAX_MANIFEST) {
            self::broken();
        }
        $raw = file_get_contents($file, false, null, 0, self::MAX_MANIFEST + 1);
        if (!$raw || strlen($raw) > self::MAX_MANIFEST || !AppearanceLibrary::validReference($ref->id, $ref)
            || hash('sha256', $raw) !== $ref->manifest_sha256) {
            self::broken();
        }
        try {
            $data = json_decode($raw, true, 24, JSON_THROW_ON_ERROR);
            $typed = json_decode($raw, false, 24, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            self::broken();
        }
        if (!is_array($data) || count($data) !== 6 || ($data['format'] ?? null) !== 2
            || ($data['revision'] ?? null) !== $ref->revision || ($data['config']['id'] ?? null) !== $ref->id
            || ($data['config']['version'] ?? null) !== $ref->version || !is_array($data['rules'] ?? null)
            || !is_array($typed->rules ?? null) || !$data['rules'] || !is_array($data['images'] ?? null) || count($data['images']) > 12) {
            self::broken();
        }
        AppearanceExtension::validate($typed->extension ?? null, count($data['images']));
        // Preserve JSON container types until schema validation, then compare normalized arrays.
        if (array_key_exists('configs', $data['config'])) {
            $data['config']['configs'] = $typed->config->configs;
        }
        $data['config'] = PackageConfig::validate(
            $data['config'], in_array('theme.js', array_column($data['extension']['files'], 'name'), true)
        );
        $sum = 0;
        $pixels = 0;
        $number = 0;
        foreach ($data['images'] as $key => $image) {
            if ((string) $key !== sprintf('%02d', $number++)
                || !is_array($image) || count($image) !== 4 || !AppearanceLibrary::validDigest($image['sha256'] ?? null)
                || !is_int($image['size'] ?? null) || $image['size'] < 1
                || !is_int($image['width'] ?? null) || !is_int($image['height'] ?? null)
                || !AppearanceImage::validDimensions($image['width'], $image['height'])
                || ($sum += $image['size']) > self::MAX_IMAGES
                || ($pixels += $image['width'] * $image['height']) > 16777216) {
                self::broken();
            }
        }
        $modes = AppearanceCss::merge($data['rules'], $data['extension']['base_image_count']);
        AppearanceBindings::validateAgainstRules($data['config']['configs'] ?? [], $modes);
        return $data;
    }

    public function verifyFiles(string $path, array $manifest, bool $full): void
    {
        foreach ($manifest['images'] as $key => $image) {
            if ($full) {
                $this->image($path, (string) $key, $image);
            } elseif (!$this->readableImage($path, (string) $key, $image)) {
                self::broken();
            }
        }
        foreach ($manifest['extension']['files'] as $index => $info) {
            $this->extensionFile($path, $index, $info, $full);
        }
    }

    public function extensionFile(string $path, int $index, array $info, bool $full = true): string
    {
        $file = $path . '/' . AppearanceExtension::filename($index);
        if (!is_file($file) || is_link($file) || !is_readable($file) || filesize($file) !== $info['size']) {
            self::broken();
        }
        if (!$full) {
            return '';
        }
        $bytes = file_get_contents($file, false, null, 0, $info['size'] + 1);
        if ($bytes === false || strlen($bytes) !== $info['size'] || hash('sha256', $bytes) !== $info['sha256']) {
            self::broken();
        }
        return $bytes;
    }

    public function readableImage(string $path, string $key, array $image): bool
    {
        $file = $path . '/' . $key . '.webp';
        return is_file($file) && !is_link($file) && is_readable($file) && filesize($file) === $image['size'];
    }

    public function image(string $path, string $key, array $info): string
    {
        if (!preg_match('/\A[0-9]{2}\z/', $key) || !$this->readableImage($path, $key, $info)) {
            self::broken();
        }
        $bytes = file_get_contents($path . '/' . $key . '.webp', false, null, 0, $info['size'] + 1);
        $size = $bytes ? @getimagesizefromstring($bytes) : false;
        if (!$size || $size[2] !== IMAGETYPE_WEBP || $size[0] !== $info['width'] || $size[1] !== $info['height']
            || hash('sha256', $bytes) !== $info['sha256']) {
            self::broken();
        }
        return $bytes;
    }

    public static function broken(): never
    {
        throw new ApiException(__('appearance.damaged'), 409);
    }
}
