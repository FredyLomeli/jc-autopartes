<?php

namespace App\Http\Middleware;

use App\Models\PushSubscription;
use App\Services\CompanySettingService;
use App\Services\Notifications\WebPushNotificationService;
use App\Services\WhatsApp\WhatsAppCrmService;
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
                    'role' => $user->role,
                    'role_label' => $user->roleLabel(),
                    'area' => $user->area,
                    'area_label' => $user->areaLabel(),
                    'is_active' => $user->is_active !== false,
                    'available_for_crm' => (bool) ($user->available_for_crm ?? false),
                    'is_admin' => $user->isAdmin(),
                    'allowed_modules' => $user->allowedModules(),
                ] : null,
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
            'business' => $this->resolveBusinessSharedProps(),
            'crmNotifications' => fn () => $this->resolveCrmNotificationProps($user),
        ];
    }

    /**
     * @return array{
     *     unread_total: int,
     *     unread_conversations: int,
     *     latest_inbound_at: ?string,
     *     latest_activity_at: ?string,
     *     latest_message_id: int,
     *     latest_conversation_id: ?int,
     *     webpush_enabled: bool,
     *     vapid_public_key: string,
     *     subscribed_devices_count: int
     * }|null
     */
    private function resolveCrmNotificationProps(?\App\Models\User $user): ?array
    {
        if (! $user || ! $user->canAccessModule('crm')) {
            return null;
        }

        try {
            $state = app(WhatsAppCrmService::class)->getUnreadNotificationState($user);
            $pushService = app(WebPushNotificationService::class);
            $subscribedCount = PushSubscription::query()
                ->where('user_id', $user->id)
                ->count();

            return [
                'unread_total' => (int) $state['unread_total'],
                'unread_conversations' => (int) $state['unread_conversations'],
                'latest_inbound_at' => $state['latest_inbound_at'],
                'latest_activity_at' => $state['latest_activity_at'],
                'latest_message_id' => (int) $state['latest_message_id'],
                'latest_conversation_id' => $state['latest_conversation_id'],
                'webpush_enabled' => $pushService->isConfigured(),
                'vapid_public_key' => $pushService->getPublicKey(),
                'subscribed_devices_count' => $subscribedCount,
            ];
        } catch (\Throwable) {
            return null;
        }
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
