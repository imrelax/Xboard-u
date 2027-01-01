<?php

namespace App\Services\AdminAppearance;

use App\Exceptions\ApiException;
use stdClass;

/** CSS targets are fixed. Script parameters are data for the package module only. */
final class AppearanceBindings
{
    private const SYSTEM_FIELDS = ['theme_color', 'background_url'];
    // Existing packages can keep their per-surface fields. A shared field replaces both.
    public const SHARED = [
        'sidebar.opacity' => 'glass.opacity', 'card.opacity' => 'glass.opacity',
        'sidebar.blur' => 'glass.blur', 'card.blur' => 'glass.blur',
    ];
    private const MAX_FIELDS = 32;
    private const MAX_OPTIONS = 16;
    private const TARGETS = [
        'sidebar.width' => ['sidebar', 'width'],
        'sidebar.margin' => ['sidebar', 'margin'],
        'sidebar.opacity' => ['sidebar', 'background-color'],
        'sidebar.blur' => ['sidebar', 'backdrop-filter'],
        'menu.radius' => ['menu-item', 'border-radius'],
        'menu.padding' => ['menu-item', 'padding-block'],
        'card.radius' => ['card', 'border-radius'],
        'card.opacity' => ['card', 'background-color'],
        'card.blur' => ['card', 'backdrop-filter'],
        'glass.opacity' => ['glass', 'background-color'],
        'glass.blur' => ['glass', 'backdrop-filter'],
    ];
    private const RESERVED = ['id', 'expected', 'revision', 'active', 'configs', 'settings',
        'custom', 'constructor', 'prototype', '__proto__', 'custom_html'];
    private const FIELD = ['field_name', 'field_type', 'label', 'bind', 'select_options', 'default_value'];

    /** Keep declaration order. Normalize objects before comparing independent manifest reads. */
    public static function normalize(mixed $configs, bool $hasScript = false): array
    {
        if (!is_array($configs) || !array_is_list($configs) || !$configs
            || count($configs) > self::MAX_FIELDS) {
            self::invalid('configs');
        }
        $seen = $bound = $switches = $result = [];
        foreach ($configs as $i => $raw) {
            $path = "configs[$i]";
            $field = self::map($raw, $path);
            $key = $field['field_name'] ?? null;
            if (!self::identifier($key) || isset($seen[$key])) {
                self::invalid("$path.field_name");
            }
            $seen[$key] = true;
            if (in_array($key, self::SYSTEM_FIELDS, true)) {
                if ($key === 'theme_color' && array_key_exists('select_options', $field)) {
                    $field['select_options'] = self::options($field['select_options'], $path, null);
                }
                $allowed = $key === 'theme_color' ? ['field_name', 'select_options'] : ['field_name'];
                if (array_diff(array_keys($field), $allowed)) {
                    self::invalid($path);
                }
            } else {
                $bind = $field['bind'] ?? null;
                if (!is_string($bind) || isset($bound[$bind])) {
                    self::invalid("$path.bind");
                }
                $script = str_starts_with($bind, 'script.');
                if ($script ? (!$hasScript || !self::identifier(substr($bind, 7))) : !isset(self::TARGETS[$bind])) {
                    self::invalid("$path.bind");
                }
                $bound[$bind] = true;
                $allowed = $script ? [...self::FIELD, 'group', 'enabled_by'] : self::FIELD;
                if (array_diff(array_keys($field), $allowed)) {
                    self::invalid($path);
                }
                $field['label'] = self::label($field['label'] ?? null, "$path.label", 40);
                if (array_key_exists('group', $field)) {
                    $field['group'] = self::label($field['group'], "$path.group", 40);
                }
                $type = $field['field_type'] ?? null;
                if ($script && $type === 'switch') {
                    if (!is_bool($field['default_value'] ?? null) || array_key_exists('select_options', $field)
                        || array_key_exists('enabled_by', $field)) {
                        self::invalid($path);
                    }
                    $switches[$key] = true;
                } elseif ($type === 'select') {
                    // A disabled select retains its value. Only earlier switches can control it.
                    if (array_key_exists('enabled_by', $field)
                        && (!is_string($field['enabled_by']) || !isset($switches[$field['enabled_by']]))) {
                        self::invalid("$path.enabled_by");
                    }
                    $field['select_options'] = self::options($field['select_options'] ?? null, $path, $bind);
                    if (!is_string($field['default_value'] ?? null)
                        || !isset($field['select_options'][$field['default_value']])) {
                        self::invalid("$path.default_value");
                    }
                } else {
                    self::invalid("$path.field_type");
                }
            }
            $result[] = $field;
        }
        if ((isset($bound['glass.opacity']) || isset($bound['glass.blur'])) && array_intersect_key($bound, self::SHARED)) {
            self::invalid('configs / glass');
        }
        return $result;
    }

