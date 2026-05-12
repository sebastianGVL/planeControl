<?php

namespace App\Http\Requests;

use App\Application\Actions\Inputs\CreateRuleInput;
use App\Domain\Rule\RuleType;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CreateRuleRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'source'          => ['required', 'string', 'max:255'],
            'type'            => ['required', Rule::in(array_map(fn($t) => $t->value, RuleType::cases()))],
            'priority'        => ['required', 'integer'],
            'params'          => ['required', 'array'],
            'effective_from'  => ['nullable', 'date'],
            'effective_until' => ['nullable', 'date', 'after:effective_from'],
        ];
    }

    public function toInput(string $groupId): CreateRuleInput
    {
        return new CreateRuleInput(
            groupId: $groupId,
            source: $this->string('source')->toString(),
            type: RuleType::from($this->string('type')->toString()),
            priority: (int) $this->input('priority'),
            params: $this->array('params'),
            effectiveFrom: $this->input('effective_from') ? CarbonImmutable::parse($this->input('effective_from')) : null,
            effectiveUntil: $this->input('effective_until') ? CarbonImmutable::parse($this->input('effective_until')) : null,
        );
    }
}
