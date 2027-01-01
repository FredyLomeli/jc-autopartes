<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\User;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use App\Services\CompanySettingService;
use App\Services\WhatsApp\WhatsAppCrmService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class WhatsAppCrmController extends Controller
{
    public function __construct(
        private readonly WhatsAppCrmService $crmService
    ) {}

    public function index(Request $request): Response
    {
        $filters = $request->only(['scope', 'status', 'area', 'search', 'conversation']);

        if ($request->filled('conversation')) {
            $conv = WhatsAppConversation::query()->find((int) $request->input('conversation'));
            if ($conv) {
                abort_unless(
                    $this->crmService->canUserViewConversation($request->user(), $conv),
                    403,
                    'No tienes permiso para ver esta conversación.'
                );
                $this->crmService->markAsRead($conv);
            }
        }

        return Inertia::render('Admin/WhatsApp/Index', $this->crmService->getInboxData(
            $request->user(),
            $filters
        ));
    }

    public function notificationState(Request $request): JsonResponse
    {
        return response()->json(
            $this->crmService->getUnreadNotificationState($request->user())
        );
    }

    public function openForCustomer(Request $request, Customer $customer): RedirectResponse
    {
        $existing = $this->crmService->findConversationForCustomer($customer);
        if ($existing) {
            abort_unless(
                $this->crmService->canUserViewConversation($request->user(), $existing),
                403,
                'No tienes permiso para abrir la conversación de este cliente.'
            );
        }

        try {
            $conversation = $this->crmService->openOrCreateConversationForCustomer(
                $customer,
                $request->user()
            );

            return redirect()
                ->route('admin.crm.index', ['conversation' => $conversation->id])
                ->with('success', "Conversación abierta para {$customer->name}.");
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function simulateInbound(Request $request, CompanySettingService $settings): RedirectResponse
    {
        abort_unless(
            (bool) $request->user()?->isAdmin() && (bool) $settings->getWhatsAppConfig()['is_simulated'],
            403,
            'La simulación de mensajes entrantes solo está disponible para el Administrador en modo simulado.'
        );

        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'sender_name' => ['nullable', 'string', 'max:140'],
            'body' => ['required', 'string', 'max:2000'],
            'preferred_area' => ['nullable', 'string', Rule::in(array_keys(User::areaOptions()))],
        ], [
            'phone.required' => 'Ingresa un teléfono de WhatsApp para simular el mensaje.',
            'body.required' => 'Escribe el contenido del mensaje simulado.',
        ]);

        try {
            $conversation = $this->crmService->receiveInboundMessage(
                $validated['phone'],
                $validated['body'],
                $validated['sender_name'] ?? null,
                $validated['preferred_area'] ?? null,
                true,
                ['simulated_by_user_id' => $request->user()?->id]
            );

            return redirect()
                ->route('admin.crm.index', ['conversation' => $conversation->id])
                ->with('success', 'Mensaje entrante simulado recibido en la bandeja CRM.');
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function sendMessage(Request $request, WhatsAppConversation $conversation): RedirectResponse
    {
        abort_unless(
            $this->crmService->canUserViewConversation($request->user(), $conversation),
            403,
            'No tienes permiso para responder en esta conversación.'
        );

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
            'message_type' => ['required', 'string', Rule::in([
                WhatsAppMessage::TYPE_TEXT,
                WhatsAppMessage::TYPE_TEMPLATE,
                WhatsAppMessage::TYPE_NOTE,
            ])],
            'template_name' => ['nullable', 'string', 'max:120'],
        ], [
            'body.required' => 'Escribe un mensaje o nota antes de enviar.',
        ]);

        try {
            $message = $this->crmService->sendOutboundMessage(
                $conversation,
                $request->user(),
                $validated['body'],
                $validated['message_type'],
                $validated['template_name'] ?? null
            );

            $redirect = redirect()->route('admin.crm.index', ['conversation' => $conversation->id]);

            if ($validated['message_type'] === WhatsAppMessage::TYPE_NOTE) {
                return $redirect->with('success', 'Nota interna guardada.');
            }

            if ($message->status === WhatsAppMessage::STATUS_FAILED) {
                $detail = trim((string) ($message->payload['error'] ?? ''));

                return $redirect->with(
                    'error',
                    $detail !== ''
                        ? "No se pudo enviar por WhatsApp (Meta): {$detail}"
                        : 'No se pudo enviar el mensaje por WhatsApp (Meta Cloud API).'
                );
            }

            if ((bool) ($message->payload['simulated'] ?? false)) {
                return $redirect->with('success', 'Mensaje enviado en modo simulado.');
            }

            return $redirect->with('success', 'Mensaje enviado por WhatsApp (Meta Cloud API).');
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function updateAssignment(Request $request, WhatsAppConversation $conversation): RedirectResponse
    {
        abort_unless(
            $this->crmService->canUserReassignConversations($request->user()),
            403,
            'Solo el Administrador puede reasignar conversaciones.'
        );

        $validated = $request->validate([
            'assigned_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'assigned_area' => ['nullable', 'string', Rule::in(array_keys(User::areaOptions()))],
            'status' => ['nullable', 'string', Rule::in(array_keys(WhatsAppConversation::statusOptions()))],
            'auto_assign' => ['nullable', 'boolean'],
        ]);

        if (! empty($validated['auto_assign'])) {
            $area = $validated['assigned_area'] ?? $conversation->assigned_area;
            $assigned = $this->crmService->reassignRoundRobin(
                $conversation,
                $area,
                $validated['status'] ?? null,
                $request->user()
            );

            return redirect()
                ->route('admin.crm.index', ['conversation' => $conversation->id])
                ->with(
                    $assigned ? 'success' : 'error',
                    $assigned
                        ? "Conversación asignada automáticamente a {$assigned->name}."
                        : 'No hay asesores activos disponibles para reparto automático en CRM.'
                );
        }

        $this->crmService->assignConversation(
            $conversation,
            $validated['assigned_user_id'] ?? null,
            $validated['assigned_area'] ?? null,
            $validated['status'] ?? null,
            $request->user()
        );

        return redirect()
            ->route('admin.crm.index', ['conversation' => $conversation->id])
            ->with('success', 'Asignación y estado de la conversación actualizados.');
    }

    public function markRead(Request $request, WhatsAppConversation $conversation): RedirectResponse
    {
        abort_unless(
            $this->crmService->canUserViewConversation($request->user(), $conversation),
            403,
            'No tienes permiso para acceder a esta conversación.'
        );

        $this->crmService->markAsRead($conversation);

        return redirect()->route('admin.crm.index', ['conversation' => $conversation->id]);
    }
}
