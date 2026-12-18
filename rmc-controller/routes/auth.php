<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->name('login.store');
    Route::get('/forgot-password', [AuthenticatedSessionController::class, 'passwordForm'])->name('password.request');
    Route::post('/forgot-password/change-email', [AuthenticatedSessionController::class, 'changePasswordEmail'])->name('password.change-email');
    Route::post('/forgot-password/otp', [AuthenticatedSessionController::class, 'sendPasswordOtp'])->middleware('throttle:3,1,password-otp-send:')->name('password.otp');
    Route::post('/forgot-password/verify', [AuthenticatedSessionController::class, 'verifyPasswordOtp'])->middleware('throttle:5,1,password-otp-verify:')->name('password.verify');
    Route::post('/forgot-password/reset', [AuthenticatedSessionController::class, 'resetPasswordOtp'])->middleware('throttle:5,1,password-otp-reset:')->name('password.reset');
});

Route::middleware(['auth', 'cache.headers:private;no_store;max_age=0;must_revalidate'])->group(function () {
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
    Route::get('/account/password', [AuthenticatedSessionController::class, 'passwordForm'])->name('account.password');
    Route::post('/account/password/otp', [AuthenticatedSessionController::class, 'sendPasswordOtp'])->middleware('throttle:3,1,password-otp-send:')->name('account.password.otp');
    Route::post('/account/password/verify', [AuthenticatedSessionController::class, 'verifyPasswordOtp'])->middleware('throttle:5,1,password-otp-verify:')->name('account.password.verify');
    Route::post('/account/password/reset', [AuthenticatedSessionController::class, 'resetPasswordOtp'])->middleware('throttle:5,1,password-otp-reset:')->name('account.password.reset');
});
