<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->name('login.store');
    Route::get('/forgot-password', [AuthenticatedSessionController::class, 'passwordForm'])->name('password.request');
});

Route::middleware(['auth', 'cache.headers:private;no_store;max_age=0;must_revalidate'])->group(function () {
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
    Route::get('/account/password', [AuthenticatedSessionController::class, 'passwordForm'])->name('account.password');
    Route::put('/account/password', [AuthenticatedSessionController::class, 'updatePassword'])
        ->middleware('throttle:5,1')->name('account.password.update');
});
