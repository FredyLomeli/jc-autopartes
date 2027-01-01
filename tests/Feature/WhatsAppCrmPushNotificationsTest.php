<?php

namespace Tests\Feature;

use App\Contracts\WebPushChannel;
use App\Jobs\SendCrmPushNotificationJob;
use App\Models\Customer;
use App\Models\PushSubscription;
use App\Models\User;
use App\Models\WhatsAppConversation;
use App\Services\Notifications\WebPushNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Tests\TestCase;

class WhatsAppCrmPushNotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.webpush.subject', 'mailto:test@jc-autopartes.mx');
        config()->set('services.webpush.public_key', 'PUBLIC_VAPID_KEY_TEST');
        config()->set('services.webpush.private_key', 'PRIVATE_VAPID_KEY_SECRET_TEST');
    }

    public function test_subscription_crud_deduplication_reassign_and_user_isolation(): void
    {
        $agentA = User::factory()->create([
            'role' => User::ROLE_SALES,
            'area' => User::AREA_SALES,
            'available_for_crm' => true,
        ]);
        $agentB = User::factory()->create([
            'role' => User::ROLE_SALES,
            'area' => User::AREA_SALES,
            'available_for_crm' => true,
        ]);

        $endpoint = 'https://fcm.googleapis.com/fcm/send/device-token-abc-123';

        $this->actingAs($agentA)
            ->postJson(route('admin.crm.push.subscribe'), [
                'endpoint' => $endpoint,
                'keys' => [
                    'p256dh' => 'p256dh-key-a',
                    'auth' => 'auth-token-a',
                ],
                'device_label' => 'Chrome en Android',
            ])
            ->assertOk()
            ->assertJson(['ok' => true, 'subscribed_devices_count' => 1]);

        // Reenviar mismo endpoint con mismo usuario deduplica sin duplicar filas
        $this->actingAs($agentA)
            ->postJson(route('admin.crm.push.subscribe'), [
                'endpoint' => $endpoint,
                'keys' => [
                    'p256dh' => 'p256dh-key-a2',
                    'auth' => 'auth-token-a2',
                ],
                'device_label' => 'Chrome actualizado',
            ])
            ->assertOk()
            ->assertJson(['ok' => true, 'subscribed_devices_count' => 1]);

        $this->assertSame(1, PushSubscription::query()->count());

        // Usuario B no puede borrar la suscripción de Usuario A
        $this->actingAs($agentB)
            ->deleteJson(route('admin.crm.push.unsubscribe'), [
                'endpoint' => $endpoint,
            ])
            ->assertOk()
            ->assertJson(['deleted' => false]);

        $this->assertSame(1, PushSubscription::query()->where('user_id', $agentA->id)->count());

        // Si Usuario B inicia sesión y registra el mismo navegador, se reasigna la propiedad
        $this->actingAs($agentB)
            ->postJson(route('admin.crm.push.subscribe'), [
                'endpoint' => $endpoint,
                'keys' => [
                    'p256dh' => 'p256dh-key-b',
                    'auth' => 'auth-token-b',
                ],
            ])
            ->assertOk()
            ->assertJson(['subscribed_devices_count' => 1]);

        $this->assertSame(1, PushSubscription::query()->count());
        $this->assertDatabaseHas('push_subscriptions', [
            'user_id' => $agentB->id,
            'endpoint_hash' => hash('sha256', $endpoint),
        ]);

        // Usuario B sí puede eliminar su propia suscripción
        $this->actingAs($agentB)
            ->deleteJson(route('admin.crm.push.unsubscribe'), [
                'endpoint' => $endpoint,
            ])
            ->assertOk()
            ->assertJson(['deleted' => true, 'subscribed_devices_count' => 0]);

        $this->assertSame(0, PushSubscription::query()->count());
    }

    public function test_subscription_rejects_unsafe_ssrf_endpoints_and_blocks_users_without_crm_access(): void
    {
        $sales = User::factory()->create([
            'role' => User::ROLE_SALES,
            'area' => User::AREA_SALES,
            'available_for_crm' => true,
        ]);

        foreach ([
            'http://fcm.googleapis.com/fcm/send/insecure',
            'https://localhost/push/test',
            'https://127.0.0.1/push/test',
            'https://10.0.0.5/push/test',
            'https://internal.local/push/test',
        ] as $badEndpoint) {
            $this->actingAs($sales)
                ->postJson(route('admin.crm.push.subscribe'), [
                    'endpoint' => $badEndpoint,
                    'keys' => [
                        'p256dh' => 'key',
                        'auth' => 'auth',
                    ],
                ])
                ->assertStatus(422);
        }

        $warehouseNoCrm = User::factory()->create([
            'role' => User::ROLE_WAREHOUSE,
            'area' => User::AREA_WAREHOUSE,
            'available_for_crm' => false,
        ]);

        $this->actingAs($warehouseNoCrm)->getJson(route('admin.crm.notification-state'))->assertForbidden();
        $this->actingAs($warehouseNoCrm)->postJson(route('admin.crm.push.subscribe'), [])->assertForbidden();
        $this->actingAs($warehouseNoCrm)->deleteJson(route('admin.crm.push.unsubscribe'), [])->assertForbidden();
        $this->actingAs($warehouseNoCrm)->postJson(route('admin.crm.push.test'))->assertForbidden();
    }

    public function test_notification_state_enforces_seg16_visibility_and_inertia_never_exposes_private_key(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'area' => User::AREA_ADMIN,
            'available_for_crm' => true,
        ]);
        $agentA = User::factory()->create([
            'role' => User::ROLE_SALES,
            'area' => User::AREA_SALES,
            'available_for_crm' => true,
        ]);
        $agentB = User::factory()->create([
            'role' => User::ROLE_SALES,
            'area' => User::AREA_SALES,
            'available_for_crm' => true,
        ]);

        $cust1 = Customer::query()->create(['name' => 'Uno', 'phone' => '3311110001', 'normalized_phone' => '523311110001', 'source' => Customer::SOURCE_WHATSAPP]);
        $cust2 = Customer::query()->create(['name' => 'Dos', 'phone' => '3311110002', 'normalized_phone' => '523311110002', 'source' => Customer::SOURCE_WHATSAPP]);
        $cust3 = Customer::query()->create(['name' => 'Tres', 'phone' => '3311110003', 'normalized_phone' => '523311110003', 'source' => Customer::SOURCE_WHATSAPP]);

        WhatsAppConversation::query()->create([
            'customer_id' => $cust1->id,
            'phone' => '523311110001',
            'status' => WhatsAppConversation::STATUS_OPEN,
            'assigned_user_id' => $agentA->id,
            'unread_count' => 2,
            'last_inbound_at' => now()->subMinute(),
            'last_message_at' => now()->subMinute(),
        ]);
        WhatsAppConversation::query()->create([
            'customer_id' => $cust2->id,
            'phone' => '523311110002',
            'status' => WhatsAppConversation::STATUS_OPEN,
            'assigned_user_id' => $agentB->id,
            'unread_count' => 5,
            'last_inbound_at' => now(),
            'last_message_at' => now(),
        ]);
        WhatsAppConversation::query()->create([
            'customer_id' => $cust3->id,
            'phone' => '523311110003',
            'status' => WhatsAppConversation::STATUS_OPEN,
            'assigned_user_id' => null,
            'unread_count' => 1,
            'last_inbound_at' => now()->subMinutes(2),
            'last_message_at' => now()->subMinutes(2),
        ]);

        // Asesor A solo ve los 2 propios + 1 sin asignar = 3 (no los 5 de B)
        $this->actingAs($agentA)
            ->getJson(route('admin.crm.notification-state'))
            ->assertOk()
            ->assertJson([
                'unread_total' => 3,
                'unread_conversations' => 2,
                'assigned_unread_total' => 2,
            ]);

        // Admin ve todos = 8
        $this->actingAs($admin)
            ->getJson(route('admin.crm.notification-state'))
            ->assertOk()
            ->assertJson([
                'unread_total' => 8,
                'unread_conversations' => 3,
            ]);

        // Shared props exponen public_key y nunca private_key
        $this->actingAs($agentA)
            ->get(route('admin.crm.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('crmNotifications.webpush_enabled', true)
                ->where('crmNotifications.vapid_public_key', 'PUBLIC_VAPID_KEY_TEST')
                ->where('crmNotifications.unread_total', 3)
                ->missing('crmNotifications.private_key')
                ->missing('crmNotifications.vapid_private_key')
            );
    }

    public function test_notification_state_tracks_latest_activity_even_when_unread_is_zero(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'area' => User::AREA_ADMIN,
            'available_for_crm' => true,
        ]);
        $agentA = User::factory()->create([
            'role' => User::ROLE_SALES,
            'area' => User::AREA_SALES,
            'available_for_crm' => true,
        ]);
        $agentB = User::factory()->create([
            'role' => User::ROLE_SALES,
            'area' => User::AREA_SALES,
            'available_for_crm' => true,
        ]);

        $custA = Customer::query()->create(['name' => 'A', 'phone' => '3311111001', 'normalized_phone' => '523311111001', 'source' => Customer::SOURCE_WHATSAPP]);
        $custB = Customer::query()->create(['name' => 'B', 'phone' => '3311111002', 'normalized_phone' => '523311111002', 'source' => Customer::SOURCE_WHATSAPP]);

        $convA = WhatsAppConversation::query()->create([
            'customer_id' => $custA->id,
            'phone' => '523311111001',
            'status' => WhatsAppConversation::STATUS_OPEN,
            'assigned_user_id' => $agentA->id,
            'unread_count' => 0,
            'last_inbound_at' => now()->subMinutes(5),
            'last_message_at' => now()->subMinutes(5),
        ]);
        $msgA = \App\Models\WhatsAppMessage::query()->create([
            'conversation_id' => $convA->id,
            'direction' => \App\Models\WhatsAppMessage::DIRECTION_INBOUND,
            'message_type' => \App\Models\WhatsAppMessage::TYPE_TEXT,
            'body' => 'Mensaje ya leído en A',
            'status' => \App\Models\WhatsAppMessage::STATUS_SIMULATED,
            'sent_at' => now()->subMinutes(5),
        ]);

        $convB = WhatsAppConversation::query()->create([
            'customer_id' => $custB->id,
            'phone' => '523311111002',
            'status' => WhatsAppConversation::STATUS_OPEN,
            'assigned_user_id' => $agentB->id,
            'unread_count' => 0,
            'last_inbound_at' => now(),
            'last_message_at' => now(),
        ]);
        $msgB = \App\Models\WhatsAppMessage::query()->create([
            'conversation_id' => $convB->id,
            'direction' => \App\Models\WhatsAppMessage::DIRECTION_INBOUND,
            'message_type' => \App\Models\WhatsAppMessage::TYPE_TEXT,
            'body' => 'Mensaje más reciente en B',
            'status' => \App\Models\WhatsAppMessage::STATUS_SIMULATED,
            'sent_at' => now(),
        ]);

        // Asesor A (unread = 0) recibe su propio latest_message_id y latest_inbound_at, sin filtrar B (SEG-16)
        $this->actingAs($agentA)
            ->getJson(route('admin.crm.notification-state'))
            ->assertOk()
            ->assertJson([
                'unread_total' => 0,
                'latest_message_id' => $msgA->id,
                'latest_conversation_id' => $convA->id,
            ])
            ->assertJsonStructure(['latest_inbound_at', 'latest_activity_at']);

        // Admin sí ve la actividad más reciente en B aunque unread_total sea 0
        $this->actingAs($admin)
            ->getJson(route('admin.crm.notification-state'))
            ->assertOk()
            ->assertJson([
                'unread_total' => 0,
                'latest_message_id' => $msgB->id,
                'latest_conversation_id' => $convB->id,
            ]);
    }

    public function test_inbound_and_assignment_dispatch_targeted_push_jobs(): void
    {
        Queue::fake();

        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'area' => User::AREA_ADMIN,
            'available_for_crm' => true,
        ]);
        $agentA = User::factory()->create([
            'role' => User::ROLE_SALES,
            'area' => User::AREA_SALES,
            'available_for_crm' => true,
        ]);
        $agentB = User::factory()->create([
            'role' => User::ROLE_SALES,
            'area' => User::AREA_SALES,
            'available_for_crm' => true,
        ]);

        $this->createSubscription($admin, 'https://fcm.googleapis.com/fcm/send/admin');
        $this->createSubscription($agentA, 'https://fcm.googleapis.com/fcm/send/agent-a');
        $this->createSubscription($agentB, 'https://fcm.googleapis.com/fcm/send/agent-b');

        $customer = Customer::query()->create([
            'name' => 'Cliente Asignado',
            'phone' => '3322223333',
            'normalized_phone' => '523322223333',
            'source' => Customer::SOURCE_WHATSAPP,
        ]);
        $convAssigned = WhatsAppConversation::query()->create([
            'customer_id' => $customer->id,
            'phone' => '523322223333',
            'status' => WhatsAppConversation::STATUS_OPEN,
            'assigned_user_id' => $agentA->id,
            'assigned_area' => User::AREA_SALES,
            'is_simulated' => true,
        ]);

        // 1) Mensaje entrante en chat asignado -> solo notifica a agentA
        $this->actingAs($admin)
            ->post(route('admin.crm.simulate-inbound'), [
                'phone' => '3322223333',
                'body' => 'Hola, sigo pendiente del faro',
            ])
            ->assertRedirect();

        Queue::assertPushed(SendCrmPushNotificationJob::class, function (SendCrmPushNotificationJob $job) use ($agentA, $convAssigned): bool {
            return $job->userIds === [$agentA->id]
                && ($job->payload['type'] ?? null) === 'inbound'
                && ($job->payload['conversation_id'] ?? null) === $convAssigned->id;
        });

        // 2) Reasignación manual a agentB -> notifica a agentB
        $this->actingAs($admin)
            ->patch(route('admin.crm.update-assignment', $convAssigned), [
                'assigned_user_id' => $agentB->id,
                'assigned_area' => User::AREA_SALES,
                'status' => WhatsAppConversation::STATUS_OPEN,
            ])
            ->assertRedirect();

        Queue::assertPushed(SendCrmPushNotificationJob::class, function (SendCrmPushNotificationJob $job) use ($agentB): bool {
            return $job->userIds === [$agentB->id]
                && ($job->payload['type'] ?? null) === 'assignment';
        });

        // 3) Auto-asignarse a sí mismo (admin) -> NO envía auto-notificación
        Queue::fake();
        $this->actingAs($admin)
            ->patch(route('admin.crm.update-assignment', $convAssigned), [
                'assigned_user_id' => $admin->id,
                'assigned_area' => User::AREA_ADMIN,
                'status' => WhatsAppConversation::STATUS_OPEN,
            ])
            ->assertRedirect();

        Queue::assertNotPushed(SendCrmPushNotificationJob::class);

        // 4) Mensaje entrante sin asignar cuando no hay agentes CRM -> notifica a admin
        User::query()->update(['available_for_crm' => false]);
        $this->actingAs($admin)
            ->post(route('admin.crm.simulate-inbound'), [
                'phone' => '3344445555',
                'body' => 'Mensaje sin asesor asignado',
            ])
            ->assertRedirect();

        Queue::assertPushed(SendCrmPushNotificationJob::class, function (SendCrmPushNotificationJob $job) use ($admin): bool {
            return $job->userIds === [$admin->id]
                && ($job->payload['type'] ?? null) === 'inbound';
        });
    }

    public function test_push_test_endpoint_validates_missing_subscriptions_and_missing_vapid_keys(): void
    {
        $agent = User::factory()->create([
            'role' => User::ROLE_SALES,
            'area' => User::AREA_SALES,
            'available_for_crm' => true,
        ]);

        // Sin suscripciones -> 422
        $this->actingAs($agent)
            ->postJson(route('admin.crm.push.test'))
            ->assertStatus(422)
            ->assertJson(['ok' => false]);

        // Con suscripción pero sin llaves VAPID -> 422
        $this->createSubscription($agent, 'https://fcm.googleapis.com/fcm/send/no-vapid');
        config()->set('services.webpush.public_key', '');
        config()->set('services.webpush.private_key', '');

        $this->actingAs($agent)
            ->postJson(route('admin.crm.push.test'))
            ->assertStatus(422)
            ->assertJson(['ok' => false]);
    }

    public function test_push_delivery_and_job_remove_expired_subscriptions(): void
    {
        $agent = User::factory()->create([
            'role' => User::ROLE_SALES,
            'area' => User::AREA_SALES,
            'available_for_crm' => true,
        ]);

        $subValid = $this->createSubscription($agent, 'https://fcm.googleapis.com/fcm/send/valid');
        $subExpired = $this->createSubscription($agent, 'https://fcm.googleapis.com/fcm/send/expired');

        $mock = Mockery::mock(WebPushChannel::class);
        $mock->shouldReceive('isConfigured')->andReturn(true);
        $mock->shouldReceive('getPublicKey')->andReturn('PUBLIC_VAPID_KEY_TEST');
        $mock->shouldReceive('sendNotification')
            ->withArgs(fn (array $sub) => $sub['endpoint'] === $subValid->endpoint)
            ->andReturn(['ok' => true, 'expired' => false, 'status_code' => 201, 'reason' => null]);
        $mock->shouldReceive('sendNotification')
            ->withArgs(fn (array $sub) => $sub['endpoint'] === $subExpired->endpoint)
            ->andReturn(['ok' => false, 'expired' => true, 'status_code' => 410, 'reason' => 'Gone']);

        $this->app->instance(WebPushChannel::class, $mock);

        $this->actingAs($agent)
            ->postJson(route('admin.crm.push.test'))
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'sent' => 1,
                'expired_removed' => 1,
            ]);

        $this->assertDatabaseHas('push_subscriptions', ['id' => $subValid->id]);
        $this->assertDatabaseMissing('push_subscriptions', ['id' => $subExpired->id]);
        $this->assertNotNull($subValid->fresh()->last_used_at);

        // También probar eliminación de suscripción expirada desde SendCrmPushNotificationJob::handle()
        $subExpiredJob = $this->createSubscription($agent, 'https://fcm.googleapis.com/fcm/send/expired-job');
        $mock->shouldReceive('sendNotification')
            ->withArgs(fn (array $sub) => $sub['endpoint'] === $subExpiredJob->endpoint)
            ->andReturn(['ok' => false, 'expired' => true, 'status_code' => 404, 'reason' => 'Not Found']);

        $job = new SendCrmPushNotificationJob([$agent->id], [
            'title' => 'Prueba Job',
            'body' => 'Cuerpo',
            'url' => '/admin/crm',
        ]);
        $job->handle(new WebPushNotificationService($mock));

        $this->assertDatabaseMissing('push_subscriptions', ['id' => $subExpiredJob->id]);
        $this->assertDatabaseHas('push_subscriptions', ['id' => $subValid->id]);
    }

    public function test_generate_vapid_keys_artisan_command_succeeds(): void
    {
        $this->artisan('push:generate-vapid-keys')
            ->expectsOutputToContain('VAPID_PUBLIC_KEY=')
            ->expectsOutputToContain('VAPID_PRIVATE_KEY=')
            ->assertSuccessful();
    }

    private function createSubscription(User $user, string $endpoint): PushSubscription
    {
        return PushSubscription::query()->create([
            'user_id' => $user->id,
            'endpoint' => $endpoint,
            'endpoint_hash' => hash('sha256', $endpoint),
            'public_key' => 'p256dh-test',
            'auth_token' => 'auth-test',
            'content_encoding' => 'aes128gcm',
        ]);
    }
}
