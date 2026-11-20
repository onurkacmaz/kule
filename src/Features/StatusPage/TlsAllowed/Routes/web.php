<?php

use Features\StatusPage\TlsAllowed\Application\TlsAllowedController;
use Illuminate\Support\Facades\Route;

Route::get('internal/tls-allowed', TlsAllowedController::class)->name('internal.tls-allowed');
