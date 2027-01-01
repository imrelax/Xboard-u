<?php

namespace App\Services\AdminAppearance;

use App\Exceptions\ApiException;
use Illuminate\Support\Str;

/** Effective form values, sparse database overrides and the public runtime have different shapes. */
final class AppearanceSettings
{
    private const DEFAULTS = ['theme_color' => 'default', 'background_url' => ''];
    public const COLORS = ['default', 'green', 'blue', 'purple', 'orange', 'darkblue'];

    public static function read(array $library, string $id, ?array $configs = null): array
    {
        $stored = (array) ($library['settings'][$id] ?? []);
        if ($configs !== null) {
            return self::effective($stored, $configs);
        }
        try {
            return $stored ? self::validate($stored) : self::DEFAULTS;
        } catch (ApiException) {
            // Retain the legacy two-key fallback for existing themes.
            return self::DEFAULTS;
        }
    }

    private static function validBackground(mixed $url): bool
    {
        return is_string($url) && strlen($url) <= 2048 && ($url === '' || (
            !preg_match('/[\x00-\x20\x7F<>"\\\\]/', $url) && Str::isUrl($url, ['https'])
            && parse_url($url, PHP_URL_HOST) && parse_url($url, PHP_URL_USER) === null
        ));
    }

    private static function validChoice(array $field, mixed $value): bool
    {
        return $field['field_type'] === 'switch'
            ? is_bool($value)
            : is_string($value) && isset($field['select_options'][$value]);
    }

    /** An invalid stored choice only affects its own field. Never persist defaults on read. */
    private static function effective(array $values, array $configs): array
    {
        $result = self::DEFAULTS + ['custom' => []];
        $custom = (array) ($values['custom'] ?? []);
        foreach ($configs as $field) {
            $name = $field['field_name'];
            if ($name === 'theme_color') {
                $color = $values[$name] ?? null;
                if (in_array($color, self::COLORS, true)
                    && (!isset($field['select_options']) || isset($field['select_options'][$color]))) {
                    $result[$name] = $color;
                }
            } elseif ($name === 'background_url') {
                $url = $values[$name] ?? '';
                if (self::validBackground($url)) {
                    $result[$name] = $url;
                }
            } else {
                $choice = $custom[$name] ?? null;
                $result['custom'][$name] = self::validChoice($field, $choice)
                    ? $choice : $field['default_value'];
            }
        }
        return $result;
    }

    public static function validate(array $values, ?array $configs = null): array
    {
        $allowed = $configs === null ? self::DEFAULTS : self::DEFAULTS + ['custom' => []];
        if (array_diff_key($values, $allowed) || !array_key_exists('background_url', $values)
            || !in_array($values['theme_color'] ?? null, self::COLORS, true)) {
            throw new ApiException(__('appearance.settings'), 422);
        }
        // Laravel turns an empty text input into null.
        $values['background_url'] ??= '';
        if (!self::validBackground($values['background_url'])) {
            throw new ApiException(__('appearance.background'), 422);
        }
        if ($configs === null) {
            return self::runtime($values);
        }
        if (!array_key_exists('custom', $values)) {
            throw new ApiException(__('appearance.refresh'), 409);
        }
        if (!is_array($values['custom'])) {
            self::invalid('custom');
        }
        // Require the entire declared form, including neutral values for hidden system fields.
        $result = self::effective($values, $configs);
        foreach (self::DEFAULTS as $key => $_) {
            if ($values[$key] !== $result[$key]) {
                self::invalid($key);
            }
        }
        foreach ($result['custom'] as $key => $choice) {
            if (($values['custom'][$key] ?? null) !== $choice) {
                self::invalid("custom.$key");
            }
        }
        if (array_diff_key($values['custom'], $result['custom'])) {
            self::invalid('custom');
        }
        return $result;
    }

    private static function invalid(string $field): never
    {
        throw new ApiException(__('appearance.choice', ['field' => "settings.$field"]), 422);
    }

    public static function runtime(array $settings, ?array $configs = null): array
    {
        $runtime = ['theme_color' => $settings['theme_color'], 'background_url' => $settings['background_url']];
        foreach ($configs ?? [] as $field) {
            if (str_starts_with($field['bind'] ?? '', 'script.')) {
                $runtime['script'][substr($field['bind'], 7)] = $settings['custom'][$field['field_name']];
            }
        }
        return $runtime;
    }

    public static function form(array $settings): array
    {
        if (isset($settings['custom'])) {
            $settings['custom'] = (object) $settings['custom'];
        }
        return $settings;
    }

    private static function overrides(array $settings, ?array $configs): array
    {
        $record = self::runtime($settings);
        foreach ($configs ?? [] as $field) {
            $name = $field['field_name'];
            if (isset($field['bind']) && $settings['custom'][$name] !== $field['default_value']) {
                $record['custom'][$name] = $settings['custom'][$name];
            }
        }
        return $record;
    }

    /** Only an explicit, valid choice in the installed revision can be carried or reset. */
    public static function migrate(array $library, string $id, ?array $old, ?array $new): array
    {
        $previous = self::overrides(self::read($library, $id, $old), $old);
        $fields = array_column($new ?? [], null, 'field_name');
        $system = $new === null ? self::runtime($previous) : self::effective($previous, $new);
        $reset = [];
        $kept = [];
        $order = $old ?? [['field_name' => 'theme_color'], ['field_name' => 'background_url']];
        foreach ($order as $field) {
            $key = $field['field_name'];
            if (isset(self::DEFAULTS[$key])) {
                if ($previous[$key] !== $system[$key]) {
                    $reset[] = $key;
                }
                continue;
            }
            if (!isset($previous['custom'][$key])) {
                continue;
            }
            $choice = $previous['custom'][$key];
            $next = $fields[$key] ?? null;
            if ($next && $next['field_type'] === $field['field_type'] && $next['bind'] === $field['bind']
                && self::validChoice($next, $choice)) {
                $kept[$key] = $choice;
            } else {
                $reset[] = $key;
            }
        }
        $settings = $new === null ? $system : self::effective(self::runtime($system) + ['custom' => $kept], $new);
        return ['settings' => $settings, 'reset_fields' => $reset];
    }

    public static function put(array &$library, string $id, array $settings, ?array $configs = null): void
    {
        $record = self::overrides($settings, $configs);
        if ($record === self::DEFAULTS) {
            unset($library['settings'][$id]);
        } else {
            $library['settings'][$id] = $record;
        }
    }
}
