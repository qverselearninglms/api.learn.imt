<?php

namespace App\Modules\Fee\Services;

/**
 * GET /payments/banks. The proposal's own spec wants this "from an
 * enabled gateway's bank-list API, cached 24h" — but no Credo/FCMB bank-
 * list endpoint could be found or confirmed anywhere in their public
 * docs or either community client package (checked 2026-09-30). Rather
 * than guess an endpoint shape for a real external payments API with no
 * way to verify it, this serves a static, well-known CBN NUBAN bank-code
 * list instead — functionally equivalent for an admin picking a bank
 * (these codes rarely change) and carries none of the risk of silently
 * calling the wrong endpoint. Swap this for a real gateway call once the
 * correct endpoint is confirmed; nothing else in the settlement-account
 * flow needs to change when that happens, since callers only see
 * {code, name} either way.
 */
final class BankListService
{
    /** @return list<array{code: string, name: string}> */
    public static function all(): array
    {
        $banks = [
            '044' => 'Access Bank',
            '063' => 'Access Bank (Diamond)',
            '023' => 'Citibank Nigeria',
            '050' => 'Ecobank Nigeria',
            '070' => 'Fidelity Bank',
            '011' => 'First Bank of Nigeria',
            '214' => 'First City Monument Bank',
            '058' => 'Guaranty Trust Bank',
            '030' => 'Heritage Bank',
            '301' => 'Jaiz Bank',
            '082' => 'Keystone Bank',
            '526' => 'Parallex Bank',
            '076' => 'Polaris Bank',
            '101' => 'Providus Bank',
            '221' => 'Stanbic IBTC Bank',
            '068' => 'Standard Chartered Bank',
            '232' => 'Sterling Bank',
            '100' => 'Suntrust Bank',
            '032' => 'Union Bank of Nigeria',
            '033' => 'United Bank for Africa',
            '215' => 'Unity Bank',
            '035' => 'Wema Bank',
            '057' => 'Zenith Bank',
            '090267' => 'Kuda Bank',
            '090405' => 'Moniepoint MFB',
            '999992' => 'OPay',
            '100033' => 'PalmPay',
        ];

        $rows = [];
        foreach ($banks as $code => $name) {
            $rows[] = ['code' => $code, 'name' => $name];
        }
        usort($rows, fn (array $a, array $b) => $a['name'] <=> $b['name']);

        return $rows;
    }
}
