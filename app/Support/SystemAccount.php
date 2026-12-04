<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * The account scheduled jobs act as. Was a hard-coded
 * control@run.qverse.engine, which exists on one deployment only: on any
 * other (IMT's is control@imt.engine) every scheduled course pull,
 * assessment sync and drift scan skipped, silently.
 *
 * config('app.system_account_email') (SYSTEM_ACCOUNT_EMAIL) when set and
 * found; otherwise the oldest super admin, like the other scheduled
 * commands (GenerateCurriculumOfferings).
 */
final class SystemAccount
{
    public static function resolve(): ?User
    {
        $email = trim((string) config('app.system_account_email'));
        if ($email !== '') {
            $user = User::query()->whereRaw('LOWER(TRIM(email)) = ?', [strtolower($email)])->first();
            if ($user !== null) {
                return $user;
            }
            // ERROR, not WARNING: production runs LOG_LEVEL=error.
            Log::error("SYSTEM_ACCOUNT_EMAIL $email matches no account; falling back to the oldest super admin.");
        }

        return User::query()->whereHas('roles', fn ($q) => $q->where('name', 'super_admin'))->oldest('id')->first();
    }
}
