<?php

use App\Modules\Hostel\Controllers\HostelAllocationController;
use App\Modules\Hostel\Controllers\HostelBlockController;
use App\Modules\Hostel\Controllers\HostelController;
use App\Modules\Hostel\Controllers\HostelRoomController;
use Illuminate\Support\Facades\Route;

Route::prefix('allocations')->group(function () {
    Route::get('/student/{studentId}', [HostelAllocationController::class, 'byStudent'])->whereNumber('studentId');
    Route::patch('/{allocation}/vacate', [HostelAllocationController::class, 'vacate'])->whereNumber('allocation');

    Route::get('/', [HostelAllocationController::class, 'index']);
    Route::post('/', [HostelAllocationController::class, 'store']);
});

Route::prefix('rooms')->group(function () {
    // Literal routes before the {room} wildcard.
    Route::get('/available', [HostelRoomController::class, 'available']);

    Route::get('/{room}', [HostelRoomController::class, 'show'])->whereNumber('room');
    Route::patch('/{room}', [HostelRoomController::class, 'update'])->whereNumber('room');
});

Route::prefix('blocks')->group(function () {
    Route::post('/{blockId}/rooms/bulk', [HostelRoomController::class, 'bulkStore'])->whereNumber('blockId');
    Route::get('/{blockId}/rooms', [HostelRoomController::class, 'index'])->whereNumber('blockId');
    Route::post('/{blockId}/rooms', [HostelRoomController::class, 'store'])->whereNumber('blockId');

    Route::get('/{block}', [HostelBlockController::class, 'show'])->whereNumber('block');
    Route::patch('/{block}', [HostelBlockController::class, 'update'])->whereNumber('block');
    Route::delete('/{block}', [HostelBlockController::class, 'destroy'])->whereNumber('block');
});

Route::get('/{hostelId}/blocks', [HostelBlockController::class, 'index'])->whereNumber('hostelId');
Route::post('/{hostelId}/blocks', [HostelBlockController::class, 'store'])->whereNumber('hostelId');

Route::get('/', [HostelController::class, 'index']);
Route::post('/', [HostelController::class, 'store']);
Route::get('/{hostel}', [HostelController::class, 'show'])->whereNumber('hostel');
Route::patch('/{hostel}', [HostelController::class, 'update'])->whereNumber('hostel');
Route::delete('/{hostel}', [HostelController::class, 'destroy'])->whereNumber('hostel');
