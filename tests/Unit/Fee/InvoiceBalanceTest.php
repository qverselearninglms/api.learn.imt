<?php

namespace Tests\Unit\Fee;

use App\Models\Payment\Invoice;
use PHPUnit\Framework\TestCase;

/** Invoice::balance() without bcmath (production PHP has none, 2026-12-21). */
class InvoiceBalanceTest extends TestCase
{
    private function balance(mixed $amount, mixed $paid): string
    {
        return (new Invoice())->forceFill(['amount' => $amount, 'amount_paid' => $paid])->balance();
    }

    public function test_balance_is_exact_to_the_kobo(): void
    {
        $this->assertSame('5000.00', $this->balance('5000.00', null));
        $this->assertSame('3765.44', $this->balance('5000.00', '1234.56'));
        $this->assertSame('0.30', $this->balance('0.50', '0.20'));
        $this->assertSame('0.00', $this->balance('150000.00', '150000.00'));
        $this->assertSame('-10.00', $this->balance('100.00', '110.00'));
    }
}
