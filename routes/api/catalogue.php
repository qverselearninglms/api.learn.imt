<?php

use App\Modules\Catalogue\Controllers\PublicCatalogueController;
use Illuminate\Support\Facades\Route;

// Public — the marketing site's faculty/programme list, read before sign-in.
// PolyNek-API-SCHEMA/catalogue/API_CONTRACT.md. Read-only; no auth:api.
Route::get('/faculties', [PublicCatalogueController::class, 'faculties']);
