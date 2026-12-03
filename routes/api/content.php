<?php

use App\Modules\Content\Controllers\AnnouncementController;
use Illuminate\Support\Facades\Route;

// Public — "List published announcements (public)".
Route::get('/announcements', [AnnouncementController::class, 'index']);

Route::middleware('auth:api')->group(function () {
    Route::get('/announcements/all', [AnnouncementController::class, 'all']);
    Route::post('/announcements', [AnnouncementController::class, 'store']);
    Route::get('/announcements/{announcement}', [AnnouncementController::class, 'show'])->whereNumber('announcement');
    Route::patch('/announcements/{announcement}', [AnnouncementController::class, 'update'])->whereNumber('announcement');
    Route::delete('/announcements/{announcement}', [AnnouncementController::class, 'destroy'])->whereNumber('announcement');
    Route::patch('/announcements/{announcement}/publish', [AnnouncementController::class, 'publish'])->whereNumber('announcement');
    Route::patch('/announcements/{announcement}/unpublish', [AnnouncementController::class, 'unpublish'])->whereNumber('announcement');
});
