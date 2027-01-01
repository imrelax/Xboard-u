<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Services\AdminAppearance\AppearanceCss;
use App\Services\AdminAppearance\AppearanceDisk;
use App\Services\AdminAppearance\AppearanceExtension;
use App\Services\AdminAppearance\AppearanceLibrary;
use App\Services\AdminAppearance\AppearancePackage;
use App\Services\AdminAppearance\AppearanceRenderer;
use App\Services\AdminAppearance\AppearanceSettings;
use App\Services\AdminAppearance\AppearanceStorage;
use App\Services\AdminAppearance\AppearanceWriter;
use App\Support\ThemeUpdate;
use Illuminate\Support\Facades\Log;
use stdClass;
use Throwable;

final class AdminAppearanceService
{
    public const COLORS = [
        'background', 'foreground', 'card', 'card-foreground', 'popover', 'popover-foreground',
        'primary', 'primary-foreground', 'secondary', 'secondary-foreground', 'muted', 'muted-foreground',
        'accent', 'accent-foreground', 'destructive', 'destructive-foreground', 'border', 'input', 'input-bg',
        'ring', 'sidebar', 'sidebar-foreground', 'sidebar-border', 'sidebar-accent', 'sidebar-accent-foreground',
        'xb-surface', 'xb-heading', 'xb-panel', 'xb-raised', 'xb-accent-soft', 'xb-border-accent', 'xb-accent', 'xb-scrollbar',
    ];
    private const META = ['id', 'name', 'version', 'author', 'description'];
    private const FONTS = [
        'system' => null, 'sans' => 'sans-serif', 'serif' => 'serif', 'mono' => 'monospace',
    ];
    private const SHADOWS = [
        'default' => null, 'none' => 'none', 'soft' => '0 2px 8px rgb(0 0 0 / 0.08)',
        'medium' => '0 4px 14px rgb(0 0 0 / 0.16)',
    ];

    public function __construct(
        private readonly AppearanceStorage $storage,
        private readonly AppearanceWriter $writer,
    ) {
    }

    public function currentCss(): string
    {
        return $this->currentAppearance()['css'];
    }

    /** Use one snapshot for the stylesheet and the active theme's preferences. */
    public function currentAppearance(): array
    {
        try {
            $library = AppearanceLibrary::read();
            $id = $library['active'];
            if (!is_string($id)) {
                return ['css' => ''];
            }
            $entry = $library['themes'][$id] ?? null;
            $disk = ($entry->schema ?? null) === 2 ? $this->storage->inspect($library['themes']) : null;
            $result = $this->resolve($id, $library, $disk);
            return [
                'css' => $result['css'],
                'settings' => AppearanceSettings::runtime($result['settings'], $result['theme']['configs'] ?? null),
                'descriptor' => [
                    'id' => $id, 'revision' => $result['manifest']['revision'] ?? null,
                    'extension' => $result['extension'],
                ],
            ];
        } catch (Throwable $e) {
            // Only the appearance read is optional. Login and the rest of the controller still run.
            Log::notice('Admin appearance fallback', ['exception' => $e::class]);
            return ['css' => ''];
        }
    }

    public function listing(): array
    {
        $library = AppearanceLibrary::read();
        $disk = $this->storage->inspect($library['themes']);
        $path = base_path('theme/Xboard/config.json');
        $builtin = is_readable($path) ? json_decode(file_get_contents($path), true) : null;
        $cards = [[
            'id' => 'default', 'kind' => 'builtin', 'name' => 'Xboard', 'extension' => 'none',
            'version' => is_string($builtin['version'] ?? null) ? $builtin['version'] : '2.5.1',
            'expected' => $this->expected($library, 'default'),
            'settings' => AppearanceSettings::read($library, 'default'),
        ]];
        $invalid = $damaged = [];
        foreach ($library['themes'] as $key => $entry) {
            $id = (string) $key;
            $zip = ($entry->schema ?? null) === 2;
            if ($zip && $disk->state === 'unavailable' && AppearanceLibrary::validReference($id, $entry)) {
                continue;
            }
            try {
                $result = $this->resolve($id, $library, $disk);
                $theme = $result['theme'];
                $card = array_intersect_key($theme, array_flip(self::META));
                $card['extension'] = $result['extension'];
                $card['settings'] = AppearanceSettings::form($result['settings']);
                if ($zip && isset($theme['configs'])) {
                    $card['configs'] = $theme['configs'];
                }
                $card['kind'] = $zip ? 'zip' : 'json';
                $card['expected'] = $this->expected($library, $id);
                if ($zip) {
                    $card['revision'] = $entry->revision;
                }
                $cards[] = $card;
            } catch (Throwable $e) {
                $invalid[] = $id;
                Log::notice('Isolated admin appearance', ['exception' => $e::class]);
                if ($zip && AppearanceLibrary::validReference($id, $entry) && $disk->owns($entry->revision, $id)) {
                    $damaged[] = [
                        'id' => $id, 'revision' => $entry->revision, 'expected' => $this->expected($library, $id, true),
                        'canDelete' => $id !== $library['active'] && $this->storage->removable($disk, $entry->revision),
                    ];
                }
            }
        }
        $active = $library['active'];
        return [
            'active' => in_array($active, array_column($cards, 'id'), true) ? $active : null,
            'themes' => $cards, 'invalid' => $invalid, 'invalidPackages' => $damaged, 'zipStorage' => $disk->state,
        ];
    }

