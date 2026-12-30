<?php

use App\Http\Controllers\FakeUpstreamController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/fake-upstream/profiles/{username}', [FakeUpstreamController::class, 'show']);
