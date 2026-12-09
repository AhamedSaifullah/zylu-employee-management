<?php

use App\Http\Controllers\Api\V1\AuthController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/auth')->group(function (): void {
    Route::post('register', [AuthController::class, 'register'])
        ->middleware(['auth.attempts:registration', 'json.object', 'auth.guest-bearer']);
    Route::post('login', [AuthController::class, 'login'])
        ->middleware(['auth.attempts:login', 'json.object', 'auth.guest-bearer']);

    Route::middleware('auth.eligible-bearer')->group(function (): void {
        Route::get('me', [AuthController::class, 'me']);
        Route::post('logout', [AuthController::class, 'logout']);
    });
});
