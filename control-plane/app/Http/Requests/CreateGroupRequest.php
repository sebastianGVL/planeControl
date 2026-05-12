<?php

namespace App\Http\Requests;

use App\Application\Actions\Inputs\CreateGroupInput;
use Illuminate\Foundation\Http\FormRequest;

final class CreateGroupRequest extends FormRequest
{
    public function authorize(): bool { return true; }      // §17: authn out of scope

    public function rules(): array
    {
        return [
            'name'        => ['required', 'string', 'max:255'],
            'max_amperes' => ['required', 'integer', 'min:1'],
        ];
    }

    public function toInput(): CreateGroupInput
    {
        return new CreateGroupInput(
            name: $this->string('name')->toString(),
            maxAmperes: (int) $this->input('max_amperes'),
        );
    }
}
