<?php

use App\Modules\Document\Controllers\DocumentController;
use Illuminate\Support\Facades\Route;

Route::get('/student/{studentId}', [DocumentController::class, 'byStudent'])->whereNumber('studentId');

Route::get('/', [DocumentController::class, 'index']);
Route::post('/', [DocumentController::class, 'store']);
Route::get('/{document}', [DocumentController::class, 'show'])->whereNumber('document');
Route::patch('/{document}', [DocumentController::class, 'update'])->whereNumber('document');
Route::delete('/{document}', [DocumentController::class, 'destroy'])->whereNumber('document');
Route::patch('/{document}/verify', [DocumentController::class, 'verify'])->whereNumber('document');
Route::patch('/{document}/reject', [DocumentController::class, 'reject'])->whereNumber('document');
Route::get('/{document}/download', [DocumentController::class, 'download'])->whereNumber('document')->name('documents.download');
