<?php

namespace App\Console;

use App\Services\Plugin\PluginManager;
use App\Models\UserLoginLog;
use App\Utils\CacheKey;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Cache;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        //
    ];

    /**
     * Define the application's command schedule.
     *
     * @param \Illuminate\Console\Scheduling\Schedule $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule): void
    {
        $schedule->call(fn () => Cache::put(CacheKey::get('SCHEDULE_LAST_CHECK_AT', null), time(), 180))
            ->name('scheduler-heartbeat')->everyMinute();
        // v2board
        $schedule->command('xboard:statistics')->dailyAt('0:10')->onOneServer();
        // check
        $schedule->command('check:order')->everyMinute()->onOneServer()->withoutOverlapping(5);
        $schedule->command('check:commission')->everyMinute()->onOneServer()->withoutOverlapping(5);
        $schedule->command('check:ticket')->everyMinute()->onOneServer()->withoutOverlapping(5);
        $schedule->command('check:traffic-exceeded')->everyMinute()->onOneServer()->withoutOverlapping(10)->runInBackground();
        $schedule->command('traffic:batches')->everyMinute()->onOneServer()->withoutOverlapping(5);
        $schedule->command('check:expired-users')->everyMinute()->onOneServer()->withoutOverlapping(5);
        // reset
        $schedule->command('reset:traffic')->everyMinute()->onOneServer()->withoutOverlapping(10);
        $schedule->command('reset:log')->daily()->onOneServer()->withoutOverlapping(60);
        $schedule->command('cleanup:history')->dailyAt('03:40')->onOneServer()->withoutOverlapping(60);
        $schedule->command('traffic:prune-batches', ['--days' => 90])->dailyAt('03:50')->onOneServer()->withoutOverlapping(60);
        // send
        $schedule->command('send:remindMail', ['--force'])->dailyAt('11:30')->onOneServer();
        // horizon metrics
        $schedule->command('horizon:snapshot')->everyFiveMinutes()->onOneServer();
        // cleanup stale online_count (GC for Redis TTL expiration)
        $schedule->command('cleanup:online-status')->everyMinute()->onOneServer()->withoutOverlapping(5);
        $schedule->call(function () {
            UserLoginLog::where('login_at', '<', time() - 180 * 86400)->delete();
        })->name('cleanup-user-login-log')->dailyAt('03:20')->onOneServer();
        // backup Timing
        // if (env('ENABLE_AUTO_BACKUP_AND_UPDATE', false)) {
        //     $schedule->command('backup:database', ['true'])->daily()->onOneServer();
        // }
        app(PluginManager::class)->registerPluginSchedules($schedule);

    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__ . '/Commands');

        try {
            app(PluginManager::class)->initializeEnabledPlugins();
        } catch (\Exception $e) {
        }
        require base_path('routes/console.php');
    }
}
