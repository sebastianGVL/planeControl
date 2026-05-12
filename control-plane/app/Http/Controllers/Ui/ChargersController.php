<?php

namespace App\Http\Controllers\Ui;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class ChargersController extends Controller
{
    public function store(string $group, Request $request, CreateChargerAction $action): RedirectResponse
    {
        $data = $request->validate([
            'name'                  => ['required', 'string', 'max:255'],
            'external_id'           => ['required', 'string', 'max:255'],
            'hardware_max_amperes'  => ['required', 'integer', 'min:1'],
            'confirmation_required' => ['sometimes', 'boolean'],
        ]);

        $action->execute(new CreateChargerInput(
            groupId: $group,
            name: $data['name'],
            externalId: $data['external_id'],
            hardwareMaxAmperes: (int) $data['hardware_max_amperes'],
            confirmationRequired: (bool) ($data['confirmation_required'] ?? false),
        ));

        return redirect()->route('groups.show', $group)
            ->with('success', "Charger '{$data['name']}' created.");
    }
}
