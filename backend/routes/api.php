<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\EmployeeController;
use App\Models\Employee;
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

Route::prefix('v1/employees')->middleware('auth.eligible-bearer')->group(function (): void {
    Route::get('/', [EmployeeController::class, 'index']);
    Route::get('/{id}', [EmployeeController::class, 'show'])->whereNumber('id');
    Route::post('/', [EmployeeController::class, 'store'])->can('manage', Employee::class)->middleware('json.object');
    Route::patch('/{id}', [EmployeeController::class, 'update'])->whereNumber('id')->middleware('json.object');
    Route::delete('/{id}', [EmployeeController::class, 'destroy'])->whereNumber('id');
});
