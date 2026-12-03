<?php

namespace App\Http\Middleware;

use App\Modules\Audit\Services\UserProblemService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Student problems (2026-11-19): a failed request by a student or applicant
 * is recorded for the admins' "Student Problems" page. First in the api
 * group, so it also sees a 429 from the rate limiter.
 */
class RecordUserProblems
{
    public function __construct(private readonly UserProblemService $problems)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($response->getStatusCode() >= 400) {
            $this->problems->capture($request, $response);
        }

        return $response;
    }
}
