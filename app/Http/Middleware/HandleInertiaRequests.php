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
            'business' => $this->resolveBusinessSharedProps(),
        ];
    }

    /**
     * @return array{name: string, city: string, whatsapp_display: string, whatsapp_is_simulated: bool}
     */
    private function resolveBusinessSharedProps(): array
    {
        try {
            $settingService = app(CompanySettingService::class);
            $profile = $settingService->getBusinessProfile();

            return [
                'name' => (string) ($profile['name'] ?? 'JC Autopartes'),
                'city' => (string) ($profile['city'] ?? 'Tepatitlán de Morelos, Jalisco'),
                'whatsapp_display' => (string) ($profile['whatsapp_display'] ?? '378 145 5737'),
                'whatsapp_is_simulated' => $settingService->getWhatsAppConfig()['is_simulated'],
            ];
        } catch (\Throwable) {
            return [
                'name' => (string) config('business.name', 'JC Autopartes'),
                'city' => (string) config('business.city', 'Tepatitlán de Morelos, Jalisco'),
                'whatsapp_display' => (string) config('business.whatsapp_display', '378 145 5737'),
                'whatsapp_is_simulated' => true,
            ];
        }
    }
}
