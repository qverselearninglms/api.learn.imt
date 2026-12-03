<?php

namespace App\Modules\Fee\Requests;

use App\Modules\Fee\Services\PaymentGatewayResolver;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateActiveGatewayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'gateway' => ['required', 'string', Rule::in(PaymentGatewayResolver::VALID_GATEWAYS)],
            // B30 item 1 (2026-09-29 bruno re-audit) — a gateway switch
            // wasn't auditable at all. Optional for now (no UI has asked
            // for it yet); recorded in the audit log when sent.
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
