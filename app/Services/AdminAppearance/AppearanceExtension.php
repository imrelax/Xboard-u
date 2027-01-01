<?php

namespace App\Services\AdminAppearance;

/** Logical names are package metadata. Only numeric slots are used on disk. */
final class AppearanceExtension
{
    public const ASSET = '~\Aassets/[a-z0-9_-]{1,64}\.(?:png|jpe?g|webp)\z~';
    public const MODULE = '~\Alib/[a-z0-9_-]{1,64}\.js\z~';
    public const MAX_JS = 4194304;
    public const MAX_CSS = 262144;
    public const MAX_MODULES = 8;

    public static function type(array $files): string
    {
        $names = array_column($files, 'name');
        $js = in_array('theme.js', $names, true);
        $css = in_array('motion.css', $names, true);
        return $js ? ($css ? 'both' : 'js') : ($css ? 'css' : 'none');
    }

    public static function filename(int $index): string
    {
        return sprintf('ext%02d.bin', $index);
    }

    /** The two ordered lists must really be JSON arrays, including when empty. */
    public static function validate(mixed $extension, int $images): void
    {
        $base = $extension->base_image_count ?? null;
        $assets = $extension->asset_names ?? null;
        $files = $extension->files ?? null;
        if (!$extension instanceof \stdClass || count((array) $extension) !== 3
            || !is_int($base) || $base < 0 || $base > $images
            || !is_array($assets) || count($assets) !== $images || !is_array($files)
            || (!$files && $base !== $images) || count($files) > self::MAX_MODULES + 2) {
            AppearanceStorage::broken();
        }
        $seen = [];
        foreach ($assets as $i => $name) {
            if (!is_string($name) || !preg_match(self::ASSET, $name) || isset($seen[$name])
                || ($i > $base && strcmp($assets[$i - 1], $name) >= 0)) {
                AppearanceStorage::broken();
            }
            $seen[$name] = true;
        }

        $js = $modules = 0;
        $last = '';
        foreach ($files as $file) {
            $name = $file->name ?? null;
            $size = $file->size ?? null;
            if (!$file instanceof \stdClass || count((array) $file) !== 3 || !is_string($name)
                || strcmp($last, $name) >= 0 || !is_int($size) || $size < 1
                || !AppearanceLibrary::validDigest($file->sha256 ?? null)) {
                AppearanceStorage::broken();
            }
            $last = $name;
            if ($name === 'motion.css') {
                if ($size > self::MAX_CSS) {
                    AppearanceStorage::broken();
                }
            } elseif (($name !== 'theme.js' && (!preg_match(self::MODULE, $name) || ++$modules > self::MAX_MODULES))
                || ($js += $size) > self::MAX_JS) {
                AppearanceStorage::broken();
            }
        }
        if ($modules && !in_array('theme.js', array_column($files, 'name'), true)) {
            AppearanceStorage::broken();
        }
    }
}
