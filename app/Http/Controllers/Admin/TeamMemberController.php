<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaveTeamMemberRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Inertia\Response;

class TeamMemberController extends Controller
{
    public function index(): Response
    {
        $members = User::query()
            ->withCount('assignedConversations')
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get()
            ->map(fn (User $member) => [
                'id' => $member->id,
                'name' => $member->name,
                'email' => $member->email,
                'role' => $member->role ?? User::ROLE_ADMIN,
                'role_label' => $member->roleLabel(),
                'area' => $member->area ?? User::AREA_ADMIN,
                'area_label' => $member->areaLabel(),
                'is_active' => (bool) ($member->is_active ?? true),
                'available_for_crm' => (bool) ($member->available_for_crm ?? true),
                'assigned_conversations_count' => (int) $member->assigned_conversations_count,
                'created_at_formatted' => $member->created_at?->format('d/m/Y'),
            ])
            ->values()
            ->all();

        return Inertia::render('Admin/Team/Index', [
            'members' => $members,
            'roleOptions' => User::roleOptions(),
            'areaOptions' => User::areaOptions(),
            'roleModules' => User::ROLE_MODULES,
        ]);
    }

    public function store(SaveTeamMemberRequest $request): RedirectResponse
    {
        $data = $request->validated();

        User::query()->create([
            'name' => trim($data['name']),
            'email' => strtolower(trim($data['email'])),
            'role' => $data['role'],
            'area' => $data['area'],
            'is_active' => (bool) $data['is_active'],
            'available_for_crm' => (bool) $data['available_for_crm'],
            'password' => Hash::make($data['password']),
            'email_verified_at' => now(),
        ]);

        return redirect()
            ->route('admin.team.index')
            ->with('success', 'Integrante del equipo creado correctamente.');
    }

    public function update(SaveTeamMemberRequest $request, User $member): RedirectResponse
    {
        $data = $request->validated();
        $actingUser = $request->user();

        if ($actingUser && $member->id === $actingUser->id) {
            if (! $data['is_active']) {
                return back()->with('error', 'No puedes desactivar tu propio usuario mientras tienes la sesión abierta.');
            }

            if ($data['role'] !== User::ROLE_ADMIN) {
                return back()->with('error', 'No puedes quitarte el rol de Administrador a ti mismo.');
            }
        }

        $payload = [
            'name' => trim($data['name']),
            'email' => strtolower(trim($data['email'])),
            'role' => $data['role'],
            'area' => $data['area'],
            'is_active' => (bool) $data['is_active'],
            'available_for_crm' => (bool) $data['available_for_crm'],
        ];

        if (! empty($data['password'])) {
            $payload['password'] = Hash::make($data['password']);
        }

        $member->update($payload);

        return redirect()
            ->route('admin.team.index')
            ->with('success', "Usuario {$member->name} actualizado correctamente.");
    }
}
