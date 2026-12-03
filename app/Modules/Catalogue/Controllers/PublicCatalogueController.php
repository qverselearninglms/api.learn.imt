<?php

namespace App\Modules\Catalogue\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Services\PublicCatalogueService;
use Illuminate\Http\JsonResponse;

/**
 * Public, read-only programme catalogue for the marketing site
 * (PolyNek-API-SCHEMA/catalogue/API_CONTRACT.md). No auth:api — listed in
 * RouteAuthenticationTest::PUBLIC_URIS.
 */
class PublicCatalogueController extends Controller
{
    public function __construct(private readonly PublicCatalogueService $catalogue) {}

    public function faculties(): JsonResponse
    {
        return response()
            ->json(['data' => $this->catalogue->faculties()])
            // Public and identical for every visitor; let browsers/CDNs reuse it briefly.
            ->header('Cache-Control', 'public, max-age=300');
    }
}
