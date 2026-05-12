<?php

namespace App\Http\Requests;

use App\Application\Actions\Inputs\CreateChargerInput;
use Illuminate\Foundation\Http\FormRequest;

final class CreateChargerRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'name'                   => ['required', 'string', 'max:255'],
            'external_id'            => ['required', 'string', 'max:255'],
            'hardware_max_amperes'   => ['required', 'integer', 'min:1'],
            'confirmation_required'  => ['required', 'boolean'],
        ];
    }

    public function toInput(string $groupId): CreateChargerInput
    {
        return new CreateChargerInput(
            groupId: $groupId,
            name: $this->string('name')->toString(),
            externalId: $this->string('external_id')->toString(),
            hardwareMaxAmperes: (int) $this->input('hardware_max_amperes'),
            confirmationRequired: (bool) $this->input('confirmation_required'),
        );
    }
}
