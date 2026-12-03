<?php

use App\Modules\Notification\Controllers\NotificationController;
use App\Modules\Notification\Controllers\TemplateController;
use Illuminate\Support\Facades\Route;

Route::prefix('templates')->group(function () {
    Route::get('/', [TemplateController::class, 'index']);
    Route::get('/{template}', [TemplateController::class, 'show'])->whereNumber('template');
    Route::post('/', [TemplateController::class, 'store']);
    Route::patch('/{template}', [TemplateController::class, 'update'])->whereNumber('template');
    Route::delete('/{template}', [TemplateController::class, 'destroy'])->whereNumber('template');
});

// Literal routes must be registered before the {notification} wildcard.
Route::get('/unread-count', [NotificationController::class, 'unreadCount']);
Route::post('/bulk', [NotificationController::class, 'bulkStore']);
Route::patch('/read-all', [NotificationController::class, 'markAllRead']);

Route::get('/', [NotificationController::class, 'index']);
Route::post('/', [NotificationController::class, 'store']);
Route::get('/{notification}', [NotificationController::class, 'show'])->whereNumber('notification');
Route::patch('/{notification}/read', [NotificationController::class, 'markRead'])->whereNumber('notification');
