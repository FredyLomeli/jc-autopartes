<?php

namespace App\Http\Middleware;

use App\Services\CompanySettingService;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role ?? \App\Models\User::ROLE_ADMIN,
                    'role_label' => $user->roleLabel(),
                    'area' => $user->area ?? \App\Models\User::AREA_ADMIN,
                    'area_label' => $user->areaLabel(),
                    'is_active' => (bool) ($user->is_active ?? true),
                    'available_for_crm' => (bool) ($user->available_for_crm ?? true),
                    'is_admin' => $user->isAdmin(),
                    'allowed_modules' => $user->allowedModules(),
                ] : null,
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
            'business' => [
                'name' => config('business.name', 'JC Autopartes'),
                'city' => config('business.city', 'Tepatitlán de Morelos, Jalisco'),
                'whatsapp_display' => config('business.whatsapp_display', '33 3166 5290'),
                'whatsapp_is_simulated' => $this->resolveWhatsAppSimulatedFlag(),
            ],
        ];
    }

    private function resolveWhatsAppSimulatedFlag(): bool
    {
        try {
            return app(CompanySettingService::class)->getWhatsAppConfig()['is_simulated'];
        } catch (\Throwable) {
            return true;
        }
    }
}
