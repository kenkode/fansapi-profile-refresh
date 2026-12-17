<?php

namespace App\Providers;

use App\Services\Profiles\FansApiProfileSource;
use App\Services\Profiles\FixtureProfileSource;
use App\Services\Profiles\ProfileSource;
use App\Services\Profiles\SimulatedProfileSource;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ProfileSource::class, fn () => match (config('fansapi.driver')) {
            'fansapi' => new FansApiProfileSource,
            'fixture' => new FixtureProfileSource,
            default => new SimulatedProfileSource,
        });
    }

    public function boot(): void
    {
        //
    }
}
