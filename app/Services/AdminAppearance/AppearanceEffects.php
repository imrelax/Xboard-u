<?php

namespace App\Services\AdminAppearance;

use App\Exceptions\ApiException;
use stdClass;

/** ZIP declarations choose panel presets. Only fixed names and validated values reach CSS. */
final class AppearanceEffects
{
    private const INTERACTIONS = [
        'menu' => 'slide', 'sidebar' => 'smooth', 'page' => 'fade', 'card' => 'rise',
        'cardHover' => 'lift', 'button' => 'press', 'dialog' => 'fade', 'dropdown' => 'fade',
        'tableRow' => 'highlight',
    ];

    /** Uploads contain JSON objects, while stored manifests are read as associative arrays. */
    private static function fields(mixed $value, string $path, array $allowed): array
    {
        if ($value instanceof stdClass) {
            $value = (array) $value;
        }
        if (!is_array($value) || array_is_list($value)) {
            self::invalid($path, $allowed);
        }
        foreach ($value as $key => $_) {
            if (!in_array($key, $allowed, true)) {
                self::invalid($path . '.' . $key, $allowed);
            }
        }
        return $value;
    }

    public static function normalize(mixed $value): array
    {
        $effects = self::fields($value, 'effects', ['interactions']);
        $items = self::fields($effects['interactions'], 'effects.interactions', array_keys(self::INTERACTIONS));
        $selected = [];
        foreach (self::INTERACTIONS as $key => $preset) {
            if (!array_key_exists($key, $items)) {
                continue;
            }
            if ($items[$key] !== $preset) {
                self::invalid('effects.interactions.' . $key, [$preset]);
            }
            $selected[$key] = $preset;
        }
        return ['interactions' => $selected];
    }

    public static function variables(array $effects): array
    {
        $vars = ['--xb-fx-version' => '1'];
        foreach (self::INTERACTIONS as $key => $preset) {
            if (isset($effects['interactions'][$key])) {
                $suffix = match ($key) {
                    'cardHover' => 'card-hover',
                    'tableRow' => 'table-row',
                    default => $key,
                };
                $vars['--xb-fx-' . $suffix] = $preset;
            }
        }
        return $vars;
    }

    private static function invalid(string $path, array $allowed): never
    {
        throw new ApiException(__('appearance.effect', [
            'field' => mb_substr($path, 0, 100), 'values' => implode(', ', $allowed),
        ]), 422);
    }
}
