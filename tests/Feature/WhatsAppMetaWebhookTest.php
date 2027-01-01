<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use App\Services\CompanySettingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppMetaWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_meta_webhook_verification_validates_token(): void
    {
        config()->set('services.whatsapp.verify_token', 'jc-verify-secret-123');

        $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=99999')
            ->assertForbidden();

        $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=jc-verify-secret-123&hub.challenge=CHALLENGE_OK')
            ->assertOk()
            ->assertSeeText('CHALLENGE_OK');
    }

    public function test_meta_webhook_validates_signature_ingests_inbound_deduplicates_and_updates_statuses(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 18, 11, 0, 0, 'America/Mexico_City'));

        config()->set('services.whatsapp.app_secret', 'meta_app_secret_xyz');
        config()->set('services.whatsapp.driver', 'meta_cloud');
        config()->set('services.whatsapp.phone_number_id', '100200300');
        config()->set('services.whatsapp.access_token', 'token_live_abc');

        User::factory()->create([
            'role' => User::ROLE_SALES,
            'area' => User::AREA_SALES,
            'available_for_crm' => true,
        ]);

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => 'WABA_1',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'contacts' => [[
                            'profile' => ['name' => 'Juan Mecánico'],
                            'wa_id' => '523312345678',
                        ]],
                        'messages' => [[
                            'from' => '523312345678',
                            'id' => 'wamid.INBOUND_001',
                            'timestamp' => (string) now()->timestamp,
                            'type' => 'text',
                            'text' => ['body' => 'Hola, busco alternador Nissan NP300'],
                        ]],
                    ],
                ]],
            ]],
        ];

        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $validSig = 'sha256='.hash_hmac('sha256', $raw, 'meta_app_secret_xyz');

        // Firma inválida -> 401
        $this->postJson('/api/webhooks/whatsapp', $payload, [
            'X-Hub-Signature-256' => 'sha256=invalid',
        ])->assertStatus(401);

        // Firma válida -> procesa mensaje entrante
        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $validSig,
        ], $raw)
            ->assertOk()
            ->assertJson([
                'status' => 'ok',
                'processed_messages' => 1,
            ]);

        // Reenvío del mismo wamid -> deduplicado sin duplicar mensaje
        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $validSig,
        ], $raw)
            ->assertOk();

        $this->assertSame(1, WhatsAppMessage::query()->where('external_message_id', 'wamid.INBOUND_001')->count());
        $customer = Customer::query()->where('normalized_phone', '523312345678')->firstOrFail();
        $this->assertSame('Juan Mecánico', $customer->name);

        $conv = WhatsAppConversation::query()->where('customer_id', $customer->id)->firstOrFail();
        $this->assertFalse($conv->is_simulated);

        // Crear mensaje saliente y actualizar su estado vía webhook (delivered -> read)
        $outbound = WhatsAppMessage::query()->create([
            'conversation_id' => $conv->id,
            'direction' => WhatsAppMessage::DIRECTION_OUTBOUND,
            'message_type' => WhatsAppMessage::TYPE_TEXT,
            'body' => 'Sí lo tenemos disponible.',
            'external_message_id' => 'wamid.OUTBOUND_999',
            'status' => WhatsAppMessage::STATUS_SENT,
            'sent_at' => now(),
        ]);

        $statusPayload = [
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'statuses' => [[
                            'id' => 'wamid.OUTBOUND_999',
                            'status' => 'read',
                            'timestamp' => (string) now()->timestamp,
                        ]],
                    ],
                ]],
            ]],
        ];

        $statusRaw = json_encode($statusPayload, JSON_THROW_ON_ERROR);
        $statusSig = 'sha256='.hash_hmac('sha256', $statusRaw, 'meta_app_secret_xyz');

        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $statusSig,
        ], $statusRaw)
            ->assertOk()
            ->assertJson([
                'processed_statuses' => 1,
            ]);

        $this->assertSame(WhatsAppMessage::STATUS_READ, $outbound->fresh()->status);
    }

    public function test_meta_cloud_channel_dispatches_graph_api_and_enforces_24h_window(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 18, 12, 0, 0, 'America/Mexico_City'));

        config()->set('services.whatsapp.driver', 'meta_cloud');
        config()->set('services.whatsapp.phone_number_id', '999888777');
        config()->set('services.whatsapp.access_token', 'meta_live_token');
        config()->set('services.whatsapp.graph_version', 'v21.0');

        Http::fake([
            'https://graph.facebook.com/v21.0/999888777/messages' => Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.META_SENT_001']],
            ], 200),
        ]);

        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'area' => User::AREA_ADMIN,
        ]);

        $customer = Customer::query()->create([
            'name' => 'Cliente Ventana Cerrada',
            'phone' => '3355558899',
            'normalized_phone' => '523355558899',
            'source' => Customer::SOURCE_WHATSAPP,
        ]);

        $conversation = WhatsAppConversation::query()->create([
            'customer_id' => $customer->id,
            'phone' => '523355558899',
            'status' => WhatsAppConversation::STATUS_OPEN,
            'assigned_user_id' => $admin->id,
            'assigned_area' => User::AREA_ADMIN,
            'last_inbound_at' => now()->subHours(30),
            'is_simulated' => false,
        ]);

        // Texto libre fuera de 24h en modo real -> rechazado
        $this->actingAs($admin)
            ->post(route('admin.crm.send-message', $conversation), [
                'body' => 'Hola texto libre',
                'message_type' => WhatsAppMessage::TYPE_TEXT,
            ])
            ->assertSessionHas('error');

        Http::assertNothingSent();

        // Plantilla fuera de 24h en modo real -> enviada por Graph API y wamid guardado
        $this->actingAs($admin)
            ->post(route('admin.crm.send-message', $conversation), [
                'body' => 'Hola de nuevo, seguimos a tus órdenes.',
                'message_type' => WhatsAppMessage::TYPE_TEMPLATE,
                'template_name' => 'hello_world',
            ])
            ->assertRedirect(route('admin.crm.index', ['conversation' => $conversation->id]));

        Http::assertSentCount(1);
        Http::assertSent(function ($request): bool {
            return $request['type'] === 'template'
                && ($request['template']['name'] ?? null) === 'hello_world'
                && ($request['template']['language']['code'] ?? null) === 'en_US';
        });
        $this->assertDatabaseHas('whatsapp_messages', [
            'conversation_id' => $conversation->id,
            'external_message_id' => 'wamid.META_SENT_001',
            'status' => WhatsAppMessage::STATUS_SENT,
            'template_name' => 'hello_world',
        ]);
    }

    public function test_meta_cloud_send_failure_flashes_error_and_open_for_customer_respects_live_mode(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 18, 12, 0, 0, 'America/Mexico_City'));

        config()->set('services.whatsapp.driver', 'meta_cloud');
        config()->set('services.whatsapp.phone_number_id', '999888777');
        config()->set('services.whatsapp.access_token', 'meta_live_token');
        config()->set('services.whatsapp.graph_version', 'v21.0');

        Http::fake([
            'https://graph.facebook.com/v21.0/999888777/messages' => Http::sequence()
                ->push(['error' => ['message' => '(#132001) Template name does not exist in the translation']], 400)
                ->push(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.LIVE_OK_002']]], 200),
        ]);

        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'area' => User::AREA_ADMIN,
        ]);

        $customer = Customer::query()->create([
            'name' => 'Cliente En Vivo',
            'phone' => '3355551122',
            'normalized_phone' => '523355551122',
            'source' => Customer::SOURCE_WHATSAPP,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.crm.open-customer', $customer))
            ->assertRedirect();

        $conversation = WhatsAppConversation::query()->where('customer_id', $customer->id)->firstOrFail();
        $this->assertFalse($conversation->is_simulated);

        $conversation->update(['last_inbound_at' => now()]);

        // Falla Graph API -> flash de error con detalle de Meta (no éxito simulado)
        $this->actingAs($admin)
            ->post(route('admin.crm.send-message', $conversation), [
                'body' => 'Mensaje que fallará en Meta',
                'message_type' => WhatsAppMessage::TYPE_TEXT,
            ])
            ->assertRedirect(route('admin.crm.index', ['conversation' => $conversation->id]))
            ->assertSessionHas('error', fn (string $msg) => str_contains($msg, '#132001'));

        // Éxito Graph API -> flash específico de Meta Cloud API
        $this->actingAs($admin)
            ->post(route('admin.crm.send-message', $conversation), [
                'body' => 'Mensaje real exitoso',
                'message_type' => WhatsAppMessage::TYPE_TEXT,
            ])
            ->assertRedirect(route('admin.crm.index', ['conversation' => $conversation->id]))
            ->assertSessionHas('success', 'Mensaje enviado por WhatsApp (Meta Cloud API).');
    }

    public function test_whatsapp_connection_diagnostic_endpoint_validates_role_and_graph_response(): void
    {
        config()->set('services.whatsapp.phone_number_id', '999888777');
        config()->set('services.whatsapp.access_token', 'meta_live_token');
        config()->set('services.whatsapp.graph_version', 'v21.0');

        Http::fake([
            'https://graph.facebook.com/v21.0/999888777*' => Http::sequence()
                ->push([
                    'id' => '999888777',
                    'display_phone_number' => '+52 378 145 5737',
                    'verified_name' => 'JC Autopartes',
                    'quality_rating' => 'GREEN',
                ], 200)
                ->push(['error' => ['message' => 'Invalid OAuth access token.']], 401),
        ]);

        $sales = User::factory()->create([
            'role' => User::ROLE_SALES,
            'area' => User::AREA_SALES,
            'available_for_crm' => true,
        ]);
        $this->actingAs($sales)
            ->postJson(route('admin.settings.whatsapp.test-connection'))
            ->assertForbidden();

        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'area' => User::AREA_ADMIN,
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.settings.whatsapp.test-connection'))
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'phone_number_id' => '999888777',
                'verified_name' => 'JC Autopartes',
                'quality_rating' => 'GREEN',
            ]);

        $this->actingAs($admin)
            ->postJson(route('admin.settings.whatsapp.test-connection'))
            ->assertStatus(422)
            ->assertJson([
                'ok' => false,
                'message' => 'Invalid OAuth access token.',
            ]);
    }

    public function test_after_hours_inbound_sends_single_auto_reply_with_12h_cooldown_and_settings_persist(): void
    {
        // Domingo 21:00 MX -> fuera de horario laboral (Lun-Sáb)
        Carbon::setTestNow(Carbon::create(2026, 12, 20, 21, 0, 0, 'America/Mexico_City'));

        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'area' => User::AREA_ADMIN,
            'available_for_crm' => true,
        ]);

        $this->actingAs($admin)
            ->put(route('admin.settings.update'), [
                'settings' => [
                    CompanySettingService::KEY_WHATSAPP_MODE => 'simulated',
                    CompanySettingService::KEY_WHATSAPP_AFTER_HOURS_ENABLED => '1',
                    CompanySettingService::KEY_WHATSAPP_BUSINESS_DAYS => '1,2,3,4,5,6',
                    CompanySettingService::KEY_WHATSAPP_HOURS_START => '09:00',
                    CompanySettingService::KEY_WHATSAPP_HOURS_END => '18:30',
                    CompanySettingService::KEY_WHATSAPP_SAT_END => '14:00',
                    CompanySettingService::KEY_WHATSAPP_AFTER_HOURS_MESSAGE => 'Fuera de horario. Catálogo: {catalog_url}',
                ],
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)
            ->post(route('admin.crm.simulate-inbound'), [
                'phone' => '3344449900',
                'sender_name' => 'Cliente Nocturno',
                'preferred_area' => User::AREA_SALES,
                'body' => '¿Tienen marcha Aveo 2016?',
            ])
            ->assertRedirect();

        $conv = WhatsAppConversation::query()->where('phone', '523344449900')->firstOrFail();
        $this->assertNotNull($conv->last_auto_reply_at);
        $this->assertSame(2, $conv->messages()->count()); // inbound + 1 auto-reply

        // 1 hora después vuelve a escribir -> NO debe duplicar auto-respuesta (candado 12h)
        Carbon::setTestNow(Carbon::create(2026, 12, 20, 22, 0, 0, 'America/Mexico_City'));

        $this->actingAs($admin)
            ->post(route('admin.crm.simulate-inbound'), [
                'phone' => '3344449900',
                'body' => 'También busco el alternador.',
            ])
            ->assertRedirect();

        $this->assertSame(3, $conv->fresh()->messages()->count());
    }
}