    private function expected(array $library, string $id, bool $damaged = false): string
    {
        $active = $library['active'];
        return hash('sha256', json_encode([
            $id, $library['themes'][$id] ?? null, $damaged, $active,
            $library['settings'][$id] ?? null,
            is_string($active) ? ($library['themes'][$active] ?? null) : null,
        ], JSON_THROW_ON_ERROR));
    }

    private function manifest(string $id, mixed $entry, ?AppearanceDisk $disk, bool $full): array
    {
        if (!AppearanceLibrary::validReference($id, $entry) || !$disk?->owns($entry->revision, $id)) {
            AppearanceStorage::broken();
        }
        $path = $disk->root . '/releases/' . $entry->revision;
        $manifest = $this->storage->manifest($path, $entry);
        $this->storage->verifyFiles($path, $manifest, $full);
        return $manifest;
    }

    /** Resolve the form and CSS from one revision and one selection, including a pending save. */
    private function resolve(string $id, array $library, ?AppearanceDisk $disk, ?array $submitted = null): array
    {
        $entry = $library['themes'][$id] ?? null;
        $theme = $manifest = null;
        if ($id !== 'default') {
            if (($entry->schema ?? null) === 1) {
                $raw = (array) $entry;
                foreach (['light', 'dark', 'appearance'] as $section) {
                    if (($raw[$section] ?? null) instanceof stdClass) {
                        $raw[$section] = (array) $raw[$section];
                    }
                }
                $theme = $this->theme($raw, $id);
            } else {
                $manifest = $this->manifest($id, $entry, $disk, false);
                $theme = $manifest['config'];
            }
        }

        $configs = $theme['configs'] ?? null;
        $settings = $submitted === null
            ? AppearanceSettings::read($library, $id, $configs)
            : AppearanceSettings::validate($submitted, $configs);
        $css = $theme === null ? '' : $this->css($theme);
        if ($manifest !== null) {
            $css = AppearanceRenderer::render($manifest, $css, $settings['custom'] ?? []);
        }
        $extension = AppearanceExtension::type($manifest['extension']['files'] ?? []);
        return compact('theme', 'manifest', 'css', 'settings', 'extension');
    }

    public function upload(string $json): void
    {
        $input = json_decode($json);
        if (!$input instanceof stdClass) {
            throw new ApiException(__('appearance.file'), 422);
        }
        $fields = (array) $input;
        foreach (['light', 'dark', 'appearance'] as $section) {
            if (!array_key_exists($section, $fields)) {
                continue;
            }
            if (!$fields[$section] instanceof stdClass) {
                self::invalid($section);
            }
            $fields[$section] = (array) $fields[$section];
            if (!$fields[$section]) {
                unset($fields[$section]);
            }
        }
        $theme = $this->theme($fields);
        $this->writer->save('upload', function (array &$library) use ($theme) {
            $this->canAdd($library, $theme['id']);
            unset($library['settings'][$theme['id']]);
            $library['themes'][$theme['id']] = $theme;
            return [];
        });
    }

    private function canAdd(array $library, string $id): void
    {
        if (array_key_exists($id, $library['themes'])) {
            throw new ApiException(__('appearance.duplicate'), 409);
        }
        if ($library['active'] === $id) {
            throw new ApiException(__('appearance.orphan'), 409);
        }
        if (count($library['themes']) >= 10) {
            throw new ApiException(__('appearance.limit'), 422);
        }
    }

