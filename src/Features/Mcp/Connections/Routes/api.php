<?php

use Features\Mcp\Connections\Application\GetMcpEligibilityController;
use Features\Mcp\Connections\Application\GetToolActivityController;
use Features\Mcp\Connections\Application\ManageConnectionsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->prefix('api/v1/mcp')
    ->name('api.v1.mcp.')
    ->group(function () {
        Route::get('eligibility', GetMcpEligibilityController::class)->name('eligibility');
        Route::get('activity', GetToolActivityController::class)->name('activity');
        Route::get('connections', [ManageConnectionsController::class, 'index'])->name('connections.index');
        Route::get('connections/{connection}', [ManageConnectionsController::class, 'show'])
            ->whereUuid('connection')->name('connections.show');
        Route::patch('connections/{connection}', [ManageConnectionsController::class, 'update'])
            ->whereUuid('connection')->name('connections.update');
        Route::delete('connections/{connection}', [ManageConnectionsController::class, 'destroy'])
            ->whereUuid('connection')->name('connections.destroy');
    });
