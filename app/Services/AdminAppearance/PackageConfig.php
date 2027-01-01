<?php

namespace App\Services\AdminAppearance;

use App\Exceptions\ApiException;
use App\Services\AdminAppearanceService;
use JsonException;
use stdClass;

final class PackageConfig
{
    public static function parse(string $raw, bool $hasScript = false): array
    {
        try {
            $value = json_decode($raw, false, 16, JSON_THROW_ON_ERROR);
            // JSON grammar is already checked. Walk names before relying on the
            // decoded object, including equivalent escaped spellings of a key.
            $stack = [];
            if (preg_match_all('~"(?:[^"\\\\]++|\\\\.)*+"\s*:?|[{}]~s', $raw, $tokens) === false) {
                self::invalid('config.json');
            }
            foreach ($tokens[0] as $token) {
                if ($token === '{') {
                    $stack[] = [];
                } elseif ($token === '}') {
                    array_pop($stack);
                } elseif (str_ends_with($token, ':')) {
                    $name = json_decode(substr($token, 0, -1), true, 2, JSON_THROW_ON_ERROR);
                    $index = count($stack) - 1;
                    if (isset($stack[$index][$name])) {
                        self::invalid('config.json / ' . $name);
                    }
                    $stack[$index][$name] = true;
                }
            }
        } catch (JsonException) {
            self::invalid('config.json');
        }
        if (!$value instanceof stdClass) {
            self::invalid('config.json');
        }
        $config = (array) $value;
        foreach (['light', 'dark', 'appearance'] as $key) {
            if (array_key_exists($key, $config)) {
                if (!$config[$key] instanceof stdClass) {
                    self::invalid($key);
                }
                $config[$key] = (array) $config[$key];
            }
        }
        return self::validate($config, $hasScript);
    }

    public static function validate(array $config, bool $hasScript = false): array
    {
        $fields = ['schema', 'type', 'id', 'name', 'version', 'author', 'description', 'light', 'dark', 'appearance', 'configs', 'effects'];
        $unknown = array_diff(array_keys($config), $fields);
        if ($unknown) {
            self::invalid((string) reset($unknown));
        }
        if (($config['schema'] ?? null) !== 2 || ($config['type'] ?? null) !== 'admin-appearance') {
            self::invalid('config.json / schema, type');
        }
        if (!AppearanceLibrary::validId($config['id'] ?? null)) {
            self::invalid('id');
        }
        if (!AppearanceLibrary::validVersion($config['version'] ?? null)) {
            self::invalid('version');
        }
        foreach (['name' => 80, 'author' => 80, 'description' => 240] as $key => $length) {
            if ($key !== 'name' && !array_key_exists($key, $config)) {
                continue;
            }
            $text = $config[$key] ?? null;
            if (!is_string($text) || preg_match('/\p{Cc}/u', $text) || mb_strlen(trim($text)) > $length
                || ($key === 'name' && trim($text) === '')) {
                self::invalid($key);
            }
            $config[$key] = trim($text);
        }
        if (array_key_exists('configs', $config)) {
            $config['configs'] = AppearanceBindings::normalize($config['configs'], $hasScript);
        }
        if (array_key_exists('effects', $config)) {
            $config['effects'] = AppearanceEffects::normalize($config['effects']);
        }
        AdminAppearanceService::validateOptions($config);
        return $config;
    }

    private static function invalid(string $field): never
    {
        throw new ApiException(__('appearance.invalid', ['field' => mb_substr($field, 0, 80)]), 422);
    }
}
