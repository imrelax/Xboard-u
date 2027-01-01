<?php

namespace App\Services\AdminAppearance;

use App\Exceptions\ApiException;

/** Immutable observation for a single stage. Never retain across requests or across the write lock. */
final readonly class AppearanceDisk
{
    public function __construct(
        public string $state = 'unavailable',
        public string $root = '',
        public string $identity = '',
        public array $refs = [],
        public array $visible = [],
        public bool $ambiguous = false,
        public string $baseIdentity = '',
    ) {
    }

    public function writable(?string $identity = null): void
    {
        if ($this->state !== 'ready' || ($identity !== null && $identity !== $this->identity)) {
            throw new ApiException(__('appearance.storage'), 409);
        }
    }

    public function owns(string $revision, string $id): bool
    {
        return $this->state !== 'unavailable' && ($this->refs[$revision]->id ?? null) === $id;
    }

    public function mayRemove(string $revision): bool
    {
        return $this->state === 'ready' && !$this->ambiguous && isset($this->refs[$revision])
            && (count($this->refs) === 1 || count($this->visible) > (int) isset($this->visible[$revision]));
    }
}
