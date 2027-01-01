<?php

namespace App\Services\AdminAppearance;

use App\Services\AdminAppearanceService;

/** Small value grammar shared by the compiler and the on-disk manifest reader. */
final class AppearanceValues
{
    private const BACKGROUNDS = ['shell', 'login', 'error', 'sidebar'];
    public const GLASS = ['sidebar' => 'sidebar', 'header' => 'background', 'card' => 'card'];
    public const MIN_BOUND_OPACITY = 0.10;
    public const MAX_BLUR = 20;
    private const SURFACES = ['sidebar', 'card', 'header', 'login-card', 'dialog', 'popover', 'dropdown', 'select-panel', 'tooltip'];
    private const CONTROLS = ['button', 'input', 'textarea', 'select'];
    private const MENU = ['menu-item', 'menu-group'];
    private const TABLE = ['table', 'table-head', 'table-hover'];
    public const PARTS = [
        'shell', 'content', 'login', 'login-card', 'error', 'header', 'sidebar', 'menu-group', 'menu-item',
        'card', 'button', 'input', 'textarea', 'select', 'table', 'table-head', 'table-hover',
        'dialog', 'popover', 'dropdown', 'select-panel', 'tooltip',
    ];
    public const VARIANTS = ['default', 'secondary', 'outline', 'ghost', 'link'];

    public static function target(string $part, string $state): bool
    {
        if (!in_array($part, self::PARTS, true)) {
            return false;
        }
        if ($state === 'base') {
            return true;
        }
        if (in_array($part, self::MENU, true)) {
            return in_array($state, ['hover', 'current'], true);
        }
        if ($part !== 'button') {
            return false;
        }
        return $state === 'hover' || in_array($state, self::VARIANTS, true)
            || (str_ends_with($state, ':hover') && in_array(substr($state, 0, -6), self::VARIANTS, true));
    }

    public static function valid(string $part, string $state, string $name, string $value, bool $bound = false): bool
    {
        $menu = in_array($part, self::MENU, true);
        $surface = in_array($part, self::SURFACES, true);
        $control = in_array($part, self::CONTROLS, true);
        $background = in_array($part, self::BACKGROUNDS, true);
        return match ($name) {
            'color' => ($control || $surface || $menu || in_array($part, self::TABLE, true))
                && self::color($value, 1, false),
            'background-color' => self::color($value, match (true) {
                // Only declared opacity choices can go below the raw stylesheet minimum.
                $bound && in_array($part, ['sidebar', 'card'], true) => self::MIN_BOUND_OPACITY,
                isset(self::GLASS[$part]) => 0.70,
                $surface || $control => 1,
                default => 0,
            }),
            'border-color' => ($surface || $control || $part === 'table') && self::color($value),
            'background-image' => $background && self::background($value),
            'background-size' => $background && in_array($value, ['cover', 'contain', '200% 200%'], true),
            'background-position' => $background && (in_array($value, ['center', 'top', 'bottom'], true)
                || preg_match('/\A(?:\d{1,2}|100)% (?:\d{1,2}|100)%\z/', $value)),
            'border-radius' => ($surface || $control || $menu) && (self::px($value, 0, 24)
                || (($part === 'button' || $menu) && $value === '999px')),
            'border-width' => ($surface || ($control && ($part !== 'button' || str_starts_with($state, 'outline'))))
                && self::px($value, 0, 2),
            'box-shadow' => $surface ? self::shadow($value)
                : ($menu && $state === 'current' && self::shadow($value, true)),
            'backdrop-filter' => isset(self::GLASS[$part]) && ($value === 'none'
                || (preg_match('/\Ablur\((\d{1,2}px)\)\z/', $value, $m) && self::px($m[1], 0, self::MAX_BLUR))),
            'width' => $part === 'sidebar' && self::px($value, 208, 288),
            'margin' => $part === 'sidebar' && self::px($value, 0, 16),
            'padding-block' => $menu && self::px($value, 6, 12),
            'font-weight' => $menu && in_array($value, ['400', '500', '600', '700'], true),
            'transition' => ($menu || $part === 'button')
                && preg_match('/\A(?:color|background-color|border-color) (\d{1,3})ms (?:linear|ease|ease-in-out)\z/', $value, $m)
                && (int) $m[1] <= 300,
            default => false,
        };
    }

    private static function px(string $value, int $min, int $max): bool
    {
        return ($value === '0' || preg_match('/\A-?\d{1,3}px\z/', $value))
            && (int) $value >= $min && (int) $value <= $max;
    }

    private static function color(string $color, float $minimum = 0, bool $alpha = true): bool
    {
        if (preg_match('/\A#[0-9a-fA-F]{6}\z/', $color)) {
            return true;
        }
        if (preg_match('/\Avar\(--([a-z-]+)\)\z/', $color, $m)) {
            return in_array($m[1], AdminAppearanceService::COLORS, true);
        }
        return $alpha && preg_match('/\Argba\((\d{1,3}),(\d{1,3}),(\d{1,3}),((?:0|1|0?\.\d{1,2}|1\.0{1,2}))\)\z/', $color, $m)
            && max((int) $m[1], (int) $m[2], (int) $m[3]) <= 255 && (float) $m[4] >= $minimum;
    }

    private static function background(string $value): bool
    {
        if ($value === 'none' || preg_match('/\Aasset\(\d{2}\)\z/', $value)) {
            return true;
        }
        if (!preg_match('/\Alinear-gradient\((\d{1,3})deg,(.+)\)(?:,asset\(\d{2}\))?\z/U', $value, $parts)
            || (int) $parts[1] > 360) {
            return false;
        }
        // Exactly two colors. Commas inside rgba() belong to the color itself.
        $colors = preg_split('/,(?![^()]*\))/', $parts[2]);
        return count($colors) === 2 && self::color($colors[0]) && self::color($colors[1]);
    }

    private static function shadow(string $value, bool $indicator = false): bool
    {
        if (!$indicator && $value === 'none') {
            return true;
        }
        if (!preg_match('/\A(inset )?(\S+) (\S+) (\S+) (\S+)\z/', $value, $parts)) {
            return false;
        }
        return self::px($parts[2], $indicator ? 1 : -16, $indicator ? 5 : 16)
            && self::px($parts[3], $indicator ? 0 : -16, $indicator ? 0 : 16)
            && self::px($parts[4], 0, $indicator ? 0 : 32) && (!$indicator || $parts[1] !== '')
            && self::color($parts[5]);
    }
}
