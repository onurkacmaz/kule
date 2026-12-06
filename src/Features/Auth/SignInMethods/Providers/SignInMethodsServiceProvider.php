<?php

namespace Features\Auth\SignInMethods\Providers;

use Features\Auth\Shared\Support\SignInMethodsExporter;
use Features\Compliance\Shared\Support\UserDataExporter;
use Illuminate\Support\ServiceProvider;
use Infrastructure\Support\LoadsApiRoutes;

class SignInMethodsServiceProvider extends ServiceProvider
{
    use LoadsApiRoutes;

    public function register(): void
    {
        $this->app->tag([SignInMethodsExporter::class], UserDataExporter::CONTRIBUTORS);
    }

    public function boot(): void
    {
        $this->loadApiRoutesFrom(__DIR__.'/../Routes/api.php');
    }
}
