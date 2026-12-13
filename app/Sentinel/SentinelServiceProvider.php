<?php

declare(strict_types=1);

namespace App\Sentinel;

use App\Console\Commands\SentinelGovernanceCommand;
use App\Console\Commands\SentinelSelfAuditCommand;
use App\Console\Commands\SentinelVerifyCommand;
use App\Sentinel\Autonomy\SelfModel;
use App\Sentinel\Core\Keyring;
use App\Sentinel\Core\ThreatScorer;
use App\Sentinel\Governance\AiEvaluator;
use App\Sentinel\Governance\IncidentManager;
use App\Sentinel\Governance\ProposalQueue;
use Illuminate\Auth\Events\Failed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class SentinelServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(base_path('config/sentinel.php'), 'sentinel');

        $this->app->singleton(ThreatScorer::class, fn () => new ThreatScorer);

        $this->app->singleton(Keyring::class, function ($app) {
            return new Keyring(
                (array) $app['config']->get('sentinel', []),
                $app['config']->get('app.key'),
            );
        });

        $this->app->singleton(Sentinel::class, function ($app) {
            return new Sentinel(
                $app->make(ThreatScorer::class),
                $app->make(Keyring::class),
            );
        });

        $this->app->singleton(IncidentManager::class, fn ($app) => new IncidentManager($app->make(Sentinel::class)));
        $this->app->singleton(ProposalQueue::class, fn ($app) => new ProposalQueue($app->make(Sentinel::class)));
        $this->app->singleton(AiEvaluator::class, fn () => new AiEvaluator);

        $this->app->singleton(SelfModel::class, function ($app) {
            return new SelfModel(
                $app->make(Sentinel::class),
                $app->make(IncidentManager::class),
                $app->make(ProposalQueue::class),
                $app->make(AiEvaluator::class),
            );
        });
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(base_path('routes/sentinel.php'));

        Event::listen(Failed::class, function (Failed $event): void {
            rescue(fn () => app(Sentinel::class)->recordAuthFailure(
                request(),
                (string) ($event->credentials['email'] ?? $event->credentials['username'] ?? ''),
            ));
        });

        if ($this->app->runningInConsole()) {
            $this->commands([
                SentinelVerifyCommand::class,
                SentinelGovernanceCommand::class,
                SentinelSelfAuditCommand::class,
            ]);
        }
    }
}