    private function existing(array $library, string $id, ?string $revision): mixed
    {
        if ($id === 'default' && $revision === null) {
            return null;
        }
        $entry = $library['themes'][$id] ?? throw new ApiException(__('appearance.missing'), 409);
        if (($entry->schema ?? null) === 2) {
            if (!AppearanceLibrary::validReference($id, $entry) || $entry->revision !== $revision) {
                throw new ApiException(__('appearance.conflict'), 409);
            }
        } elseif ($revision !== null) {
            throw new ApiException(__('appearance.conflict'), 409);
        }
        return $entry;
    }

    private function checkTrust(string $extension, bool $accepted): void
    {
        if ($extension === 'none' && $accepted) {
            throw new ApiException(__('appearance.settings'), 422);
        }
        if ($extension !== 'none' && !$accepted) {
            throw new ApiException(__('appearance.trust'), 409);
        }
    }

    public function uploadZip(
        string $path,
        ?string $confirmation = null,
        bool $acceptResets = false,
        bool $acceptExtension = false,
        ?int $adminId = null,
    ): array|bool {
        $initial = AppearanceLibrary::read();
        $disk = $this->storage->inspect($initial['themes']);
        $disk->writable();
        if ($acceptExtension && $confirmation === null) {
            throw new ApiException(__('appearance.settings'), 422);
        }
        if ($acceptResets && $confirmation === null) {
            throw new ApiException(__('appearance.conflict'), 409);
        }
        $stage = $old = $review = $migration = $expected = null;
        try {
            $package = (new AppearancePackage($this->storage))->prepare(
                $path, [new AppearanceCss(), 'compile'],
                function (array $config, string $to) use (
                    $path, $confirmation, $acceptResets, $acceptExtension, $adminId, $initial, $disk,
                    &$stage, &$old, &$review, &$migration, &$expected
                ) {
                    $id = $config['id'];
                    $entry = $initial['themes'][$id] ?? null;
                    if (AppearanceLibrary::validReference($id, $entry)) {
                        $old = $this->manifest($id, $entry, $disk, $confirmation !== null);
                        $migration = AppearanceSettings::migrate(
                            $initial, $id, $old['config']['configs'] ?? null, $config['configs'] ?? null
                        );
                        $reset = $migration['reset_fields'];
                        $expected = $this->expected($initial, $id);
                        $from = AppearanceExtension::type($old['extension']['files']);
                        $snapshot = json_encode([$expected, $reset, $from, $to, $adminId], JSON_THROW_ON_ERROR);
                        $review = ThemeUpdate::review(
                            $path, $confirmation, $id, $old['config']['name'], $entry->version, $config['version'],
                            $initial['active'] === $id, $snapshot, $entry->revision,
                        );
                        if ($review !== null) {
                            $review += [
                                'reset_fields' => $reset, 'expected' => $expected,
                                'from_extension' => $from, 'to_extension' => $to,
                            ];
                            return null;
                        }
                        $this->checkTrust($to, $acceptExtension);
                        if ($acceptResets !== (bool) $reset) {
                            throw new ApiException(__('appearance.refresh'), 409);
                        }
                    } else {
                        if ($confirmation !== null) {
                            throw new ApiException(__('appearance.conflict'), 409);
                        }
                        $this->canAdd($initial, $id);
                    }
                    return $stage = $this->storage->begin($disk, $initial['themes']);
                }
            );
            if ($review !== null) {
                return $review;
            }
            [$ref, $manifest] = $package;
            // Check the actual revision before publication, both with and without overrides.
            $variables = $this->css($manifest['config']);
            $css = AppearanceRenderer::render($manifest, $variables);
            $configs = $manifest['config']['configs'] ?? null;
            $choices = $migration['settings']['custom'] ?? [];
            if ($choices && $choices !== array_column($configs, 'default_value', 'field_name')) {
                $css = AppearanceRenderer::render($manifest, $variables, $choices);
            }
        } catch (Throwable $e) {
            if ($stage) {
                $this->storage->cleanup($stage['root'], $stage['revision'], true, $stage['inode']);
            }
            throw $e;
        }

        return $this->writer->save('upload', function (array &$library) use (
            $ref, $manifest, $stage, $expected, $old, $css, $configs, $migration
        ) {
            $id = $ref->id;
            $change = ['disk' => $stage['root'], 'ref' => $ref, 'manifest' => $manifest, 'result' => true];
            if ($old === null) {
                $this->canAdd($library, $id);
                unset($library['settings'][$id]);
            } else {
                // Conversion happens outside the lock. Recheck the revision and activation on the primary.
                $disk = $this->storage->inspect($library['themes']);
                $disk->writable($stage['root']);
                $entry = $this->existing($library, $id, $old['revision']);
                if ($this->expected($library, $id) !== $expected
                    || $this->manifest($id, $entry, $disk, false) !== $old) {
                    throw new ApiException(__('appearance.conflict'), 409);
                }
                $checked = AppearanceSettings::migrate($library, $id, $old['config']['configs'] ?? null, $configs);
                if ($checked !== $migration) {
                    throw new ApiException(__('appearance.conflict'), 409);
                }
                AppearanceSettings::put($library, $id, $checked['settings'], $configs);
                $change['remove'] = $old['revision'];
                if ($library['active'] === $id) {
                    $change['result'] = [
                        'active' => $id, 'revision' => $ref->revision, 'version' => $ref->version, 'css' => $css,
                        'settings' => AppearanceSettings::runtime($checked['settings']),
                        'extension' => AppearanceExtension::type($manifest['extension']['files']),
                    ];
                }
            }
            $library['themes'][$id] = $ref;
            return $change;
        }, $stage);
    }

