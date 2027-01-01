<?php

namespace App\Services\AdminAppearance;

use App\Exceptions\ApiException;
use ZipArchive;

final class AppearancePackage
{
    public const MAX_ZIP = 4194304;
    private const MAX_RAW = 8388608;

    public function __construct(private readonly AppearanceStorage $storage)
    {
    }

    /** The compiler returns image names in first-use order and rules referring only to their numbers. */
    public function prepare(string $file, callable $compile, callable $begin): ?array
    {
        $zip = new ZipArchive();
        if (filesize($file) > self::MAX_ZIP) {
            AppearanceImage::quota('ZIP');
        }
        if (!class_exists(\finfo::class) || !in_array((new \finfo(FILEINFO_MIME_TYPE))->file($file),
            ['application/zip', 'application/x-zip', 'application/x-zip-compressed'], true)
            || @$zip->open($file, ZipArchive::RDONLY) !== true) {
            self::invalid('ZIP');
        }
        try {
            $files = $this->index($zip);
            $total = 0;
            $config = PackageConfig::parse(
                $this->text($zip, $files, 'config.json', $total), isset($files['theme.js'])
            );
            $css = $this->text($zip, $files, 'style.css', $total);
            $compiled = $compile($css);
            $images = $compiled['assets'];
            $baseCount = count($images);
            $extra = $texts = $entries = [];
            ksort($files, SORT_STRING);
            foreach ($files as $name => $info) {
                if ($name === 'config.json' || $name === 'style.css') {
                    continue;
                }
                if (preg_match(AppearanceExtension::ASSET, $name)) {
                    if (!in_array($name, $images, true)) {
                        $extra[] = $name;
                    }
                    continue;
                }
                // Verify every text member before preflight. Keep only the bounded, BOM-free bytes.
                $text = $this->text($zip, $files, $name, $total);
                $entries[] = ['name' => $name, 'size' => strlen($text), 'sha256' => hash('sha256', $text)];
                $texts[] = $text;
            }
            foreach ($images as $name) {
                if (!isset($files[$name]) || !preg_match(AppearanceExtension::ASSET, $name)) {
                    self::invalid($name);
                }
            }
            if ($extra && !$entries) {
                self::invalid($extra[0]);
            }
            array_push($images, ...$extra);
            if (isset($config['configs'])) {
                $modes = AppearanceCss::merge($compiled['rules'], count($compiled['assets']));
                AppearanceBindings::validateAgainstRules($config['configs'], $modes);
            }
            $stage = $begin($config, AppearanceExtension::type($entries));
            if ($stage === null) {
                return null; // An existing theme needs confirmation before any storage is allocated.
            }
            $manifest = ['format' => 2, 'revision' => $stage['revision'], 'config' => $config,
                'rules' => $compiled['rules'], 'images' => [],
                'extension' => ['base_image_count' => $baseCount, 'asset_names' => $images, 'files' => $entries]];
            foreach ($texts as $i => $text) {
                $target = $stage['path'] . '/' . AppearanceExtension::filename($i);
                if (file_put_contents($target, $text) !== strlen($text)) {
                    throw new ApiException(__('appearance.storage'), 409);
                }
            }
            unset($texts, $text);
            $converter = new AppearanceImage();
            foreach ($images as $i => $name) {
                $key = sprintf('%02d', $i);
                $source = tmpfile();
                try {
                    $this->stream($zip, $files[$name], $source, $total);
                    fflush($source);
                    $manifest['images'][$key] = $converter->convert(
                        $name, stream_get_meta_data($source)['uri'], $stage['path'] . '/' . $key . '.webp'
                    );
                } finally {
                    fclose($source);
                }
            }
            $ref = (object) ['schema' => 2, 'id' => $config['id'], 'version' => $config['version'], 'revision' => $stage['revision']];
            $ref->manifest_sha256 = $this->storage->saveManifest($stage['path'], $manifest);
            $saved = $this->storage->manifest($stage['path'], $ref);
            $this->storage->verifyFiles($stage['path'], $saved, true);
            return [$ref, $saved];
        } finally {
            $zip->close();
        }
    }

