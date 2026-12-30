<?php

use App\Http\Controllers\FakeUpstreamController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/profiles');

// a basic, read-only look at what is stored
Route::get('/profiles', [ProfileController::class, 'index']);
Route::get('/profiles/{username}', [ProfileController::class, 'show']);

// stands in for the real upstream when we run the workload locally
Route::get('/fake-upstream/profiles/{username}', [FakeUpstreamController::class, 'show']);
