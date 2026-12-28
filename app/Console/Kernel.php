<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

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
     * CATATAN PENTING:
     * Kernel schedule() ini SENGAJA DIKOSONGKAN.
     *
     * Alasan: Di Windows, Task Scheduler sudah memanggil
     * `sync:packing-report` SECARA LANGSUNG setiap 1 menit
     * (lihat Task Scheduler -> Actions).
     *
     * Kalau di sini juga didaftarkan ->everyMinute(), maka ada
     * DUA lapis "every minute" yang saling tabrakan:
     *   1. Windows Task Scheduler (trigger asli)
     *   2. Laravel schedule:run (cek cron expression internal)
     *
     * Ini menyebabkan race condition / skip karena drift waktu
     * antara Windows Task Scheduler dan cron-matcher Laravel,
     * ditambah lock withoutOverlapping() yang bisa nyangkut.
     *
     * Solusi: command dipanggil LANGSUNG oleh Task Scheduler,
     * bukan lewat schedule:run. Jadi method schedule() di bawah
     * ini TIDAK PERLU diisi apapun untuk sync:packing-report.
     *
     * Kalau nanti ada command lain yang memang ingin dijadwalkan
     * lewat Laravel scheduler (bukan dipanggil langsung oleh
     * Task Scheduler), baru didaftarkan di sini.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
    $schedule
        ->command('sync:packing-report')
        ->everyMinute()
        ->withoutOverlapping();

    $schedule
        ->command('archive:packing-report')
        ->dailyAt('00:00');
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}