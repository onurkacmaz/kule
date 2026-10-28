<?php

use Features\Site\Home\Application\HomeController;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('site.home');