    private function index(ZipArchive $zip): array
    {
        if ($zip->numFiles > 24) {
            AppearanceImage::quota('ZIP');
        }
        $items = [];
        $seen = [];
        $size = 0;
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $stat = $zip->statIndex($i, ZipArchive::FL_ENC_RAW);
            $name = $zip->getNameIndex($i, ZipArchive::FL_ENC_RAW);
            if (!$stat || !$name || !mb_check_encoding($name, 'UTF-8') || $name !== $zip->getNameIndex($i)
                || !empty($stat['encryption_method']) || !$zip->getExternalAttributesIndex($i, $system, $attributes)) {
                self::invalid('#' . ($i + 1));
            }
            $directory = str_ends_with($name, '/');
            $type = ($attributes >> 16) & 0170000;
            if (($type && $type !== ($directory ? 0040000 : 0100000)) || ($directory && $stat['size'] !== 0)) {
                self::invalid($name);
            }
            $path = $directory ? substr($name, 0, -1) : $name;
            foreach (explode('/', $path) as $part) {
                if (!preg_match('/\A[\p{Han}A-Za-z0-9_-][\p{Han}A-Za-z0-9_.-]*\z/u', $part)
                    || str_ends_with($part, '.') || preg_match('/^(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|$)/i', $part)) {
                    self::invalid($name);
                }
            }
            $canonical = strtolower($path);
            if (isset($seen[$canonical])) {
                self::invalid($name);
            }
            $seen[$canonical] = true;
            if ($stat['size'] < 0 || ($size += $stat['size']) > self::MAX_RAW) {
                AppearanceImage::quota('ZIP');
            }
            $items[$path] = [$i, $directory, $stat];
        }
        $prefix = '';
        if (!isset($items['config.json']) && !isset($items['style.css'])) {
            $first = explode('/', (string) array_key_first($items))[0];
            if (!preg_match('/\A[\p{Han}a-zA-Z0-9_-]{1,64}\z/u', $first)) {
                self::invalid('config.json');
            }
            $prefix = $first . '/';
        }
        $files = [];
        $images = $modules = $js = 0;
        foreach ($items as $path => [$i, $directory, $stat]) {
            $path = (string) $path;
            if ($directory && ($path . '/' === $prefix || in_array($path, [$prefix . 'assets', $prefix . 'lib'], true))) {
                continue;
            }
            if ($directory || !str_starts_with($path, $prefix)) {
                self::invalid($path);
            }
            $name = substr($path, strlen($prefix));
            $size = $stat['size'];
            if ($size < 1) {
                AppearanceImage::quota($name);
            }
            $over = match (true) {
                $name === 'config.json' => $size > 16384,
                $name === 'style.css' => $size > 65536,
                $name === 'motion.css' => $size > AppearanceExtension::MAX_CSS,
                $name === 'theme.js' => ($js += $size) > AppearanceExtension::MAX_JS,
                (bool) preg_match(AppearanceExtension::MODULE, $name) =>
                    ++$modules > AppearanceExtension::MAX_MODULES || ($js += $size) > AppearanceExtension::MAX_JS,
                (bool) preg_match(AppearanceExtension::ASSET, $name) => ++$images > 12 || $size > 3145728,
                default => self::invalid($path),
            };
            if ($over) {
                AppearanceImage::quota($name);
            }
            $files[$name] = ['index' => $i, 'size' => $stat['size'], 'crc' => $stat['crc'], 'name' => $name];
        }
        foreach (['config.json', 'style.css'] as $name) {
            if (!isset($files[$name])) {
                self::invalid($name);
            }
        }
        if (($modules || isset($items[$prefix . 'lib'])) && !isset($files['theme.js'])) {
            self::invalid('theme.js');
        }
        return $files;
    }

    private function text(ZipArchive $zip, array $files, string $name, int &$total): string
    {
        $buffer = fopen('php://memory', 'w+b');
        try {
            $this->stream($zip, $files[$name], $buffer, $total);
            rewind($buffer);
            $text = stream_get_contents($buffer);
            if (str_starts_with($text, "\xef\xbb\xbf")) {
                $text = substr($text, 3);
            }
            if (trim($text) === '' || str_contains($text, "\0") || !mb_check_encoding($text, 'UTF-8')) {
                self::invalid($name);
            }
            return $text;
        } finally {
            fclose($buffer);
        }
    }

    private function stream(ZipArchive $zip, array $entry, $out, int &$total): void
    {
        $stream = $zip->getStreamIndex($entry['index']);
        if (!$stream) {
            self::invalid($entry['name']);
        }
        try {
            $bytes = 0;
            $hash = hash_init('crc32b');
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false || ($chunk === '' && !feof($stream))) {
                    self::invalid($entry['name']);
                }
                $n = strlen($chunk);
                if (($bytes += $n) > $entry['size'] || ($total += $n) > self::MAX_RAW) {
                    AppearanceImage::quota($entry['name']);
                }
                if (fwrite($out, $chunk) !== $n) {
                    throw new ApiException(__('appearance.storage'), 409);
                }
                hash_update($hash, $chunk);
            }
            if ($bytes !== $entry['size'] || hash_final($hash) !== sprintf('%08x', $entry['crc'])) {
                self::invalid($entry['name']);
            }
        } finally {
            fclose($stream);
        }
    }

    private static function invalid(string $name): never
    {
        $display = mb_substr(preg_replace('/[\p{Cc}]/u', '', $name), 0, 90);
        throw new ApiException(__('appearance.package', ['file' => $display]), 422);
    }
}
