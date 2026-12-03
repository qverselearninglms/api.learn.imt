<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\PermissionController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\RolePermissionController;
use App\Http\Controllers\Api\RegistrationController;
use App\Http\Controllers\Api\UserRoleController;
use Illuminate\Support\Facades\Route;

// Public — auth_README.md "Authentication" section.
Route::post('/register', [RegistrationController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);
Route::post('/refresh', [AuthController::class, 'refresh']);
Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
Route::post('/reset-password', [AuthController::class, 'resetPassword']);

Route::middleware('auth:api')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    // tutor_onboarding_workflow.md §2-3 — self, authenticated password
    // change (distinct from the unauthenticated forgot/reset-password pair
    // above, which requires no prior session).
    Route::post('/change-password', [AuthController::class, 'changePassword']);

    // Not in auth_README.md/user_README.md — deliberate deviation, admin-only.
    // See RegistrationController::createByAdmin() docblock. (That controller also
    // asserts this itself — the route-level check is defense in depth.)
    Route::post('/users', [RegistrationController::class, 'createByAdmin'])->middleware('role:admin');

    // Everything below is marked "Admin" in the spec's endpoint tables (Roles,
    // Permissions, Role-Permission Assignments, User-Role Assignments) — auth:api
    // only proves identity, so role:admin enforces the Auth column itself.
    Route::middleware('role:admin')->group(function () {
        // "Roles" — full CRUD per spec table.
        Route::get('/roles', [RoleController::class, 'index']);
        Route::post('/roles', [RoleController::class, 'store']);
        Route::get('/roles/{role}', [RoleController::class, 'show'])->whereNumber('role');
        Route::get('/roles/{role}/users', [RoleController::class, 'users'])->whereNumber('role');
        Route::post('/roles/{role}/duplicate', [RoleController::class, 'duplicate'])->whereNumber('role');
        Route::patch('/roles/{role}', [RoleController::class, 'update'])->whereNumber('role');
        Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->whereNumber('role');

        // "Permissions" — spec table lists only GET (list) + POST (create).
        // PATCH is a deliberate deviation, added on explicit user instruction
        // 2026-08-12 (see PermissionController::update() docblock).
        Route::get('/permissions', [PermissionController::class, 'index']);
        Route::post('/permissions', [PermissionController::class, 'store']);
        Route::get('/permissions/{permission}', [PermissionController::class, 'show'])->whereNumber('permission');
        Route::patch('/permissions/{permission}', [PermissionController::class, 'update'])->whereNumber('permission');
        Route::delete('/permissions/{permission}', [PermissionController::class, 'destroy'])->whereNumber('permission');

        // "Role-Permission Assignments" — POST (assign) + DELETE (remove one).
        Route::post('/roles/{role}/permissions', [RolePermissionController::class, 'assign'])->whereNumber('role');
        Route::delete('/roles/{role}/permissions/{permission}', [RolePermissionController::class, 'detach'])
            ->whereNumber('role')->whereNumber('permission');

        // "User-Role Assignments" — POST (assign), DELETE (remove), GET (list).
        Route::post('/users/{userId}/roles', [UserRoleController::class, 'store'])->whereNumber('userId');
        Route::delete('/users/{userId}/roles/{roleId}', [UserRoleController::class, 'destroy'])
            ->whereNumber('userId')->whereNumber('roleId');
        Route::get('/users/{userId}/roles', [UserRoleController::class, 'index'])->whereNumber('userId');
    });
});
