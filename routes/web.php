<?php

use App\Services\AdminAppearanceService;
use App\Http\Controllers\AdminAppearanceAssetController;
use App\Services\ThemeService;
use App\Services\UpdateService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\File;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/


Route::get('/_xb/appearance/{revision}/{asset}', AdminAppearanceAssetController::class)
    ->where(['revision' => '[0-9a-f]{32}', 'asset' => '[0-9]{2}']);

Route::get('/_xb/appearance/{revision}/ext/{name?}', [AdminAppearanceAssetController::class, 'extension'])
    ->where('name', '.*');

Route::get('/', function (Request $request) {
    if (admin_setting('app_url') && admin_setting('safe_mode_enable', 0)) {
        $requestHost = $request->getHost();
        $configHost = parse_url(admin_setting('app_url'), PHP_URL_HOST);
        
        if ($requestHost !== $configHost) {
            abort(403);
        }
    }

    $theme = ThemeService::activeTheme();
    $themeService = new ThemeService();

    try {
        if (!$themeService->exists($theme)) {
            if ($theme !== 'Xboard') {
                Log::warning('Theme not found, switching to default theme', ['theme' => $theme]);
                $theme = 'Xboard';
            }
            $themeService->switch($theme);
        }

        $viewPath = $themeService->getThemeViewPath($theme);
        if (!$viewPath || !File::isFile($viewPath)) {
            throw new Exception('主题视图文件不存在');
        }

        $publicThemePath = public_path('theme/' . $theme);
        if (!File::exists($publicThemePath)) {
            $themeService->publish($theme);
            Log::info('Theme initialized in public directory', ['theme' => $theme]);
        }

        $renderParams = [
            'title' => admin_setting('app_name', 'Xboard'),
            'theme' => $theme,
            'version' => app(UpdateService::class)->getCurrentVersion(),
            'description' => admin_setting('app_description', 'Xboard is best'),
            'logo' => admin_setting('logo'),
            'theme_config' => $themeService->getConfig($theme)
        ];
        return view()->file($viewPath, $renderParams);
    } catch (Exception $e) {
        Log::error('Theme rendering failed', [
            'theme' => $theme,
            'error' => $e->getMessage()
        ]);
        abort(500, '主题加载失败');
    }
});

//TODO:: 兼容
Route::get('/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))), function (Request $request) {
    $temporaryDefault = $request->query('appearance') === 'default';
    return response()->view('admin', [
        'timezone' => config('app.timezone'),
        'temporaryDefault' => $temporaryDefault,
        'appearance' => $temporaryDefault ? [] : app(AdminAppearanceService::class)->currentAppearance(),
        'title' => admin_setting('app_name', 'XBoard'),
        'currency' => admin_setting('currency', 'CNY'),
        'currency_symbol' => admin_setting('currency_symbol', '¥'),
        'theme_sidebar' => admin_setting('frontend_theme_sidebar', 'light'),
        'theme_header' => admin_setting('frontend_theme_header', 'dark'),
        'theme_color' => admin_setting('frontend_theme_color', 'default'),
        'background_url' => admin_setting('frontend_background_url'),
        'version' => app(UpdateService::class)->getCurrentVersion(),
        'logo' => admin_setting('logo'),
        'secure_path' => admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))))
    ])->header('Cache-Control', 'no-store, private');
});

Route::get('/' . (admin_setting('subscribe_path', 's')) . '/{token}', [\App\Http\Controllers\V1\Client\ClientController::class, 'subscribe'])
    ->middleware(['subscription.headers', 'throttle:subscribe', 'client'])
    ->name('client.subscribe');
