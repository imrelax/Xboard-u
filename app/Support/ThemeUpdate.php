<?php

namespace App\Support;

use App\Exceptions\ApiException;

final class ThemeUpdate
{
    /** A second upload must match both the reviewed ZIP and the installed theme. No pending files are stored. */
    public static function review(
        string $path,
        ?string $confirmation,
        string $id,
        string $name,
        string $from,
        string $to,
        bool $active,
        string $snapshot,
        ?string $revision = null,
    ): ?array {
        if (!version_compare($to, $from, '>')) {
            throw new ApiException(__('appearance.version'), 409);
        }
        $details = compact('id', 'name', 'from', 'to', 'active', 'revision');
        $token = hash_hmac('sha256', json_encode([
            $details, $snapshot, hash_file('sha256', $path),
        ], JSON_THROW_ON_ERROR), config('app.key'));

        if ($confirmation === null) {
            return ['requires_confirmation' => true, 'confirmation' => $token] + $details;
        }
        if (!hash_equals($token, $confirmation)) {
            throw new ApiException(__('appearance.conflict'), 409);
        }
        return null;
    }
}
