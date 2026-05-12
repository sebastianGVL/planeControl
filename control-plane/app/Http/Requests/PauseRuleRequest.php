<?php

namespace App\Http\Requests;

use App\Application\Actions\Inputs\PauseRuleInput;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

final class PauseRuleRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'by'     => ['sometimes', 'nullable', 'string', 'max:255'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'until'  => ['sometimes', 'nullable', 'date'],
        ];
    }

    public function toInput(string $ruleId): PauseRuleInput
    {
        return new PauseRuleInput(
            ruleId: $ruleId,
            by: $this->input('by'),
            reason: $this->input('reason'),
            until: $this->input('until') ? CarbonImmutable::parse($this->input('until')) : null,
        );
    }
}