    private static function identifier(mixed $key): bool
    {
        return is_string($key) && preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $key)
            && !in_array($key, self::RESERVED, true);
    }

    private static function map(mixed $value, string $path): array
    {
        if ($value instanceof stdClass) {
            $value = (array) $value;
        }
        if (!is_array($value) || array_is_list($value)) {
            self::invalid($path);
        }
        return $value;
    }

    private static function label(mixed $value, string $path, int $limit): string
    {
        if (!is_string($value) || preg_match('/[<>\p{Cc}]/u', $value)) {
            self::invalid($path);
        }
        $value = preg_replace('/\A\s+|\s+\z/u', '', $value);
        if ($value === '' || mb_strlen($value) > $limit) {
            self::invalid($path);
        }
        return $value;
    }

    private static function options(mixed $raw, string $path, ?string $bind): array
    {
        $path .= '.select_options';
        $options = self::map($raw, $path);
        if (count($options) < 2 || count($options) > self::MAX_OPTIONS
            || ($bind === null && !array_key_exists('default', $options))) {
            self::invalid($path);
        }
        $result = [];
        foreach ($options as $value => $label) {
            $label = self::label($label, $path, 32);
            if (!is_string($value) || in_array($label, $result, true)
                || ($bind === null ? !in_array($value, AppearanceSettings::COLORS, true)
                    : !self::allowed($bind, $value))) {
                self::invalid($path);
            }
            $result[$value] = $label;
        }
        return $result;
    }

    private static function allowed(string $bind, string $value): bool
    {
        if (str_starts_with($bind, 'script.')) {
            // Avoid integer-like map keys. PHP casts them and JS reorders them.
            return preg_match('/\A(?:[A-Za-z][A-Za-z0-9_.-]{0,31}|[0-9]{1,8}\.[0-9]{1,6})\z/', $value)
                && !in_array($value, ['constructor', 'prototype'], true);
        }
        if ($value === 'inherit') {
            return true;
        }
        [$part, $property] = self::TARGETS[$bind];
        if ($property === 'background-color') {
            return preg_match('/\A(?:0\.[0-9]{2}|1\.00)\z/', $value)
                && (float) $value >= AppearanceValues::MIN_BOUND_OPACITY;
        }
        if ($property === 'backdrop-filter' && $value === 'none') {
            return true;
        }
        // The existing CSS parser accepts additional spellings, e.g. 0, -0px and 08px.
        if (!preg_match('/\A(?:0|[1-9][0-9]{0,2})px\z/', $value)) {
            return false;
        }
        if ($property === 'backdrop-filter') {
            return $value !== '0px' && (int) $value <= AppearanceValues::MAX_BLUR;
        }
        return AppearanceValues::valid($part, 'base', $property, $value);
    }

    /** Validate the source color even when the default is "inherit". */
    public static function validateAgainstRules(array $configs, array $modes): void
    {
        foreach ($configs as $index => $field) {
            [$part, $property] = self::TARGETS[$field['bind'] ?? ''] ?? [null, null];
            if ($part === 'glass' || $property !== 'background-color') {
                continue;
            }
            foreach ($modes as $mode => $parts) {
                $color = $parts[$part]['base'][$property] ?? '';
                if (!str_starts_with($color, '#') && !str_starts_with($color, 'rgba(')) {
                    self::invalid("configs[$index] / $mode / $part.$property");
                }
            }
        }
    }

    /** Return patched rules and the shared glass choices separately. Neither changes the manifest. */
    public static function apply(array $modes, array $configs, array $choices): array
    {
        self::validateAgainstRules($configs, $modes);
        $glass = [];
        foreach ($configs as $field) {
            if (!isset(self::TARGETS[$field['bind'] ?? ''])) {
                continue;
            }
            $choice = $choices[$field['field_name']] ?? $field['default_value'];
            if (!is_string($choice) || !isset($field['select_options'][$choice])) {
                AppearanceStorage::broken();
            }
            if ($choice === 'inherit') {
                continue;
            }
            [$part, $property] = self::TARGETS[$field['bind']];
            if ($part === 'glass') {
                $glass[$property] = $choice;
                continue;
            }
            foreach ($modes as $mode => $parts) {
                $states = $parts[$part] ?? [];
                $value = match ($property) {
                    'background-color' => self::withAlpha($states['base'][$property], $choice),
                    'backdrop-filter' => $choice === 'none' ? 'none' : "blur($choice)",
                    default => $choice,
                };
                // Also replace explicit menu overrides so a hover cannot undo the chosen shape.
                foreach (['base', 'hover', 'current'] as $state) {
                    if ($state !== 'base' && !isset($states[$state][$property])) {
                        continue;
                    }
                    if (!AppearanceValues::target($part, $state)
                        || !AppearanceValues::valid($part, $state, $property, $value, bound: true)) {
                        AppearanceStorage::broken();
                    }
                    $modes[$mode][$part][$state][$property] = $value;
                }
            }
        }
        return [$modes, $glass];
    }

    private static function withAlpha(string $color, string $alpha): string
    {
        // Both input forms have already passed AppearanceValues::valid().
        $rgb = $color[0] === '#'
            ? implode(',', sscanf($color, '#%02x%02x%02x'))
            : substr($color, 5, strrpos($color, ',') - 5);
        return "rgba($rgb,$alpha)";
    }

    private static function invalid(string $path): never
    {
        throw new ApiException(__('appearance.invalid', ['field' => $path]), 422);
    }
}
