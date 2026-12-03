<?php

namespace App\Modules\LegacyMigration\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Payment\FeeType;
use App\Models\User;
use App\Modules\Fee\Services\PaymentGatewayResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * "Query reference" (2026-11-29) for an old Credo payment nobody was matched
 * to: asks Credo who paid it, finds the portal account, and works out what
 * it paid for, so it can be credited in one click.
 *
 *  - Credo: the transaction by its reference (status, amount, date, the
 *    payer's email, name and phone). If Credo can't be reached or doesn't
 *    know the reference (another merchant account), the old portal's own
 *    record of the payer is used instead.
 *  - The person: portal account by Credo's email, then the old portal's
 *    email, then phone number, then full name.
 *  - The fee, from the amount: a fee whose price is the amount (paid in
 *    full), or half of it (a 50% part payment), or more than it (another part
 *    payment), of the payment's category when known, for the person's
 *    programme and major programme.
 *  - The session, from the payment date: the session it falls in (the
 *    person's major programme's own), else the last one that had started.
 *    A session's own fee (e.g. "Tuition Fee 2025/2026") wins.
 */
class CredoReferenceQuery
{
    /** @return array<string, mixed> */
    public function run(object $row): array
    {
        $person = $row->legacy_user_id !== null
            ? json_decode((string) DB::table('legacy_archive_rows')->where('legacy_table', 'application_payments')->where('legacy_id', (string) $row->legacy_user_id)->value('data'), true) ?: []
            : [];

        $credo = $this->askCredo((string) $row->reference);
        $amount = $credo['amount'] ?? (float) $row->amount;
        $date = $credo['date'] ?? ($row->legacy_created_at !== null ? Carbon::parse($row->legacy_created_at) : null);

        $candidates = $this->people([
            'credo email' => $credo['email'] ?? null,
            'old portal email' => $person['email'] ?? $row->legacy_email,
        ], [$credo['phone'] ?? null, $person['phone_number'] ?? null],
            [[$credo['firstName'] ?? null, $credo['lastName'] ?? null], [$person['first_name'] ?? null, $person['last_name'] ?? null]]);

        $best = $candidates->first();
        $student = $best !== null ? DB::table('students')->where('user_id', $best['userId'])->first(['id', 'program_id']) : null;
        $majorProgramId = $student !== null ? DB::table('programs')->where('id', $student->program_id)->value('major_program_id') : null;
        $session = $this->sessionFor($date, $majorProgramId !== null ? (int) $majorProgramId : null);
        $fees = $this->fees($amount, $row->fee_category, $session, $student?->program_id, $majorProgramId !== null ? (int) $majorProgramId : null);
        $fee = $fees->first();

        $reasons = [];
        if ($best !== null) {
            $reasons[] = "Person matched by {$best['matchedBy']}.";
        }
        if ($session !== null && $date !== null) {
            $reasons[] = 'Paid on '.$date->toDateString().", in {$session->name}.";
        }
        if ($fee !== null) {
            $reasons[] = match ($fee['kind']) {
                'FULL' => "The amount is {$fee['name']}'s full price.",
                'HALF' => "The amount is half of {$fee['name']} (a 50% part payment).",
                default => "A part payment of {$fee['name']}.",
            };
        }

        return [
            'credo' => $credo,
            'payer' => [
                'name' => trim(implode(' ', array_filter([$person['first_name'] ?? null, $person['other_name'] ?? null, $person['last_name'] ?? null]))) ?: null,
                'email' => $person['email'] ?? $row->legacy_email, 'phone' => $person['phone_number'] ?? null,
            ],
            'amount' => $amount,
            'paidAt' => $date?->toISOString(),
            'candidates' => $candidates->values()->all(),
            'session' => $session !== null ? ['id' => $session->id, 'name' => $session->name] : null,
            'fees' => $fees->values()->all(),
            'suggestion' => [
                'userId' => $best['userId'] ?? null,
                'feeTypeId' => $fee['id'] ?? null,
                'sessionId' => $fee['sessionId'] ?? $session?->id,
                'reasons' => $reasons,
            ],
            'warning' => ($credo['found'] ?? false) && ($credo['status'] ?? null) !== 'success'
                ? 'Credo does not report this payment as successful ('.($credo['message'] ?? $credo['status']).'). Do not credit it unless the bursary confirms it.'
                : null,
        ];
    }

    /** @return array<string, mixed> */
    private function askCredo(string $reference): array
    {
        if (trim($reference) === '') {
            return ['found' => false, 'error' => 'No Credo reference.'];
        }
        try {
            $r = app(PaymentGatewayResolver::class)->resolve('credo')->verifyTransaction($reference);
        } catch (Throwable $e) {
            return ['found' => false, 'error' => 'Credo could not be asked: '.Str::limit($e->getMessage(), 200)];
        }
        $d = (array) ($r['gatewayResponse'] ?? []);
        if ($d === [] || ($r['amount'] ?? null) === null && ! isset($d['transRef']) && ! isset($d['businessRef'])) {
            return ['found' => false, 'error' => 'Credo does not know this reference (it may belong to another Credo account).'];
        }
        $c = is_array($d['customer'] ?? null) ? $d['customer'] : [];
        $pick = fn (array $keys, array ...$sources) => collect($keys)->flatMap(fn ($k) => array_map(fn ($s) => $s[$k] ?? null, $sources))->first(fn ($v) => is_scalar($v) && trim((string) $v) !== '');
        $email = $pick(['customerEmail', 'email', 'customerId'], $c, $d);
        $name = (string) ($pick(['customerName', 'fullName', 'name'], $c, $d) ?? '');
        $first = $pick(['firstName', 'customerFirstName'], $c, $d) ?? (Str::contains($name, ' ') ? Str::before($name, ' ') : null);
        $last = $pick(['lastName', 'customerLastName'], $c, $d) ?? (Str::contains($name, ' ') ? Str::afterLast($name, ' ') : null);
        $when = $pick(['transactionDate', 'transDate', 'paymentDate', 'createdAt', 'dateCreated', 'updatedAt'], $d);

        return [
            'found' => true,
            'status' => $r['status'] ?? null,
            'message' => $r['message'] ?? null,
            'amount' => isset($r['amount']) ? (float) $r['amount'] : null,
            'date' => $when !== null ? rescue(fn () => Carbon::parse((string) $when), null, false) : null,
            'email' => is_string($email) && str_contains($email, '@') ? strtolower(trim($email)) : null,
            'firstName' => $first, 'lastName' => $last,
            'phone' => $pick(['phoneNo', 'phoneNumber', 'customerPhoneNumber', 'phone'], $c, $d),
        ];
    }

    /** @return Collection<int, array<string, mixed>> */
    private function people(array $emails, array $phones, array $names): Collection
    {
        $found = collect();
        $add = function (?User $u, string $by) use ($found) {
            if ($u !== null && ! $found->has($u->id)) {
                $found->put($u->id, ['userId' => $u->id, 'name' => trim($u->first_name.' '.$u->last_name), 'email' => $u->email, 'matchedBy' => $by,
                    'isStudent' => DB::table('students')->where('user_id', $u->id)->exists()]);
            }
        };
        foreach ($emails as $by => $email) {
            if (is_string($email) && str_contains($email, '@')) {
                $add(User::query()->whereRaw('LOWER(email) = ?', [strtolower(trim($email))])->first(), $by);
            }
        }
        foreach (array_filter($phones) as $phone) {
            $digits = substr(preg_replace('/\D/', '', (string) $phone), -10);
            if (strlen($digits) === 10) {
                User::query()->where('phone_number', 'like', "%$digits")->limit(3)->get()->each(fn ($u) => $add($u, 'phone number'));
            }
        }
        foreach ($names as [$first, $last]) {
            if ($first && $last) {
                User::query()->whereRaw('LOWER(first_name) = ? AND LOWER(last_name) = ?', [strtolower(trim($first)), strtolower(trim($last))])
                    ->limit(3)->get()->each(fn ($u) => $add($u, 'name'));
            }
        }

        // Students first, then the order found (email beats phone beats name).
        return $found->values()->sortBy(fn ($p, $i) => [$p['isStudent'] ? 0 : 1, $i])->values();
    }

    private function sessionFor(?Carbon $date, ?int $majorProgramId): ?AcademicSession
    {
        if ($date === null) {
            return null;
        }
        $scope = fn ($q) => $majorProgramId === null ? $q : $q->where(fn ($w) => $w->where('major_program_id', $majorProgramId)->orWhereNull('major_program_id'));

        return AcademicSession::query()->tap($scope)->where('start_date', '<=', $date)->where('end_date', '>=', $date)->orderByDesc('major_program_id')->first()
            ?? AcademicSession::query()->tap($scope)->where('start_date', '<=', $date)->orderByDesc('start_date')->first();
    }

    /** @return Collection<int, array<string, mixed>> best first */
    private function fees(float $amount, ?string $category, ?AcademicSession $session, ?int $programId, ?int $majorProgramId): Collection
    {
        return FeeType::query()
            ->when($category !== null, fn ($q) => $q->where('category', $category), fn ($q) => $q->whereIn('category', ['APPLICATION', 'ACCEPTANCE', 'TUITION']))
            ->where('amount', '>', 0)
            ->where(fn ($q) => $q->whereNull('description')->orWhere('description', '!=', \App\Modules\LegacyMigration\Support\FeeTypes::PLACEHOLDER))
            ->when($programId !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('program_id')->orWhere('program_id', $programId)))
            ->when($majorProgramId !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('major_program_id')->orWhere('major_program_id', $majorProgramId)))
            ->get()
            ->map(function (FeeType $f) use ($amount, $session) {
                $price = (float) $f->amount;
                $kind = match (true) {
                    abs($price - $amount) < 0.5 => 'FULL',
                    abs($price / 2 - $amount) < 0.5 => 'HALF',
                    $amount < $price && $f->category === 'TUITION' => 'PART',
                    default => null,
                };
                if ($kind === null) {
                    return null;
                }
                $sessionScore = $session === null ? 1 : ($f->session_id === $session->id ? 0 : ($f->session_id === null ? 1 : 3));
                $score = $sessionScore * 10 + ['FULL' => 0, 'HALF' => 1, 'PART' => 2][$kind] + ($f->program_id !== null ? 0 : 0.5) + ($f->is_active ? 0 : 0.2);

                return ['id' => $f->id, 'name' => $f->name, 'category' => $f->category, 'price' => $price, 'kind' => $kind,
                    'sessionId' => $f->session_id, 'session' => $f->session_id !== null ? AcademicSession::query()->whereKey($f->session_id)->value('name') : null, 'score' => $score];
            })
            ->filter()
            ->sortBy('score')
            ->values()
            ->take(6);
    }
}