    public function activate(
        string $id,
        ?string $revision = null,
        ?string $expected = null,
        bool $acceptExtension = false,
    ): array {
        return $this->apply($id, $revision, $expected, acceptExtension: $acceptExtension);
    }

    public function saveSettings(string $id, ?string $revision, ?string $expected, mixed $values): array|bool
    {
        if (!is_array($values)) {
            throw new ApiException(__('appearance.settings'), 422);
        }
        return $this->apply($id, $revision, $expected, $values);
    }

    /** Saving an inactive theme never switches the site. Both writes verify the same package and snapshot. */
    private function apply(
        string $id,
        ?string $revision,
        ?string $expected,
        ?array $settings = null,
        bool $acceptExtension = false,
    ): array|bool {
        $prepared = $identity = null;
        if ($revision !== null) {
            $initial = AppearanceLibrary::read();
            $entry = $this->existing($initial, $id, $revision);
            $disk = $this->storage->inspect($initial['themes']);
            $identity = $disk->identity;
            $prepared = $this->manifest($id, $entry, $disk, true);
        }
        $action = $settings === null ? 'activate' : 'settings';
        return $this->writer->save($action, function (array &$library) use (
            $id, $revision, $expected, $prepared, $identity, $settings, $acceptExtension
        ) {
            $this->existing($library, $id, $revision);
            if ($expected !== $this->expected($library, $id)) {
                throw new ApiException(__('appearance.conflict'), 409);
            }
            $disk = $revision === null ? null : $this->storage->inspect($library['themes']);
            $resolved = $this->resolve($id, $library, $disk, $settings);
            $change = ['result' => ['active' => $id, 'css' => $resolved['css'], 'extension' => $resolved['extension']]];
            if ($revision !== null) {
                if ($disk->identity !== $identity || $resolved['manifest'] !== $prepared) {
                    throw new ApiException(__('appearance.conflict'), 409);
                }
                $change['result']['revision'] = $revision;
                $change['disk'] = $identity;
            }
            if ($settings !== null) {
                AppearanceSettings::put($library, $id, $resolved['settings'], $resolved['theme']['configs'] ?? null);
                if ($library['active'] !== $id) {
                    $change['result'] = true;
                    return $change;
                }
            } else {
                $this->checkTrust($resolved['extension'], $acceptExtension);
                $library['active'] = $id;
            }
            $change['result']['settings'] = AppearanceSettings::form($resolved['settings']);
            return $change;
        });
    }

