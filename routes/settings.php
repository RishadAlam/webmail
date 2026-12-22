<?php

use App\Http\Controllers\Settings\ConnectedAppsController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
/* @chisel-password-confirmation */
use Illuminate\Auth\Middleware\RequirePassword;
/* @end-chisel-password-confirmation */
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
});

Route::middleware(['auth'])->group(function () {
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        /* @chisel-password-confirmation */
        ->middleware(RequirePassword::class)
        /* @end-chisel-password-confirmation */
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1,password-update')
        ->name('user-password.update');

    Route::inertia('settings/appearance', 'settings/appearance')->name('appearance.edit');
    Route::inertia('settings/themes', 'settings/appearance')->name('themes.edit');
});

if (config('webmail.mcp_enabled')) {
    Route::middleware(['auth'])->group(function () {
        Route::get('settings/connected-apps', [ConnectedAppsController::class, 'edit'])->middleware('password.confirm')->name('connected-apps.edit');
        Route::put('settings/connected-apps/{client}', [ConnectedAppsController::class, 'update'])->whereUuid('client')->middleware('throttle:20,1,connected-apps')->name('connected-apps.update');
        Route::delete('settings/connected-apps/{client}', [ConnectedAppsController::class, 'destroy'])->whereUuid('client')->middleware('throttle:20,1,connected-apps')->name('connected-apps.destroy');
    });
}

/* @chisel-passkeys */
Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
/* @end-chisel-passkeys */
