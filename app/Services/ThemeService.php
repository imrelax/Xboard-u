<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Setting as SettingModel;
use App\Support\PackageFiles;
use App\Support\Setting;
use App\Support\ThemeUpdate;
use Exception;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Throwable;
use ZipArchive;

class ThemeService
{
    private const SYSTEM_THEME_DIR = 'theme/';
    private const USER_THEME_DIR = '/storage/theme/';
    private const CONFIG_FILE = 'config.json';
    private const SETTING_PREFIX = 'theme_';
    private const SYSTEM_THEMES = ['Xboard', 'v2board'];

    public function __construct()
    {
        $this->registerThemeViewPaths();
    }

    public static function activeTheme(): string
    {
        return admin_setting('frontend_theme') ?: (admin_setting('current_theme') ?: 'Xboard');
    }

    /**
     * Register theme view paths
     */
    private function registerThemeViewPaths(): void
    {
        $systemPath = base_path(self::SYSTEM_THEME_DIR);
        if (File::exists($systemPath)) {
            View::addNamespace('theme', $systemPath);
        }

        $userPath = base_path(self::USER_THEME_DIR);
        if (File::exists($userPath)) {
            View::prependNamespace('theme', $userPath);
        }
    }

    /**
     * Get theme view path
     */
    public function getThemeViewPath(string $theme): ?string
    {
        $themePath = $this->getThemePath($theme);
        if (!$themePath) {
            return null;
        }
        return $themePath . '/dashboard.blade.php';
    }

    /**
     * Get all available themes
     */
    public function getList(): array
    {
        $themes = [];

        // 获取系统主题
        $systemPath = base_path(self::SYSTEM_THEME_DIR);
        if (File::exists($systemPath)) {
            $themes = $this->getThemesFromPath($systemPath, false);
        }

        // 获取用户主题
        $userPath = base_path(self::USER_THEME_DIR);
        if (File::exists($userPath)) {
            $themes = array_merge($themes, $this->getThemesFromPath($userPath, true));
        }

        return $themes;
    }

    /**
     * Get themes from specified path
     */
    private function getThemesFromPath(string $path, bool $canDelete): array
    {
        return collect(File::directories($path))
            ->mapWithKeys(function ($dir) use ($canDelete) {
                $name = basename($dir);
                if (
                    !File::exists($dir . '/' . self::CONFIG_FILE) ||
                    !File::exists($dir . '/dashboard.blade.php')
                ) {
                    return [];
                }
                $config = $this->readConfigFile($name);
                if (!$config) {
                    return [];
                }

                unset($config['images']);
                $config['can_delete'] = $canDelete && $name !== self::activeTheme();
                $config['is_system'] = !$canDelete;
                return [$name => $config];
            })->toArray();
    }

    /** First upload installs a new theme or returns the details for a confirmed upgrade. */
    public function upload(UploadedFile $file, ?string $confirmation = null): bool|array
    {
        $zip = new ZipArchive;
        $tmpPath = storage_path('tmp/' . Str::uuid());

        try {
            if ($zip->open($file->path()) !== true) {
                throw new Exception('Invalid theme package');
            }

            $configEntry = collect(range(0, $zip->numFiles - 1))
                ->map(fn($i) => $zip->getNameIndex($i))
                ->first(fn($name) => basename($name) === self::CONFIG_FILE);

            if (!$configEntry) {
                throw new Exception('Theme config file not found');
            }

            PackageFiles::extract($zip, $tmpPath);

            $sourcePath = $tmpPath . '/' . rtrim(dirname($configEntry), '.');
            $configFile = $sourcePath . '/' . self::CONFIG_FILE;

            if (!File::exists($configFile)) {
                throw new Exception('Theme config file not found');
            }

            $config = json_decode(File::get($configFile), true);
            if (!is_string($config['name'] ?? null) || $config['name'] === '') {
                throw new Exception('Theme name not configured');
            }

            if (!File::isFile($sourcePath . '/dashboard.blade.php')) {
                throw new Exception('Missing required theme file: dashboard.blade.php');
            }

            $name = $config['name'];
            $root = base_path(self::USER_THEME_DIR);
            $target = PackageFiles::directory($root, $name);
            if (in_array(strtolower($name), array_map('strtolower', self::SYSTEM_THEMES), true)
                || File::exists(PackageFiles::directory(base_path(self::SYSTEM_THEME_DIR), $name))) {
                throw new ApiException(__('appearance.builtin'), 400);
            }
            $version = $this->version($config);
            $defaults = $this->defaults($config);

            return $this->locked(function () use ($file, $sourcePath, $root, $target, $name, $version, $defaults, $confirmation) {
                // User settings are keyed by lowercase names, even on a case-sensitive filesystem.
                foreach (is_dir($root) ? File::directories($root) : [] as $directory) {
                    $found = basename($directory);
                    if ($found !== $name && strcasecmp($found, $name) === 0) {
                        throw new ApiException(__('appearance.name_case', ['name' => $found]), 409);
                    }
                }

                $active = $this->currentName() === $name;
                $installed = File::exists($target);
                if ($installed) {
                    $raw = File::get($target . '/' . self::CONFIG_FILE);
                    $old = json_decode($raw, true);
                    if (($old['name'] ?? null) !== $name) {
                        throw new ApiException(__('appearance.conflict'), 409);
                    }
                    $review = ThemeUpdate::review(
                        $file->path(), $confirmation, $name, $name, $this->version($old), $version,
                        $active, hash('sha256', $raw),
                    );
                    if ($review !== null) {
                        return $review;
                    }
                } elseif ($confirmation !== null || $active) {
                    throw new ApiException(__('appearance.conflict'), 409);
                }

                $values = $installed ? array_merge($defaults, $this->savedConfig($name) ?? []) : $defaults;
                $this->install($sourcePath, $target, $name, $active, $values);
                return true;
            });
        } finally {
            if (File::exists($tmpPath)) {
                File::deleteDirectory($tmpPath);
            }
        }
    }

