<?php

namespace Features\Auth\GetUser\Providers;

use Features\Auth\GetUser\Commands\ListUsersCommand;
use Illuminate\Support\ServiceProvider;
use Infrastructure\Support\LoadsApiRoutes;

class GetUserServiceProvider extends ServiceProvider
{
    use LoadsApiRoutes;

    public function boot(): void
    {
        $this->loadApiRoutesFrom(__DIR__.'/../Routes/api.php');

        if ($this->app->runningInConsole()) {
            $this->commands([
                ListUsersCommand::class,
            ]);
        }
    }
}