    public function delete(string $id, ?string $revision = null, ?string $expected = null): void
    {
        $this->writer->save('delete', function (array &$library) use ($id, $revision, $expected) {
            if ($id === 'default' || $library['active'] === $id) {
                throw new ApiException(__('appearance.protected'), 409);
            }
            $entry = $this->existing($library, $id, $revision);
            $change = [];
            $damaged = false;
            if ($revision !== null) {
                $disk = $this->storage->inspect($library['themes']);
                $disk->writable();
                if (!$disk->owns($revision, $id) || $disk->ambiguous) {
                    throw new ApiException(__('appearance.conflict'), 409);
                }
                if (!$disk->mayRemove($revision)) {
                    throw new ApiException(__('appearance.remaining'), 409);
                }
                if (!$this->storage->removable($disk, $revision)) {
                    throw new ApiException(__('appearance.storage'), 409);
                }
                try {
                    $this->resolve($id, $library, $disk);
                } catch (ApiException) {
                    $damaged = true;
                }
                $change['disk'] = $disk->identity;
                if (isset($disk->visible[$revision])) {
                    $change['remove'] = $revision;
                }
            } else {
                $this->resolve($id, $library, null);
            }
            if ($expected !== $this->expected($library, $id, $damaged)) {
                throw new ApiException(__('appearance.conflict'), 409);
            }
            unset($library['themes'][$id], $library['settings'][$id]);
            return $change;
        });
    }

    private static function invalid(string $field): never
    {
        throw new ApiException(__('appearance.invalid', ['field' => $field]), 422);
    }

    private function theme(mixed $theme, ?string $expectedId = null): array
    {
        if (!is_array($theme) || ($theme['schema'] ?? null) !== 1) {
            self::invalid('schema');
        }
        $unknown = array_diff(array_keys($theme), self::META, ['schema', 'light', 'dark', 'appearance']);
        if ($unknown) {
            self::invalid((string) reset($unknown));
        }
        $id = $theme['id'] ?? null;
        if (!is_string($id) || !preg_match('/\A[a-z0-9_-]+\z/', $id) || $id === 'default'
            || ($expectedId !== null && $id !== $expectedId)) {
            self::invalid('id');
        }
        if (!is_string($theme['name'] ?? null) || trim($theme['name']) === '' || mb_strlen($theme['name']) > 80) {
            self::invalid('name');
        }
        foreach (['version', 'author', 'description'] as $field) {
            if (array_key_exists($field, $theme) && !is_string($theme[$field])) {
                self::invalid($field);
            }
        }
        self::validateOptions($theme);
        if (empty($theme['light']) && empty($theme['dark']) && empty($theme['appearance'])) {
            throw new ApiException(__('appearance.empty'), 422);
        }
        return $theme;
    }

    public static function validateOptions(array $theme): void
    {
        foreach (['light', 'dark', 'appearance'] as $section) {
            if (array_key_exists($section, $theme) && !is_array($theme[$section])) {
                self::invalid($section);
            }
        }
        foreach (['light', 'dark'] as $mode) {
            foreach ($theme[$mode] ?? [] as $name => $color) {
                if (!in_array($name, self::COLORS, true) || !is_string($color) || !preg_match('/\A#[a-fA-F0-9]{6}\z/', $color)) {
                    self::invalid("$mode.$name");
                }
            }
        }
        foreach ($theme['appearance'] ?? [] as $key => $value) {
            $valid = match ($key) {
                'radius' => (is_int($value) || is_float($value)) && $value >= 4 && $value <= 16,
                'font' => is_string($value) && array_key_exists($value, self::FONTS),
                'shadow' => is_string($value) && array_key_exists($value, self::SHADOWS),
                default => false,
            };
            if (!$valid) {
                self::invalid("appearance.$key");
            }
        }
    }

    // Accept only a validated theme. No metadata or uploaded CSS enters the stylesheet.
    private function css(array $theme): string
    {
        $css = '';
        foreach (['light' => ':root:not(.dark)', 'dark' => ':root.dark'] as $mode => $selector) {
            if (empty($theme[$mode])) {
                continue;
            }
            $css .= $selector . '{';
            foreach ($theme[$mode] as $name => $color) {
                $css .= "--$name:$color;";
            }
            $css .= '}';
        }
        $appearance = $theme['appearance'] ?? [];
        $common = '';
        if (isset($appearance['radius'])) {
            $common .= '--radius:' . $appearance['radius'] . 'px;';
        }
        if ($font = self::FONTS[$appearance['font'] ?? 'system']) {
            $common .= "--admin-font:$font;";
        }
        if ($shadow = self::SHADOWS[$appearance['shadow'] ?? 'default']) {
            $common .= "--admin-card-shadow:$shadow;";
        }
        return $css . ($common === '' ? '' : ':root{' . $common . '}');
    }
}
