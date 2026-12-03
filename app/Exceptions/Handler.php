<?php

namespace App\Exceptions;

use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * The list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        // Student problems (2026-11-19): the real cause of a server error is
        // kept on the request, so the admins' Student Problems page shows it
        // instead of a bare "Server Error". Logging is unchanged.
        $this->reportable(function (Throwable $e) {
            if (app()->bound('request')) {
                request()->attributes->set('problem_exception', mb_substr(class_basename($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')', 0, 500));
            }
        });
        $this->renderable(function (OutOfScopeException $e) {
            return response()->json($e->toResponseBody(), 403);
        });
        $this->renderable(function (\App\Modules\Result\Exceptions\ResultException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->errorCode], $e->getStatusCode());
        });

        $this->renderable(function (\App\Modules\Progression\Exceptions\ProgressionException $e) {
            return response()->json(array_merge(['message' => $e->getMessage(), 'code' => $e->errorCode], $e->context), $e->getStatusCode());
        });

        $this->renderable(function (\App\Modules\Enrollment\Exceptions\EnrollmentException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->errorCode], $e->getStatusCode());
        });

        $this->renderable(function (\App\Modules\User\Exceptions\UserException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->errorCode], $e->getStatusCode());
        });

        $this->renderable(function (\App\Modules\Fee\Services\NameEnquiryUnavailableException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'NAME_ENQUIRY_UNAVAILABLE'], 502);
        });

        $this->renderable(function (\App\Modules\Fee\Exceptions\PaymentRoutingException $e) {
            $body = ['message' => $e->getMessage(), 'code' => $e->errorCode];
            if ($e->details !== []) {
                $body['details'] = $e->details;
            }

            return response()->json($body, $e->getStatusCode());
        });

        // Every Moodle PULL reads Moodle's own database over the `moodle`
        // connection (MoodleDbReader). When that link is misconfigured or
        // unreachable, surface it as a 503 the admin can act on instead of a
        // bare "Server Error" 500 (found live 2026-10-07 on courses/pull).
        $this->renderable(function (\App\Modules\MoodleSync\Exceptions\MoodleDbUnavailableException $e) {
            return response()->json([
                'message' => 'Could not read the Moodle database — check the MOODLE_DB_* settings and that this server can reach it.',
                'code' => 'MOODLE_DB_UNAVAILABLE',
                'error' => $e->getMessage(),
            ], 503);
        });

        $this->renderable(function (\Illuminate\Database\QueryException $e) {
            if ($e->getConnectionName() !== 'moodle') {
                return null;
            }

            return response()->json([
                'message' => 'Could not read the Moodle database — check the MOODLE_DB_* settings and that this server can reach it.',
                'code' => 'MOODLE_DB_UNAVAILABLE',
                'error' => $e->getPrevious()?->getMessage() ?? $e->getMessage(),
            ], 503);
        });

        $this->renderable(function (\App\Modules\InstanceReset\Exceptions\InstanceResetException $e) {
            $body = ['message' => $e->getMessage(), 'code' => $e->errorCode];
            if ($e->details !== []) {
                $body['details'] = $e->details;
            }

            return response()->json($body, $e->getStatusCode());
        });

        $this->renderable(function (\App\Modules\StructureDeletion\Exceptions\StructureDeletionException $e) {
            $body = ['message' => $e->getMessage(), 'code' => $e->errorCode];
            if ($e->details !== []) {
                $body['details'] = $e->details;
            }

            return response()->json($body, $e->getStatusCode());
        });

        $this->reportable(function (Throwable $e) {
            // HttpExceptionInterface covers abort()/abort_if()/abort_unless() (404, 403,
            // 422, etc.) — expected, request-driven outcomes, not application bugs. Logging
            // every one of those at error level would bury genuine failures in noise.
            if ($e instanceof HttpExceptionInterface && $e->getStatusCode() < 500) {
                return;
            }
        });
    }

    /**
     * Extra context attached to every logged exception, on top of Laravel's defaults
     * (userId is already included upstream) — route name and request method+path make
     * grepping `storage/logs/laravel-*.log` for "what broke" far faster than a bare stack trace.
     */
    protected function context(): array
    {
        if (! app()->bound('request')) {
            return parent::context();
        }

        /** @var User|null $user */
        $user = request()?->user();

        return array_merge(parent::context(), array_filter([
            'route' => request()?->route()?->getName() ?? request()?->path(),
            'method' => request()?->method(),
            'userEmail' => $user?->email,
        ]));
    }

    protected function unauthenticated($request, AuthenticationException $exception): JsonResponse|\Illuminate\Http\RedirectResponse
    {
        if ($request instanceof Request && $request->is('api/*')) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        return parent::unauthenticated($request, $exception);
    }
}
