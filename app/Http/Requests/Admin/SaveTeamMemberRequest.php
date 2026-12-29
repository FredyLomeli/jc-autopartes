<?php

namespace App\Http\Requests\Admin;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class SaveTeamMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->canAccessModule('team');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $member = $this->route('member');
        $memberId = $member instanceof User ? $member->id : null;
        $isCreating = $memberId === null;

        return [
            'name' => ['required', 'string', 'max:120'],
            'email' => [
                'required',
                'string',
                'email',
                'max:160',
                Rule::unique('users', 'email')->ignore($memberId),
            ],
            'role' => ['required', 'string', Rule::in(array_keys(User::roleOptions()))],
            'area' => ['required', 'string', Rule::in(array_keys(User::areaOptions()))],
            'is_active' => ['required', 'boolean'],
            'available_for_crm' => ['required', 'boolean'],
            'password' => [$isCreating ? 'required' : 'nullable', 'string', Password::defaults(), 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Ingresa el nombre del integrante.',
            'email.required' => 'Ingresa el correo electrónico.',
            'email.unique' => 'Ya existe otro usuario registrado con este correo.',
            'password.required' => 'Define una contraseña inicial de al menos 10 caracteres con mayúsculas, minúsculas y números.',
            'password.min' => 'La contraseña debe tener al menos 10 caracteres.',
        ];
    }
}
