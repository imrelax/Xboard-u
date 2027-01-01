<?php

namespace App\Services\AdminAppearance;

use App\Exceptions\ApiException;
use Throwable;

/** Decode one checked image at a time. Serving an installed package does not need GD. */
final class AppearanceImage
{
    private int $pixels = 0;
    private int $bytes = 0;

    public static function validDimensions(int $width, int $height): bool
    {
        return min($width, $height) > 0 && max($width, $height) <= 4096
            && $width * $height <= 8388608;
    }

    public function convert(string $name, string $source, string $destination): array
    {
        $format = match (pathinfo($name, PATHINFO_EXTENSION)) {
            'webp' => 'webp',
            'png' => 'png',
            'jpeg', 'jpg' => 'jpeg',
            default => self::invalid($name),
        };
        if (!extension_loaded('gd') || !class_exists(\finfo::class) || !function_exists('imagewebp')
            || !function_exists('imagecreatefromwebp') || !function_exists('imagecreatefrom' . $format)) {
            throw new ApiException(__('appearance.gd'), 422);
        }
        try {
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($source);
            $size = getimagesize($source);
            if (!$size || $mime !== 'image/' . $format || $size['mime'] !== $mime) {
                self::invalid($name);
            }
            [$width, $height] = $size;
            if (!self::validDimensions($width, $height)
                || ($this->pixels += $width * $height) > 16777216) {
                self::quota($name);
            }
            $this->staticContainer($name, $source, $format);
            $image = ('imagecreatefrom' . $format)($source);
            if (!$image || imagesx($image) !== $width || imagesy($image) !== $height) {
                self::invalid($name);
            }
            if (!imageistruecolor($image)) {
                imagepalettetotruecolor($image);
            }
            imagealphablending($image, false);
            imagesavealpha($image, true);
            $ok = imagewebp($image, $destination, 85);
            unset($image);
            clearstatcache(true, $destination);
            if (!$ok || !is_file($destination) || !($bytes = filesize($destination))) {
                self::invalid($name);
            }
            if (($this->bytes += $bytes) > AppearanceStorage::MAX_IMAGES) {
                self::quota($name);
            }
            $check = imagecreatefromwebp($destination);
            if (!$check || imagesx($check) !== $width || imagesy($check) !== $height) {
                self::invalid($name);
            }
            unset($check);
            return ['size' => $bytes, 'width' => $width, 'height' => $height, 'sha256' => hash_file('sha256', $destination)];
        } catch (ApiException $e) {
            throw $e;
        } catch (Throwable) {
            self::invalid($name);
        }
    }

    private function staticContainer(string $name, string $file, string $format): void
    {
        $in = fopen($file, 'rb');
        try {
            $length = filesize($file);
            if ($format === 'jpeg') {
                if (fread($in, 2) !== "\xff\xd8" || fseek($in, -2, SEEK_END) !== 0 || fread($in, 2) !== "\xff\xd9") {
                    self::invalid($name);
                }
                return;
            }
            $png = $format === 'png';
            if ($png) {
                if (fread($in, 8) !== "\x89PNG\r\n\x1a\n") {
                    self::invalid($name);
                }
            } elseif (fread($in, 4) !== 'RIFF' || unpack('V', fread($in, 4))[1] !== $length - 8
                || fread($in, 4) !== 'WEBP') {
                self::invalid($name);
            }
            $hasImage = false;
            $end = false;
            $first = true;
            while (ftell($in) < $length) {
                if ($end || $length - ftell($in) < 8) {
                    self::invalid($name);
                }
                $header = fread($in, 8);
                $tag = substr($header, $png ? 4 : 0, 4);
                $n = $png ? unpack('N', $header)[1] : unpack('V', $header, 4)[1];
                $next = ftell($in) + $n + ($png ? 4 : ($n & 1));
                if ($next > $length) {
                    self::invalid($name);
                }
                if ($png) {
                    if (in_array($tag, ['acTL', 'fcTL', 'fdAT'], true)
                        || ($first !== ($tag === 'IHDR')) || ($tag === 'IHDR' && $n !== 13)
                        || ($tag === 'IEND' && $n !== 0)) {
                        self::invalid($name);
                    }
                    $hasImage = $hasImage || $tag === 'IDAT';
                    $end = $tag === 'IEND';
                    $crc = hash_init('crc32b');
                    hash_update($crc, $tag);
                    if (($n && hash_update_stream($crc, $in, $n) !== $n)
                        || hash_final($crc, true) !== fread($in, 4)) {
                        self::invalid($name);
                    }
                } else {
                    if (in_array($tag, ['ANIM', 'ANMF'], true)
                        || ($tag === 'VP8X' && (!$first || $n !== 10 || (ord(fread($in, 1)) & 2)))) {
                        self::invalid($name);
                    }
                    if ($tag === 'VP8 ' || $tag === 'VP8L') {
                        if ($hasImage) {
                            self::invalid($name);
                        }
                        $hasImage = true;
                    }
                    if (fseek($in, $next - ($n & 1)) !== 0 || (($n & 1) && fread($in, 1) !== "\0")) {
                        self::invalid($name);
                    }
                }
                $first = false;
            }
            if (!$hasImage || ($png && !$end)) {
                self::invalid($name);
            }
        } finally {
            fclose($in);
        }
    }

    private static function invalid(string $name): never
    {
        throw new ApiException(__('appearance.image', ['file' => $name]), 422);
    }

    public static function quota(string $name): never
    {
        throw new ApiException(__('appearance.quota', ['file' => $name]), 422);
    }
}
