<?php

namespace App\Services\AdminAppearance;

use App\Exceptions\ApiException;
use App\Models\Setting as SettingModel;
use App\Support\Setting;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

final class AppearanceWriter
{
    public function __construct(private readonly AppearanceStorage $storage)
    {
    }

    /** The edit runs once, against the primary row locked by this transaction. No automatic replay. */
    public function save(string $action, callable $edit, ?array $stage = null): mixed
    {
        $lock = null;
        $connection = null;
        $started = $published = $commitAttempted = false;
        $change = [];
        try {
            try {
                $lock = Cache::store('redis')->lock('admin_appearance:write', 10);
                $lock->block(2);
            } catch (Throwable) {
                throw new ApiException(__('appearance.busy'), 423);
            }
            $connection = (new SettingModel())->getConnection();
            $connection->beginTransaction();
            $started = true;
            $library = AppearanceLibrary::read(true);
            $before = $library['themes'];
            $change = $edit($library);
            $encoded = $this->encode($library, $action === 'upload' || $action === 'settings');
            if ($stage) {
                $disk = $this->storage->inspect($before);
                $this->storage->publish($disk, $stage);
                $published = true;
                $path = $disk->root . '/releases/' . $stage['revision'];
                $saved = $this->storage->manifest($path, $change['ref']);
                $this->storage->verifyFiles($path, $saved, false);
                if ($saved !== $change['manifest']) {
                    AppearanceStorage::broken();
                }
            }

            $query = SettingModel::query()->toBase();
            $data = ['value' => $encoded, 'updated_at' => now()];
            if ($library['exists']) {
                $query->where('name', AppearanceLibrary::KEY)->update($data);
            } else {
                try {
                    $query->insert($data + ['name' => AppearanceLibrary::KEY, 'created_at' => now()]);
                } catch (UniqueConstraintViolationException) {
                    throw new ApiException(__('appearance.conflict'), 409);
                }
            }
            if (isset($change['disk'])) {
                $current = $this->storage->inspect($library['themes']);
                if ($action === 'activate' || $action === 'settings') {
                    if ($current->state === 'unavailable' || $current->identity !== $change['disk']) {
                        throw new ApiException(__('appearance.storage'), 409);
                    }
                } else {
                    $current->writable($change['disk']);
                }
            }
            try {
                $owned = $lock->isOwnedByCurrentProcess();
            } catch (Throwable) {
                $owned = false;
            }
            if (!$owned) {
                throw new ApiException(__('appearance.busy'), 423);
            }
            $commitAttempted = true;
            $connection->commit();
            $started = false;
            app(Setting::class)->flush();
        } catch (Throwable $e) {
            $uncertain = $commitAttempted;
            if ($started) {
                try {
                    $connection->rollBack();
                } catch (Throwable) {
                    $uncertain = true;
                }
            }
            if ($uncertain) {
                Log::warning('Appearance commit or cache flush requires verification', [
                    'action' => $action, 'revision' => $stage['revision'] ?? $change['remove'] ?? $change['result']['revision'] ?? null,
                    'exception' => $e::class,
                ]);
                throw new ApiException(__('appearance.unknown'), 503);
            }
            if ($stage) {
                $this->storage->cleanup($stage['root'], $stage['revision'], !$published, $stage['inode']);
            }
            throw $e;
        } finally {
            if ($lock) {
                try {
                    $lock->release();
                } catch (Throwable $e) {
                    Log::warning('Appearance lock release failed', ['exception' => $e::class]);
                }
            }
        }

        if (isset($change['remove'])) {
            $this->storage->cleanup($change['disk'], $change['remove']);
        }
        return $change['result'] ?? null;
    }

    private function encode(array $library, bool $reserve): string
    {
        $value = ['active' => $library['active'], 'themes' => (object) $library['themes']];
        if ($library['settings']) {
            $value['settings'] = (object) $library['settings'];
        }
        $raw = json_encode($value, JSON_THROW_ON_ERROR);
        $bytes = strlen($raw);
        if ($reserve) {
            // Include offline packages so restoring a mount cannot make an installed ID too long.
            $longest = 'default';
            foreach ($library['themes'] as $key => $entry) {
                $id = (string) $key;
                if (strlen($id) > strlen($longest) && ($entry->id ?? null) === $id
                    && preg_match('/\A[a-z0-9_-]+\z/', $id)) {
                    $longest = $id;
                }
            }
            $value['active'] = $longest;
            $bytes = max($bytes, strlen(json_encode($value, JSON_THROW_ON_ERROR)));
        }
        if ($bytes > 32768) {
            throw new ApiException(__('appearance.capacity'), 422);
        }
        return $raw;
    }
}
