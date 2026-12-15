<?php

use Features\Mcp\Approvals\Application\ManageApprovalsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->prefix('api/v1/mcp/approvals')
    ->name('api.v1.mcp.approvals.')
    ->group(function (): void {
        Route::get('/', [ManageApprovalsController::class, 'index'])->name('index');
        Route::get('/{approval}', [ManageApprovalsController::class, 'show'])->whereUuid('approval')->name('show');
        Route::post('/{approval}/approve', [ManageApprovalsController::class, 'approve'])
            ->whereUuid('approval')->name('approve');
        Route::post('/{approval}/reject', [ManageApprovalsController::class, 'reject'])
            ->whereUuid('approval')->name('reject');
    });
