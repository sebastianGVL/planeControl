<?php

namespace App\Http\Requests;

use App\Application\Actions\Inputs\UpdateRuleInput;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateRuleRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'priority'        => ['sometimes', 'integer'],
            'params'          => ['sometimes', 'array'],
            'effective_from'  => ['sometimes', 'nullable', 'date'],
            'effective_until' => ['sometimes', 'nullable', 'date'],
        ];
    }

    public function toInput(string $ruleId): UpdateRuleInput
    {
        return new UpdateRuleInput(
            ruleId: $ruleId,
            priority: $this->has('priority') ? (int) $this->input('priority') : null,
            params: $this->has('params') ? $this->array('params') : null,
            effectiveFrom: $this->has('effective_from') && $this->input('effective_from')
                ? CarbonImmutable::parse($this->input('effective_from')) : null,
            effectiveUntil: $this->has('effective_until') && $this->input('effective_until')
                ? CarbonImmutable::parse($this->input('effective_until')) : null,
        );
    }
}
