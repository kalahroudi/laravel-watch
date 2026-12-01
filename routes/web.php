<?php

use Illuminate\Support\Facades\Route;
use Kalahroudi\Watch\Http\Controllers\AssetController;

Route::prefix(config('watch.path', 'watch'))
    ->middleware(config('watch.middleware', ['web']))
    ->group(function (): void {
        Route::livewire('/', 'watch.dashboard')->name('watch.dashboard');
        Route::livewire('/issues', 'watch.issues')->name('watch.issues');
        Route::livewire('/issues/{number}', 'watch.issue-show')->name('watch.issues.show');
        Route::livewire('/events/{type}', 'watch.events')->name('watch.events');
        Route::livewire('/traces/{traceId}', 'watch.trace-show')->name('watch.trace');
        Route::livewire('/ai', 'watch.ai')->name('watch.ai');
    });

Route::prefix(config('watch.path', 'watch'))->group(function (): void {
    Route::get('/watch.css', [AssetController::class, 'css'])->name('watch.css');
    Route::get('/watch.js', [AssetController::class, 'js'])->name('watch.js');
});
