<?php

namespace App\Http\Controllers\V2\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Services\AdminAppearanceService;
use App\Services\AdminAppearance\AppearancePackage;
use Illuminate\Http\UploadedFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminAppearanceController extends Controller
{
    public function __construct(private readonly AdminAppearanceService $appearance)
    {
    }

    public function index(): JsonResponse
    {
        return $this->success($this->appearance->listing());
    }

    public function upload(Request $request): JsonResponse
    {
        $file = $request->file('file');
        if (!$file instanceof UploadedFile || count($request->allFiles()) !== 1) {
            return $this->fail([422, __('appearance.format')]);
        }
        if (!$file->isValid()) {
            return in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? $this->fail([413, __('appearance.upload_limit')])
                : $this->fail([422, __('appearance.incomplete')]);
        }
        // Stale clients must not turn an old replacement request into a new installation.
        if ($request->hasAny(['replace_id', 'revision'])) {
            return $this->fail([409, __('appearance.conflict')]);
        }
        if (array_diff(array_keys($request->all()), ['file', 'confirmation', 'accept_resets', 'accept_extension'])) {
            return $this->fail([422, __('appearance.settings')]);
        }
        $acceptResets = $request->has('accept_resets');
        if ($acceptResets && $request->input('accept_resets') !== '1') {
            return $this->fail([422, __('appearance.settings')]);
        }
        $acceptExtension = $this->acceptExtension($request);
        $request->validate(['confirmation' => ['sometimes', 'required', 'string', 'size:64']]);
        $confirmation = $request->input('confirmation');
        $ext = strtolower($file->getClientOriginalExtension());
        if ($ext === 'json') {
            if ($acceptResets || $acceptExtension || $confirmation !== null || $file->getSize() > 16384) {
                return $this->fail([422, __('appearance.file')]);
            }
            $this->appearance->upload($file->get());
        } elseif ($ext === 'zip') {
            if ($file->getSize() > AppearancePackage::MAX_ZIP) {
                return $this->fail([422, __('appearance.quota', ['file' => 'ZIP (4 MiB)'])]);
            }
            return $this->success($this->appearance->uploadZip(
                $file->getPathname(), $confirmation, $acceptResets, $acceptExtension,
                $request->user('sanctum')->getAuthIdentifier(),
            ));
        } else {
            return $this->fail([422, __('appearance.format')]);
        }
        return $this->success(true);
    }

    public function activate(Request $request): JsonResponse
    {
        return $this->success($this->appearance->activate(...$this->target($request, 'activate')));
    }

    public function settings(Request $request): JsonResponse
    {
        [$id, $revision, $expected] = $this->target($request, 'settings');
        return $this->success($this->appearance->saveSettings($id, $revision, $expected, $request->input('settings')));
    }

    public function delete(Request $request): JsonResponse
    {
        $this->appearance->delete(...$this->target($request, 'delete'));
        return $this->success(true);
    }

    private function acceptExtension(Request $request): bool
    {
        if (!$request->has('accept_extension')) {
            return false;
        }
        if ($request->input('accept_extension') !== '1') {
            throw new ApiException(__('appearance.settings'), 422);
        }
        return true;
    }

    private function target(Request $request, string $operation): array
    {
        $allowed = ['id', 'revision', 'expected'];
        if ($operation === 'activate') {
            $allowed[] = 'accept_extension';
        } elseif ($operation === 'settings') {
            $allowed[] = 'settings';
        }
        if (array_diff(array_keys($request->all()), $allowed)) {
            throw new ApiException(__('appearance.settings'), 422);
        }
        $params = $request->validate([
            'id' => ['required', 'string'],
            'revision' => ['sometimes', 'string'],
            'expected' => ['sometimes', 'string'],
        ]);
        $target = [$params['id'], $params['revision'] ?? null, $params['expected'] ?? null];
        if ($operation === 'activate') {
            $target[] = $this->acceptExtension($request);
        }
        return $target;
    }
}
