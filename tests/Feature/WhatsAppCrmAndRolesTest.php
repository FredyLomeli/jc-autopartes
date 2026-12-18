<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\MercadoLibreOrder;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WhatsAppCrmAndRolesTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_manage_team_members_and_cannot_deactivate_self(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'area' => User::AREA_ADMIN,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.team.index'))
            ->assertOk();

        $this->actingAs($admin)
            ->post(route('admin.team.store'), [
                'name' => 'Laura Ventas',
                'email' => 'laura@jcautopartes.mx',
                'role' => User::ROLE_SALES,
                'area' => User::AREA_SALES,
                'is_active' => true,
                'available_for_crm' => true,
                'password' => 'SecretPass123!',
            ])
            ->assertRedirect(route('admin.team.index'));

        $laura = User::query()->where('email', 'laura@jcautopartes.mx')->firstOrFail();
        $this->assertSame(User::ROLE_SALES, $laura->role);
        $this->assertSame(User::AREA_SALES, $laura->area);
        $this->assertTrue($laura->available_for_crm);

        // No puede desactivarse a sí mismo
        $this->actingAs($admin)
            ->put(route('admin.team.update', $admin), [
                'name' => $admin->name,
                'email' => $admin->email,
                'role' => User::ROLE_ADMIN,
                'area' => User::AREA_ADMIN,
                'is_active' => false,
                'available_for_crm' => true,
            ])
            ->assertSessionHas('error');

        $this->assertTrue((bool) $admin->fresh()->is_active);
    }

    public function test_role_middleware_enforces_module_permissions_and_active_status(): void
    {
        $sales = User::factory()->create([
            'role' => User::ROLE_SALES,
            'area' => User::AREA_SALES,
            'is_active' => true,
            'available_for_crm' => true,
        ]);

        $this->actingAs($sales)->get(route('admin.crm.index'))->assertOk();
        $this->actingAs($sales)->get(route('admin.customers.index'))->assertOk();
        $this->actingAs($sales)->get(route('admin.team.index'))->assertForbidden();
        $this->actingAs($sales)->get(route('admin.settings.index'))->assertForbidden();

        $salesWithoutCrm = User::factory()->create([
            'role' => User::ROLE_SALES,
            'area' => User::AREA_SALES,
            'is_active' => true,
            'available_for_crm' => false,
        ]);
        $this->actingAs($salesWithoutCrm)->get(route('admin.crm.index'))->assertForbidden();

        $warehouseOnly = User::factory()->create([
            'role' => User::ROLE_WAREHOUSE,
            'area' => User::AREA_WAREHOUSE,
            'is_active' => true,
            'available_for_crm' => false,
        ]);

        $this->actingAs($warehouseOnly)->get(route('admin.orders.index'))->assertOk();
        $this->actingAs($warehouseOnly)->get(route('admin.crm.index'))->assertForbidden();
        $this->actingAs($warehouseOnly)->get(route('admin.team.index'))->assertForbidden();

        $warehouseWithCrm = User::factory()->create([
            'role' => User::ROLE_WAREHOUSE,
            'area' => User::AREA_WAREHOUSE,
            'is_active' => true,
            'available_for_crm' => true,
        ]);

        $this->actingAs($warehouseWithCrm)->get(route('admin.crm.index'))->assertOk();

        $inactive = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => false,
        ]);

        $this->actingAs($inactive)->get(route('admin.dashboard'))->assertForbidden();
    }

    public function test_simulated_inbound_message_creates_customer_assigns_round_robin_and_records_replies(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 18, 11, 0, 0, 'America/Mexico_City'));

        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'area' => User::AREA_ADMIN,
            'available_for_crm' => false,
        ]);

        $agentA = User::factory()->create([
            'name' => 'Asesor Uno',
            'role' => User::ROLE_SALES,
            'area' => User::AREA_SALES,
            'available_for_crm' => true,
            'last_assigned_crm_at' => null,
        ]);

        $agentB = User::factory()->create([
            'name' => 'Asesor Dos',
            'role' => User::ROLE_SALES,
            'area' => User::AREA_SALES,
            'available_for_crm' => true,
            'last_assigned_crm_at' => null,
        ]);

        // Primer mensaje simulado -> crea cliente WhatsApp y asigna a Asesor Uno
        $this->actingAs($admin)
            ->post(route('admin.crm.simulate-inbound'), [
                'phone' => '3312345678',
                'sender_name' => 'Taller Los Altos',
                'preferred_area' => User::AREA_SALES,
                'body' => 'Hola, busco calavera trasera Nissan Versa 2020',
            ])
            ->assertRedirect();

        $customer = Customer::query()->where('normalized_phone', '523312345678')->firstOrFail();
        $this->assertSame('Taller Los Altos', $customer->name);
        $this->assertSame(Customer::SOURCE_WHATSAPP, $customer->source);

        $conv1 = WhatsAppConversation::query()->where('customer_id', $customer->id)->firstOrFail();
        $this->assertSame($agentA->id, $conv1->assigned_user_id);
        $this->assertSame(1, $conv1->unread_count);
        $this->assertTrue($conv1->isWithin24HourWindow());

        // Segundo mensaje simulado de otro teléfono -> rota al Asesor Dos (round-robin)
        $this->actingAs($admin)
            ->post(route('admin.crm.simulate-inbound'), [
                'phone' => '3398765432',
                'sender_name' => 'Refaccionaria Centro',
                'preferred_area' => User::AREA_SALES,
                'body' => 'Cotización de fascia delantera',
            ])
            ->assertRedirect();

        $conv2 = WhatsAppConversation::query()->where('phone', '523398765432')->firstOrFail();
        $this->assertSame($agentB->id, $conv2->assigned_user_id);

        // Respuesta saliente + nota interna sobre conv1
        $this->actingAs($agentA)
            ->post(route('admin.crm.send-message', $conv1), [
                'body' => 'Sí la tenemos disponible para envío hoy mismo.',
                'message_type' => WhatsAppMessage::TYPE_TEXT,
            ])
            ->assertRedirect(route('admin.crm.index', ['conversation' => $conv1->id]));

        $this->actingAs($agentA)
            ->post(route('admin.crm.send-message', $conv1), [
                'body' => 'Verificar existencia física en anaquel B3.',
                'message_type' => WhatsAppMessage::TYPE_NOTE,
            ])
            ->assertRedirect(route('admin.crm.index', ['conversation' => $conv1->id]));

        $conv1->refresh();
        $this->assertSame(0, $conv1->unread_count);
        $this->assertSame(3, $conv1->messages()->count());
        $this->assertDatabaseHas('whatsapp_messages', [
            'conversation_id' => $conv1->id,
            'direction' => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status' => WhatsAppMessage::STATUS_SIMULATED,
        ]);
        $this->assertDatabaseHas('whatsapp_messages', [
            'conversation_id' => $conv1->id,
            'direction' => WhatsAppMessage::DIRECTION_INTERNAL,
            'message_type' => WhatsAppMessage::TYPE_NOTE,
        ]);

        Carbon::setTestNow();
    }

    public function test_can_open_crm_conversation_from_existing_customer_and_reassign(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'area' => User::AREA_ADMIN,
            'available_for_crm' => true,
        ]);
        $support = User::factory()->create([
            'role' => User::ROLE_SUPPORT,
            'area' => User::AREA_SUPPORT,
            'available_for_crm' => true,
        ]);

        $customer = Customer::query()->create([
            'name' => 'Cliente Existente Web',
            'phone' => '3355551234',
            'normalized_phone' => '523355551234',
            'source' => Customer::SOURCE_WEB,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.crm.open-customer', $customer))
            ->assertRedirect();

        $conversation = WhatsAppConversation::query()->where('customer_id', $customer->id)->firstOrFail();

        $this->actingAs($admin)
            ->patch(route('admin.crm.update-assignment', $conversation), [
                'assigned_user_id' => $support->id,
                'assigned_area' => User::AREA_SUPPORT,
                'status' => WhatsAppConversation::STATUS_PENDING,
            ])
            ->assertRedirect(route('admin.crm.index', ['conversation' => $conversation->id]));

        $conversation->refresh();
        $this->assertSame($support->id, $conversation->assigned_user_id);
        $this->assertSame(User::AREA_SUPPORT, $conversation->assigned_area);
        $this->assertSame(WhatsAppConversation::STATUS_PENDING, $conversation->status);
    }

    public function test_member_dashboard_hides_global_financial_totals_and_shows_personal_kpis(): void
    {
        $sales = User::factory()->create([
            'name' => 'Asesor Mostrador',
            'role' => User::ROLE_SALES,
            'area' => User::AREA_SALES,
            'available_for_crm' => true,
        ]);

        $this->actingAs($sales)
            ->post(route('admin.crm.simulate-inbound'), [
                'phone' => '3311223344',
                'sender_name' => 'Cliente Mostrador',
                'preferred_area' => User::AREA_SALES,
                'body' => '¿Tienen balatas?',
            ])
            ->assertRedirect();

        $conv = WhatsAppConversation::query()->firstOrFail();

        $this->actingAs($sales)
            ->post(route('admin.crm.send-message', $conv), [
                'body' => 'Sí tenemos en existencia.',
                'message_type' => WhatsAppMessage::TYPE_TEXT,
            ])
            ->assertRedirect();

        $this->actingAs($sales)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Dashboard')
                ->where('dashboardMode', 'member')
                ->where('catalogStats', null)
                ->where('orderStats', null)
                ->where('channelSummary', null)
                ->where('memberDashboard.role', User::ROLE_SALES)
                ->where('memberDashboard.kpis.0.label', 'Mis Chats Activos')
                ->where('memberDashboard.kpis.0.value', '1')
                ->where('memberDashboard.kpis.1.label', 'Clientes Contactados Hoy')
                ->where('memberDashboard.kpis.1.value', '1')
            );

        $warehouse = User::factory()->create([
            'role' => User::ROLE_WAREHOUSE,
            'area' => User::AREA_WAREHOUSE,
            'available_for_crm' => true,
        ]);

        $this->actingAs($warehouse)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Dashboard')
                ->where('dashboardMode', 'member')
                ->where('catalogStats', null)
                ->where('memberDashboard.role', User::ROLE_WAREHOUSE)
                ->where('memberDashboard.crm_enabled', true)
                ->where('memberDashboard.kpis.0.label', 'Pedidos por Empacar')
                ->where('memberDashboard.kpis.2.label', 'Mis Chats Activos')
            );

        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'area' => User::AREA_ADMIN,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Dashboard')
                ->where('dashboardMode', 'admin')
                ->whereNot('catalogStats', null)
            );
    }

    public function test_customer_detail_and_orders_list_use_spanish_status_labels_and_hide_revenue_from_members(): void
    {
        $sales = User::factory()->create([
            'role' => User::ROLE_SALES,
            'area' => User::AREA_SALES,
        ]);

        $customer = Customer::query()->create([
            'name' => 'Cliente Estatus Español',
            'phone' => '3344556677',
            'normalized_phone' => '523344556677',
            'source' => Customer::SOURCE_WEB,
        ]);

        Order::query()->create([
            'order_number' => 'JC-TEST-ES-1',
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'customer_email' => 'es@example.com',
            'customer_phone' => '3344556677',
            'delivery_method' => Order::DELIVERY_PICKUP,
            'items_subtotal' => 500,
            'shipping_cost' => 0,
            'total' => 500,
            'payment_status' => Order::PAYMENT_PAID,
            'order_status' => Order::STATUS_PREPARING,
        ]);

        MercadoLibreOrder::query()->create([
            'external_order_id' => '20000999888',
            'customer_id' => $customer->id,
            'status' => 'cancelled',
            'total_amount' => 900,
            'paid_amount' => 0,
            'sale_fee_total' => 0,
            'items_count' => 1,
        ]);

        $this->actingAs($sales)
            ->get(route('admin.customers.show', $customer))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Customers/Show')
                ->where('webOrders.0.order_status_label', 'En Preparación / Almacén')
                ->where('mlOrders.0.status_label', 'Cancelada')
            );

        $this->actingAs($sales)
            ->get(route('admin.orders.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Orders/Index')
                ->where('canViewFinancialTotals', false)
                ->missing('stats.formatted_total_revenue')
            );
    }
}
