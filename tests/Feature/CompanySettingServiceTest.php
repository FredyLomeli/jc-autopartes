<?php

namespace Tests\Feature;

use App\Mail\OrderConfirmedCustomerMail;
use App\Mail\OrderNotificationAdminMail;
use App\Mail\OrderRefundedCustomerMail;
use App\Mail\OrderStatusUpdatedCustomerMail;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderRefund;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\CompanySettingService;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CompanySettingServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_service_returns_cached_settings(): void
    {
        SiteSetting::create([
            'key' => 'contact_phone_office',
            'value' => '378 688 2205',
            'group' => 'contact',
            'type' => 'string',
        ]);

        $service = app(CompanySettingService::class);

        $this->assertEquals('378 688 2205', $service->get('contact_phone_office'));
        $this->assertEquals('default', $service->get('non_existent', 'default'));
    }

    public function test_authenticated_user_can_view_and_update_settings(): void
    {
        $user = User::factory()->create();

        SiteSetting::create([
            'key' => 'company_name',
            'value' => 'JC Autopartes',
            'group' => 'general',
            'type' => 'string',
        ]);

        $response = $this->actingAs($user)->get(route('admin.settings.index'));
        $response->assertStatus(200);

        $updateResponse = $this->actingAs($user)->put(route('admin.settings.update'), [
            'settings' => [
                'company_name' => 'JC Autopartes Tepatitlán Oficial',
            ],
        ]);

        $updateResponse->assertSessionHas('success');
        $this->assertDatabaseHas('site_settings', [
            'key' => 'company_name',
            'value' => 'JC Autopartes Tepatitlán Oficial',
        ]);
    }

    public function test_authenticated_user_can_upload_and_reset_brand_logo(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();

        $upload = $this->actingAs($user)->post(route('admin.settings.logo.upload'), [
            'logo' => UploadedFile::fake()->image('jc-logo-oscuro.png', 400, 200),
        ]);

        $upload->assertSessionHas('success');
        $storedPath = app(CompanySettingService::class)->get('company_logo_path');
        $this->assertNotEmpty($storedPath);
        Storage::disk('public')->assertExists($storedPath);

        // El sitio público debe mostrar el logotipo cargado
        $this->get('/')->assertStatus(200)->assertSee('storage/' . $storedPath, false);

        // Restablecer al predeterminado
        $destroy = $this->actingAs($user)->delete(route('admin.settings.logo.destroy'));
        $destroy->assertSessionHas('success');
        Storage::disk('public')->assertMissing($storedPath);
        $this->assertSame('', (string) app(CompanySettingService::class)->get('company_logo_path'));
    }

    public function test_admin_can_save_valid_youtube_urls_and_rejects_invalid_domains(): void
    {
        $user = User::factory()->create();

        // Rechaza URL que no sea de YouTube
        $this->actingAs($user)
            ->put(route('admin.settings.update'), [
                'settings' => [
                    'company_youtube_url' => 'https://vimeo.com/123456789',
                ],
            ])
            ->assertSessionHasErrors('settings.company_youtube_url');

        // Acepta watch?v=, youtu.be/ y shorts/
        $this->actingAs($user)
            ->put(route('admin.settings.update'), [
                'settings' => [
                    'company_youtube_url' => 'https://youtu.be/dQw4w9WgXcQ',
                ],
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $service = app(CompanySettingService::class);
        $this->assertSame('https://www.youtube.com/embed/dQw4w9WgXcQ?rel=0', $service->getYoutubeEmbedUrl());
        $this->assertSame(
            'https://www.youtube.com/embed/AbCdEf12345?rel=0',
            $service->getYoutubeEmbedUrl('https://www.youtube.com/shorts/AbCdEf12345')
        );
        $this->assertSame(
            'https://www.youtube.com/embed/XyZ98765432?rel=0',
            $service->getYoutubeEmbedUrl('https://www.youtube.com/watch?v=XyZ98765432&t=12s')
        );
    }

    public function test_emails_orders_and_public_pages_use_dynamic_database_settings(): void
    {
        $service = app(CompanySettingService::class);
        $service->set('company_name', 'JC Autopartes Dinámico', ['group' => 'general', 'type' => 'string']);
        $service->set('contact_whatsapp_1', '378 999 1122', ['group' => 'contact', 'type' => 'string']);
        $service->set('contact_email', 'ventas.dinamico@ejemplo.com', ['group' => 'contact', 'type' => 'string']);
        $service->set('contact_address', 'Calle Nueva #555', ['group' => 'contact', 'type' => 'string']);
        $service->set('contact_colony', 'Centro', ['group' => 'contact', 'type' => 'string']);
        $service->set('contact_zip', '47656', ['group' => 'contact', 'type' => 'string']);
        $service->set('contact_city', 'Tepatitlán, Jalisco', ['group' => 'contact', 'type' => 'string']);
        $service->set('schedule_weekday', 'Lun-Vie 8:00-17:00', ['group' => 'contact', 'type' => 'string']);

        $order = new Order([
            'order_number' => 'JC-2026-99999',
            'customer_name' => 'Cliente Prueba',
            'customer_email' => 'cliente@ejemplo.com',
            'customer_phone' => '3780000000',
            'delivery_method' => Order::DELIVERY_PICKUP,
            'items_subtotal' => 1000,
            'shipping_cost' => 0,
            'total' => 1000,
            'currency' => 'MXN',
            'payment_status' => Order::PAYMENT_PAID,
            'order_status' => Order::STATUS_READY_FOR_PICKUP,
            'paid_at' => now(),
        ]);
        $order->setRelation('items', collect([
            new OrderItem([
                'product_id' => 1,
                'product_title' => 'Alternador Prueba',
                'product_sku' => 'SKU-TEST-1',
                'unit_price' => 1000,
                'quantity' => 1,
                'subtotal' => 1000,
            ]),
        ]));

        $confirmedMail = new OrderConfirmedCustomerMail($order);
        $confirmedHtml = $confirmedMail->render();
        $this->assertStringContainsString('https://wa.me/523789991122', $confirmedHtml);
        $this->assertStringContainsString('378 999 1122', $confirmedHtml);
        $this->assertStringContainsString('Calle Nueva #555, Col. Centro, C.P. 47656, Tepatitlán, Jalisco', $confirmedHtml);
        $this->assertSame('ventas.dinamico@ejemplo.com', $confirmedMail->envelope()->replyTo[0]->address);

        $statusHtml = (new OrderStatusUpdatedCustomerMail($order))->render();
        $this->assertStringContainsString('https://wa.me/523789991122', $statusHtml);
        $this->assertStringContainsString('Calle Nueva #555', $statusHtml);

        $refund = new OrderRefundedCustomerMail($order, new OrderRefund([
            'amount' => 1000,
            'reason' => 'Prueba',
            'is_partial' => false,
        ]));
        $this->assertStringContainsString('378 999 1122', $refund->render());

        Mail::fake();
        app(OrderService::class)->sendOrderConfirmedEmails($order);
        Mail::assertSent(OrderNotificationAdminMail::class, function (OrderNotificationAdminMail $mail) {
            return $mail->hasTo('ventas.dinamico@ejemplo.com');
        });

        $this->get(route('pages.contact'))
            ->assertOk()
            ->assertSee('378 999 1122', false)
            ->assertSee('https://wa.me/523789991122', false)
            ->assertSee('Calle Nueva #555', false)
            ->assertSee('ventas.dinamico@ejemplo.com', false)
            ->assertDontSee('33 3166 5290', false);
    }
}
