<?php

namespace Features\Mcp;

use Features\Mcp\Auth\Passport\McpAccessTokenRepository;
use Features\Mcp\Auth\Passport\McpAuthCodeRepository;
use Features\Mcp\Auth\Passport\McpPassportLifecycle;
use Features\Mcp\Auth\Passport\McpRefreshTokenRepository;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Infrastructure\Support\LoadsApiRoutes;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\Bridge\AccessTokenRepository;
use Laravel\Passport\Bridge\AuthCodeRepository;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\Passport;

class McpServiceProvider extends ServiceProvider
{
    use LoadsApiRoutes;

    public function register(): void
    {
        Passport::ignoreRoutes();
        Passport::$deviceCodeGrantEnabled = false;
        Passport::tokensExpireIn(now()->addMinutes(15));
        Passport::refreshTokensExpireIn(now()->addDays(30));

        $this->app->scoped(McpPassportLifecycle::class);
        $this->app->bind(AuthCodeRepository::class, McpAuthCodeRepository::class);
        $this->app->bind(AccessTokenRepository::class, McpAccessTokenRepository::class);
        $this->app->bind(RefreshTokenRepository::class, McpRefreshTokenRepository::class);
    }

    public function boot(): void
    {
        config([
            'mcp.authorization_server' => config('kule-mcp.origin'),
            'mcp.redirect_domains' => config('kule-mcp.redirect_domains'),
            'mcp.custom_schemes' => config('kule-mcp.custom_schemes'),
        ]);
        Registrar::ensureMcpScope();
        config(['auth.guards.mcp-operation' => ['driver' => 'mcp-operation']]);
        Auth::viaRequest('mcp-operation', fn () => null);

        $this->loadApiRoutesFrom(__DIR__.'/Connections/Routes/api.php');
        $this->loadApiRoutesFrom(__DIR__.'/Approvals/Routes/api.php');
        $this->loadApiRoutesFrom(__DIR__.'/Auth/Http/api.php');
        $this->loadRoutesFrom(__DIR__.'/Auth/Http/routes.php');

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('passport:purge')->daily()->withoutOverlapping();
            $schedule->call(function (): void {
                $cutoff = now()->subDay();
                DB::table('mcp_oauth_transactions')->where('expires_at', '<', $cutoff)->delete();
                DB::table('mcp_oauth_login_tickets')->where('expires_at', '<', $cutoff)->delete();
                DB::table('mcp_idempotency_keys')->where('expires_at', '<', now())->delete();
                DB::table('mcp_tool_calls')->where('created_at', '<', now()->subDays(90))->delete();
            })->name('mcp:prune-oauth-transactions')->daily()->withoutOverlapping();
        });
    }
}
