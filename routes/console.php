<?php

use App\Jobs\SelfTrainingPipeline;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduler heartbeat
|--------------------------------------------------------------------------
| Writes a short-lived cache marker every time the scheduler runs so an
| external probe can detect a stopped crontab. No secrets are stored.
*/
Artisan::command('schedule:heartbeat', function () {
    Cache::put('schedule:heartbeat', now()->toIso8601String(), 3600);
    $this->info('Scheduler heartbeat recorded.');
})->purpose('Record a scheduler liveness marker in the cache');

Schedule::command('schedule:heartbeat')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer()
    ->name('scheduler:heartbeat');

Schedule::command('queue:failed:report')
    ->dailyAt('04:00')
    ->withoutOverlapping()
    ->onOneServer()
    ->name('queue:failed-report');

/*
|--------------------------------------------------------------------------
| Autonomous Self-Training
|--------------------------------------------------------------------------
| Every night the RAG pipelines analyse the previous day of retrieval
| traffic, adjust retrieval weights/confidence and warm unindexed
| pipelines. Runs on the queue so it never blocks a web request.
*/
Schedule::job(new SelfTrainingPipeline)
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->onOneServer()
    ->name('rag:self-training');

/*
|--------------------------------------------------------------------------
| AERO X Agentic Engine
|--------------------------------------------------------------------------
| Every 15 minutes the engine evaluates the autonomous business rules
| (purchase orders for low stock, overdue invoices, ticket assignment and
| onboarding). Each rule has its own cooldown and runs transactionally.
*/
Schedule::command('agents:run')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer()
    ->name('agents:run');

/*
|--------------------------------------------------------------------------
| Stripe subscription reconciliation
|--------------------------------------------------------------------------
| Recovers from missed/out-of-order webhooks. Requires a running scheduler
| and a configured STRIPE_SECRET; it never deletes customer or ERP records.
*/
Schedule::command('billing:reconcile')
    ->dailyAt('03:00')
    ->withoutOverlapping()
    ->onOneServer()
    ->name('billing:reconcile');
