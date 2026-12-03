<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Payment routing (proposal, 2026-09-29) §3 — per-major-program settlement bank accounts and their per-gateway subaccount links. */
return new class extends Migration
{
    public function up(): void
    {
        // Defensive against a partial prior failure — see
        // 2026_10_01_000002's own comment for the full story.
        Schema::dropIfExists('settlement_account_gateway_links');
        Schema::dropIfExists('settlement_accounts');

        // Confirmed live 2026-10-03 — see 2026_10_01_000002's comment:
        // this environment's MySQL can't combine a STORED generated
        // column with a foreign key on the same table at all. The
        // originally-designed "(bankCode, accountNumber) unique while
        // active" constraint via a generated live_key column isn't
        // portable here — dropped; enforced in
        // SettlementAccountService::create() instead (a soft-deleted
        // account's pair is still free to reuse, same as the design
        // intended — Eloquent's SoftDeletes scope already excludes a
        // deleted row from that check automatically).
        Schema::create('settlement_accounts', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('major_program_id')->nullable(); // NULL = institution-wide
            $table->string('label', 120);
            $table->string('bank_code', 10);
            $table->string('bank_name', 120);
            $table->char('account_number', 10);
            $table->string('account_name', 160);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('created_by')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
            $table->softDeletes();

            $table->foreign('major_program_id')->references('id')->on('major_programs')->nullOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['major_program_id', 'is_active']);
            $table->index(['bank_code', 'account_number']); // backs SettlementAccountService's own duplicate check
        });

        Schema::create('settlement_account_gateway_links', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('settlement_account_id');
            $table->unsignedInteger('gateway_id');
            $table->string('subaccount_code', 100)->nullable();
            $table->enum('status', ['LINKED', 'PENDING', 'FAILED'])->default('PENDING');
            $table->string('message', 255)->nullable();
            $table->tinyInteger('attempts')->unsigned()->default(0);
            $table->dateTime('last_attempt_at')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('settlement_account_id')->references('id')->on('settlement_accounts')->cascadeOnDelete();
            $table->foreign('gateway_id')->references('id')->on('payment_gateways')->cascadeOnDelete();
            // Laravel's auto-generated name for this pair is 72 chars —
            // over MySQL's 64-char identifier limit (error 1059,
            // confirmed live 2026-10-04). Named explicitly instead.
            $table->unique(['settlement_account_id', 'gateway_id'], 'sagl_account_gateway_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settlement_account_gateway_links');
        Schema::dropIfExists('settlement_accounts');
    }
};