    private function version(array $config): string
    {
        $version = $config['version'] ?? '0.0.0';
        if (!is_scalar($version) || is_bool($version) || trim((string) $version) === '') {
            throw new ApiException(__('appearance.version'), 422);
        }
        return trim((string) $version);
    }

    private function locked(callable $operation): mixed
    {
        try {
            return Cache::store('redis')->lock('user_theme:write', 90)->block(5, function () use ($operation) {
                clearstatcache();
                return $operation();
            });
        } catch (LockTimeoutException) {
            throw new ApiException(__('appearance.busy'), 423);
        }
    }

    // A waiting request may have cached its settings before another administrator finished writing.
    private function currentName(): string
    {
        $settings = SettingModel::query()->useWritePdo()->whereIn('name', ['frontend_theme', 'current_theme'])
            ->pluck('value', 'name');
        return ($settings['frontend_theme'] ?? null) ?: (($settings['current_theme'] ?? null) ?: 'Xboard');
    }

    private function savedConfig(string $name): ?array
    {
        return SettingModel::query()->useWritePdo()->where('name', strtolower(self::SETTING_PREFIX . $name))->first()?->value;
    }

    /** Keep the installed files and the active public assets until both swaps and the settings write succeed. */
    private function install(string $source, string $target, string $name, bool $active, array $values): void
    {
        $targets = [$target => false];
        if ($active) {
            $targets[PackageFiles::directory(public_path('theme'), $name)] = true;
        }
        $backups = [];
        try {
            foreach ($targets as $path => $staticOnly) {
                $backup = dirname($path) . '/.old-' . Str::uuid();
                PackageFiles::replace($source, $path, $staticOnly, $backup);
                $backups[$path] = $backup;
            }
            SettingModel::createOrUpdate(strtolower(self::SETTING_PREFIX . $name), $values);
        } catch (Throwable $error) {
            foreach (array_reverse($backups, true) as $path => $backup) {
                $failed = dirname($path) . '/.failed-' . Str::uuid();
                rename($path, $failed);
                if (is_dir($backup)) {
                    rename($backup, $path);
                }
                File::deleteDirectory($failed);
            }
            throw $error;
        }

        foreach ($backups as $backup) {
            if (is_dir($backup)) {
                File::deleteDirectory($backup);
            }
        }
        if (!$active) {
            $this->cleanupThemeFiles($name);
        } else {
            Cache::forget("theme_{$name}_assets");
        }
        app(Setting::class)->flush();
    }

    /**
     * Switch theme
     */
    public function switch(string|null $theme): bool
    {
        if ($theme === null) {
            return true;
        }

        return $this->locked(fn () => $this->activate($theme));
    }

    private function activate(string $theme): bool
    {
        $currentTheme = $this->currentName();

        try {
            $themePath = $this->getThemePath($theme);
            if (!$themePath) {
                throw new Exception('Theme not found');
            }

            if (!File::exists($this->getThemeViewPath($theme))) {
                throw new Exception('Theme view file not found');
            }

            $this->publishFiles($theme);
            admin_setting(['frontend_theme' => $theme, 'current_theme' => $theme]);
            if ($currentTheme !== $theme) {
                $this->cleanupThemeFiles($currentTheme);
            }
            return true;

        } catch (Exception $e) {
            Log::error('Theme switch failed', ['theme' => $theme, 'error' => $e->getMessage()]);
            throw $e;
        }
    }

    public function publish(string $theme): void
    {
        $this->locked(fn () => $this->publishFiles($theme));
    }

    private function publishFiles(string $theme): void
    {
        $source = $this->getThemePath($theme) ?? throw new Exception('Theme not found');
        PackageFiles::replace($source, PackageFiles::directory(public_path('theme'), $theme), true);
    }

    public function delete(string $theme): bool
    {
        return $this->locked(fn () => $this->remove($theme));
    }

