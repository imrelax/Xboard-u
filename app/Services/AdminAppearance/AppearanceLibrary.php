<?php

namespace App\Services\AdminAppearance;

use App\Exceptions\ApiException;
use App\Models\Setting;
use JsonException;
use stdClass;

final class AppearanceLibrary
{
    public const KEY = 'admin_appearance';

    /** Preserve JSON containers until the individual entry has been validated. */
    public static function read(bool $lock = false): array
    {
        $query = Setting::query()->useWritePdo()->toBase()->where('name', self::KEY);
        $row = ($lock ? $query->lockForUpdate() : $query)->first(['value']);
        if (!$row) {
            return ['exists' => false, 'active' => 'default', 'themes' => [], 'settings' => []];
        }
        try {
            $value = json_decode((string) $row->value, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $value = null;
        }
        if (!$value instanceof stdClass || array_diff_key((array) $value, ['active' => 1, 'themes' => 1, 'settings' => 1])
            || (isset($value->active) && !is_string($value->active))
            || (property_exists($value, 'settings') && !$value->settings instanceof stdClass && $value->settings !== [])
            || (!(($value->themes ?? null) instanceof stdClass) && ($value->themes ?? null) !== [])) {
            throw new ApiException(__('appearance.corrupt'), 409);
        }
        return [
            'exists' => true, 'active' => $value->active ?? null, 'themes' => (array) $value->themes,
            'settings' => (array) ($value->settings ?? []),
        ];
    }

    public static function validId(mixed $id): bool
    {
        return is_string($id) && $id !== 'default' && preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/', $id);
    }

    public static function validVersion(mixed $version): bool
    {
        return is_string($version) && preg_match('/\A(?:0|[1-9]\d{0,3})(?:\.(?:0|[1-9]\d{0,3})){2}\z/', $version);
    }

    public static function validRevision(mixed $revision): bool
    {
        return is_string($revision) && preg_match('/\A[a-f0-9]{32}\z/', $revision);
    }

    public static function validDigest(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/', $value);
    }

    public static function validReference(string $id, mixed $entry): bool
    {
        return $entry instanceof stdClass && count((array) $entry) === 5 && ($entry->schema ?? null) === 2
            && self::validDigest($entry->manifest_sha256 ?? null)
            && ($entry->id ?? null) === $id && self::validId($id)
            && self::validVersion($entry->version ?? null) && self::validRevision($entry->revision ?? null);
    }

    /** Includes suspicious pointers so neither removal nor cleanup assumes an empty library. */
    public static function references(array $themes): array
    {
        $refs = [];
        $ambiguous = false;
        foreach ($themes as $id => $theme) {
            $item = (array) $theme;
            if (($item['schema'] ?? null) !== 2 && !array_key_exists('revision', $item)) {
                continue;
            }
            if (!self::validReference((string) $id, $theme)) {
                $ambiguous = true;
            }
            $revision = $item['revision'] ?? null;
            if (self::validRevision($revision)) {
                if (array_key_exists($revision, $refs) || !self::validReference((string) $id, $theme)) {
                    $ambiguous = true;
                    $refs[$revision] = null;
                } else {
                    $refs[$revision] = $theme;
                }
            }
        }
        return [$refs, $ambiguous];
    }
}
