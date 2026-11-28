<?php

use App\Http\Controllers\Auth\AccountSwitchController;
use App\Http\Controllers\Auth\PasswordRecoveryController;
use App\Http\Controllers\Settings\AccountRecoveryController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

Route::post('/accounts/add', [AccountSwitchController::class, 'add'])->middleware('throttle:20,1,account-switch');
Route::post('/accounts/{account}/switch', [AccountSwitchController::class, 'switch'])->whereNumber('account')->middleware('throttle:20,1,account-switch');
Route::post('/accounts/{account}/forget', [AccountSwitchController::class, 'forget'])->whereNumber('account')->middleware('throttle:20,1,account-switch');

Route::middleware('guest')->group(function () {
    Route::get('/forgot-password', [PasswordRecoveryController::class, 'request'])->name('password.request');
    Route::post('/forgot-password', [PasswordRecoveryController::class, 'send'])->middleware('throttle:password-recovery');
    Route::get('/forgot-password/code', [PasswordRecoveryController::class, 'code']);
    Route::post('/forgot-password/code', [PasswordRecoveryController::class, 'verify'])->middleware('throttle:10,10,password-recovery-code');
    Route::get('/reset-password', [PasswordRecoveryController::class, 'edit']);
    Route::post('/reset-password', [PasswordRecoveryController::class, 'update'])->middleware('throttle:6,1,password-recovery-reset');
});

Route::middleware(['auth', RequirePassword::class, 'throttle:10,1,account-recovery'])->group(function () {
    Route::post('/settings/recovery-email', [AccountRecoveryController::class, 'sendCode']);
    Route::post('/settings/recovery-email/verify', [AccountRecoveryController::class, 'verify']);
    Route::delete('/settings/recovery-email', [AccountRecoveryController::class, 'destroy']);
    Route::delete('/settings/trusted-devices/{device}', [AccountRecoveryController::class, 'forgetDevice']);
    Route::delete('/settings/trusted-devices', [AccountRecoveryController::class, 'forgetDevices']);
});