    private function remove(string $theme): bool
    {
        try {
            if (in_array(strtolower($theme), array_map('strtolower', self::SYSTEM_THEMES), true)) {
                throw new Exception('System theme cannot be deleted');
            }

            if ($theme === $this->currentName()) {
                throw new Exception('Current theme cannot be deleted');
            }

            $themePath = PackageFiles::directory(base_path(self::USER_THEME_DIR), $theme);
            if (!File::exists($themePath)) {
                throw new Exception('Theme not found');
            }

            $this->cleanupThemeFiles($theme);
            File::deleteDirectory($themePath);
            admin_setting([self::SETTING_PREFIX . $theme => null]);
            return true;

        } catch (Exception $e) {
            Log::error('Theme deletion failed', ['theme' => $theme, 'error' => $e->getMessage()]);
            throw $e;
        }
    }

    /**
     * Check if theme exists
     */
    public function exists(string $theme): bool
    {
        return $this->getThemePath($theme) !== null;
    }

    /**
     * Get theme path
     */
    public function getThemePath(string $theme): ?string
    {
        $systemPath = PackageFiles::directory(base_path(self::SYSTEM_THEME_DIR), $theme);
        if (File::exists($systemPath)) {
            return $systemPath;
        }

        $userPath = PackageFiles::directory(base_path(self::USER_THEME_DIR), $theme);
        if (File::exists($userPath)) {
            return $userPath;
        }

        return null;
    }

    /**
     * Get theme config
     */
    public function getConfig(string $theme): ?array
    {
        $config = admin_setting(self::SETTING_PREFIX . $theme);
        if ($config === null) {
            return $this->locked(function () use ($theme) {
                $saved = $this->savedConfig($theme);
                if ($saved !== null) {
                    return $saved;
                }
                $schema = $this->readConfigFile($theme);
                if (!$schema) {
                    return null;
                }
                $defaults = $this->defaults($schema);
                admin_setting([self::SETTING_PREFIX . $theme => $defaults]);
                return $defaults;
            });
        }
        return $config;
    }

    /**
     * Update theme config
     */
    public function updateConfig(string $theme, array $config): bool
    {
        return $this->locked(fn () => $this->saveConfig($theme, $config));
    }

    private function saveConfig(string $theme, array $config): bool
    {
        try {
            if (!$this->getThemePath($theme)) {
                throw new Exception('Theme not found');
            }

            $schema = $this->readConfigFile($theme);
            if (!$schema) {
                throw new Exception('Invalid theme config file');
            }

            $validFields = collect($schema['configs'] ?? [])->pluck('field_name')->toArray();
            $validConfig = collect($config)
                ->only($validFields)
                ->toArray();

            $currentConfig = $this->savedConfig($theme) ?? $this->defaults($schema);
            $newConfig = array_merge($currentConfig, $validConfig);

            admin_setting([self::SETTING_PREFIX . $theme => $newConfig]);
            return true;

        } catch (Exception $e) {
            Log::error('Config update failed', ['theme' => $theme, 'error' => $e->getMessage()]);
            throw $e;
        }
    }

    /**
     * Read theme config file
     */
    private function readConfigFile(string $theme): ?array
    {
        $themePath = $this->getThemePath($theme);
        if (!$themePath) {
            return null;
        }

        $file = $themePath . '/' . self::CONFIG_FILE;
        return File::exists($file) ? json_decode(File::get($file), true) : null;
    }

    /**
     * Clean up theme files including public directory
     */
    public function cleanupThemeFiles(string $theme): void
    {
        try {
            $publicThemePath = PackageFiles::directory(public_path('theme'), $theme);
            if (File::exists($publicThemePath)) {
                File::deleteDirectory($publicThemePath);
                Log::info('Cleaned up public theme files', ['theme' => $theme, 'path' => $publicThemePath]);
            }

            $cacheKey = "theme_{$theme}_assets";
            if (cache()->has($cacheKey)) {
                cache()->forget($cacheKey);
                Log::info('Cleaned up theme cache', ['theme' => $theme, 'cache_key' => $cacheKey]);
            }

        } catch (Exception $e) {
            Log::warning('Failed to cleanup theme files', [
                'theme' => $theme,
                'error' => $e->getMessage()
            ]);
        }
    }

    /**
     * Force refresh current theme public files
     */
    public function refreshCurrentTheme(): bool
    {
        try {
            $currentTheme = self::activeTheme();

            $this->publish($currentTheme);

            Log::info('Refreshed current theme files', ['theme' => $currentTheme]);
            return true;

        } catch (Exception $e) {
            Log::error('Failed to refresh current theme', [
                'theme' => $currentTheme,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    private function defaults(array $config): array
    {
        $fields = $config['configs'] ?? [];
        if (!is_array($fields)) {
            throw new ApiException(__('appearance.user_config'), 422);
        }
        $defaults = [];
        foreach ($fields as $field) {
            if (!is_string($field['field_name'] ?? null) || trim($field['field_name']) === '') {
                throw new ApiException(__('appearance.user_config'), 422);
            }
            $defaults[$field['field_name']] = $field['default_value'] ?? '';
        }
        return $defaults;
    }
}
