<?php

namespace App\Services\WhatsApp;

use App\Contracts\WhatsAppChannel;
use App\Models\Customer;
use App\Models\MercadoLibreOrder;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use App\Services\CompanySettingService;
use App\Services\CustomerDirectoryService;
use App\Services\Notifications\WebPushNotificationService;
use App\Services\PriceService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WhatsAppCrmService
{
    private readonly WebPushNotificationService $pushNotifications;

    public function __construct(
        private readonly WhatsAppChannel $channel,
        private readonly CustomerDirectoryService $customerDirectory,
        private readonly PriceService $priceService,
        private readonly CompanySettingService $settings,
        ?WebPushNotificationService $pushNotifications = null,
    ) {
        $this->pushNotifications = $pushNotifications ?? app(WebPushNotificationService::class);
    }

    public function normalizePhone(?string $phone): ?string
    {
        return $this->customerDirectory->normalizePhone($phone);
    }

    public function findOrCreateCustomerByPhone(string $rawPhone, ?string $customerName = null): Customer
    {
        $normalized = $this->normalizePhone($rawPhone);
        if (! $normalized) {
            throw new \InvalidArgumentException('Ingresa un número telefónico válido (al menos 10 dígitos) para WhatsApp.');
        }

        $cleanName = trim((string) $customerName);
        $customer = Customer::query()
            ->where('normalized_phone', $normalized)
            ->first();

        if (! $customer) {
            return Customer::query()->create([
                'name' => $cleanName !== '' ? substr($cleanName, 0, 140) : 'WhatsApp '.$rawPhone,
                'phone' => substr(trim($rawPhone), 0, 32),
                'normalized_phone' => $normalized,
                'source' => Customer::SOURCE_WHATSAPP,
            ]);
        }

        if ($cleanName !== '' && (str_starts_with($customer->name, 'WhatsApp ') || str_starts_with($customer->name, 'Cliente '))) {
            $customer->update([
                'name' => substr($cleanName, 0, 140),
            ]);
        }

        return $customer;
    }

    public function canUserViewConversation(User $user, WhatsAppConversation $conversation): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $conversation->assigned_user_id === null
            || (int) $conversation->assigned_user_id === (int) $user->id;
    }

    public function canUserReassignConversations(User $user): bool
    {
        return $user->isAdmin();
    }

    public function findConversationForCustomer(Customer $customer): ?WhatsAppConversation
    {
        $phone = $customer->normalized_phone ?: $this->normalizePhone($customer->phone);
        if (! $phone) {
            return null;
        }

        return WhatsAppConversation::query()
            ->where('phone', $phone)
            ->first();
    }

    public function openOrCreateConversationForCustomer(
        Customer $customer,
        ?User $actor = null,
        bool $autoAssign = true,
        ?string $preferredArea = null
    ): WhatsAppConversation {
        $phone = $customer->normalized_phone ?: $this->normalizePhone($customer->phone);
        if (! $phone) {
            throw new \InvalidArgumentException('El cliente no tiene un número de teléfono válido para abrir conversación en WhatsApp.');
        }

        return DB::transaction(function () use ($customer, $phone, $actor, $autoAssign, $preferredArea) {
            $conversation = WhatsAppConversation::query()
                ->where('phone', $phone)
                ->first();

            if (! $conversation) {
                $conversation = WhatsAppConversation::query()->create([
                    'customer_id' => $customer->id,
                    'phone' => $phone,
                    'status' => WhatsAppConversation::STATUS_OPEN,
                    'assigned_area' => $preferredArea ?: ($actor?->area ?: User::AREA_SALES),
                    'last_message_at' => now(),
                    'is_simulated' => $this->settings->getWhatsAppConfig()['is_simulated'],
                ]);

                if ($actor && ! $actor->isAdmin() && $actor->is_active) {
                    $conversation->update(['assigned_user_id' => $actor->id]);
                } elseif ($autoAssign) {
                    $assigned = $this->autoAssignRoundRobin($conversation, $conversation->assigned_area);
                    if (! $assigned && $actor && $actor->is_active) {
                        $conversation->update(['assigned_user_id' => $actor->id]);
                    }
                }
            } elseif ($conversation->status === WhatsAppConversation::STATUS_RESOLVED) {
                $conversation->update(['status' => WhatsAppConversation::STATUS_OPEN]);
            }

            return $conversation->fresh();
        });
    }

    /**
     * Registra un mensaje entrante (simulado en Slice 2 o webhook real en Slice 3).
     *
     * @param  array<string, mixed>  $payload
     */
    public function receiveInboundMessage(
        string $rawPhone,
        string $body,
        ?string $senderName = null,
        ?string $preferredArea = null,
        ?bool $isSimulated = null,
        array $payload = [],
        ?string $externalMessageId = null,
        ?Carbon $receivedAt = null
    ): WhatsAppConversation {
        $cleanBody = trim($body);
        if ($cleanBody === '') {
            throw new \InvalidArgumentException('El mensaje entrante no puede estar vacío.');
        }

        if ($externalMessageId !== null && $externalMessageId !== '') {
            $existing = WhatsAppMessage::query()
                ->where('external_message_id', $externalMessageId)
                ->first();

            if ($existing) {
                return $existing->conversation->fresh(['customer', 'assignedUser', 'messages.sender']);
            }
        }

        $effectiveSimulated = $isSimulated ?? $this->settings->getWhatsAppConfig()['is_simulated'];
        $timestamp = $receivedAt ?? now();

        $conversation = DB::transaction(function () use (
            $rawPhone,
            $cleanBody,
            $senderName,
            $preferredArea,
            $effectiveSimulated,
            $payload,
            $externalMessageId,
            $timestamp
        ) {
            $customer = $this->findOrCreateCustomerByPhone($rawPhone, $senderName);
            $phone = (string) $customer->normalized_phone;

            $conversation = WhatsAppConversation::query()
                ->where('phone', $phone)
                ->lockForUpdate()
                ->first();

            $targetArea = $preferredArea && array_key_exists($preferredArea, User::areaOptions())
                ? $preferredArea
                : User::AREA_SALES;

            if (! $conversation) {
                $conversation = WhatsAppConversation::query()->create([
                    'customer_id' => $customer->id,
                    'phone' => $phone,
                    'status' => WhatsAppConversation::STATUS_OPEN,
                    'assigned_area' => $targetArea,
                    'unread_count' => 0,
                    'is_simulated' => $effectiveSimulated,
                ]);
            }

            if (! $conversation->assigned_user_id) {
                $this->autoAssignRoundRobin($conversation, $preferredArea ?: $conversation->assigned_area);
            }

            $msgExternalId = ($externalMessageId !== null && $externalMessageId !== '')
                ? $externalMessageId
                : ($effectiveSimulated ? 'sim_in_' : 'wa_in_').Str::uuid();

            WhatsAppMessage::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => WhatsAppMessage::DIRECTION_INBOUND,
                'message_type' => WhatsAppMessage::TYPE_TEXT,
                'body' => $cleanBody,
                'external_message_id' => $msgExternalId,
                'status' => $effectiveSimulated ? WhatsAppMessage::STATUS_SIMULATED : WhatsAppMessage::STATUS_DELIVERED,
                'payload' => $payload !== [] ? $payload : null,
                'sent_at' => $timestamp,
            ]);

            $conversation->update([
                'customer_id' => $customer->id,
                'status' => $conversation->status === WhatsAppConversation::STATUS_RESOLVED
                    ? WhatsAppConversation::STATUS_OPEN
                    : $conversation->status,
                'assigned_area' => $preferredArea ?: ($conversation->assigned_area ?: $targetArea),
                'last_message_preview' => Str::limit($cleanBody, 120),
                'last_message_at' => $timestamp,
                'last_inbound_at' => $timestamp,
                'unread_count' => (int) $conversation->unread_count + 1,
                'is_simulated' => $effectiveSimulated,
            ]);

            return $conversation->fresh();
        });

        $this->maybeSendAfterHoursAutoReply($conversation, $timestamp);

        $this->pushNotifications->dispatchInboundNotification($conversation, $cleanBody);

        return $conversation->fresh(['customer', 'assignedUser', 'messages.sender']);
    }

    public function sendOutboundMessage(
        WhatsAppConversation $conversation,
        User $sender,
        string $body,
        string $messageType = WhatsAppMessage::TYPE_TEXT,
        ?string $templateName = null
    ): WhatsAppMessage {
        $cleanBody = trim($body);
        if ($cleanBody === '') {
            throw new \InvalidArgumentException('Escribe un mensaje o nota antes de enviar.');
        }

        if (! in_array($messageType, [WhatsAppMessage::TYPE_TEXT, WhatsAppMessage::TYPE_TEMPLATE, WhatsAppMessage::TYPE_NOTE], true)) {
            $messageType = WhatsAppMessage::TYPE_TEXT;
        }

        $waConfig = $this->settings->getWhatsAppConfig();
        if (! $waConfig['is_simulated'] && $messageType === WhatsAppMessage::TYPE_TEXT && ! $conversation->isWithin24HourWindow()) {
            throw new \InvalidArgumentException('La ventana oficial de 24 horas de Meta cerró para este cliente. Selecciona y envía una plantilla aprobada.');
        }

        return DB::transaction(function () use ($conversation, $sender, $cleanBody, $messageType, $templateName, $waConfig) {
            $now = now();

            if ($messageType === WhatsAppMessage::TYPE_NOTE) {
                $message = WhatsAppMessage::query()->create([
                    'conversation_id' => $conversation->id,
                    'direction' => WhatsAppMessage::DIRECTION_INTERNAL,
                    'message_type' => WhatsAppMessage::TYPE_NOTE,
                    'body' => $cleanBody,
                    'status' => WhatsAppMessage::STATUS_SENT,
                    'sender_user_id' => $sender->id,
                    'sent_at' => $now,
                ]);

                $conversation->update([
                    'last_message_preview' => Str::limit('[Nota] '.$cleanBody, 120),
                    'last_message_at' => $now,
                    'unread_count' => 0,
                ]);

                return $message->fresh('sender');
            }

            $templateCode = $messageType === WhatsAppMessage::TYPE_TEMPLATE
                ? ($templateName ?: 'follow_up')
                : null;

            $delivered = $messageType === WhatsAppMessage::TYPE_TEMPLATE
                ? $this->channel->sendTemplateMessage($conversation->phone, (string) $templateCode, [
                    'body' => $cleanBody,
                    'customer_name' => $conversation->customer?->name,
                    'language' => $this->resolveTemplateLanguage((string) $templateCode),
                ])
                : $this->channel->sendTextMessage($conversation->phone, $cleanBody);

            $meta = $this->channel->lastDispatchMetadata();
            $isSimulatedDispatch = (bool) ($meta['simulated'] ?? $waConfig['is_simulated']);

            $status = $delivered
                ? ($isSimulatedDispatch ? WhatsAppMessage::STATUS_SIMULATED : WhatsAppMessage::STATUS_SENT)
                : WhatsAppMessage::STATUS_FAILED;

            $externalId = $meta['external_message_id'] ?? (($isSimulatedDispatch ? 'sim_out_' : 'wa_out_').Str::uuid());

            $message = WhatsAppMessage::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => WhatsAppMessage::DIRECTION_OUTBOUND,
                'message_type' => $messageType,
                'body' => $cleanBody,
                'template_name' => $templateCode,
                'external_message_id' => $externalId,
                'status' => $status,
                'sender_user_id' => $sender->id,
                'payload' => [
                    'simulated' => $isSimulatedDispatch,
                    'error' => $meta['error'] ?? null,
                    'response' => $meta['payload'] ?? [],
                ],
                'sent_at' => $now,
            ]);

            $conversationUpdates = [
                'last_message_preview' => Str::limit($cleanBody, 120),
                'last_message_at' => $now,
                'unread_count' => 0,
                'is_simulated' => $isSimulatedDispatch,
            ];

            if (! $conversation->assigned_user_id) {
                $conversationUpdates['assigned_user_id'] = $sender->id;
                $conversationUpdates['assigned_area'] = $conversation->assigned_area ?: $sender->area;
            }

            $conversation->update($conversationUpdates);

            return $message->fresh('sender');
        });
    }

    /**
     * Actualiza el estado de entrega/lectura de un mensaje saliente desde el webhook de Meta Cloud API.
     *
     * @param  array<string, mixed>  $rawStatus
     */
    public function updateMessageStatusFromWebhook(string $externalMessageId, string $status, array $rawStatus = []): ?WhatsAppMessage
    {
        $cleanId = trim($externalMessageId);
        if ($cleanId === '') {
            return null;
        }

        $message = WhatsAppMessage::query()
            ->where('external_message_id', $cleanId)
            ->first();

        if (! $message) {
            return null;
        }

        $normalized = match (strtolower(trim($status))) {
            'sent' => WhatsAppMessage::STATUS_SENT,
            'delivered' => WhatsAppMessage::STATUS_DELIVERED,
            'read' => WhatsAppMessage::STATUS_READ,
            'failed' => WhatsAppMessage::STATUS_FAILED,
            default => null,
        };

        if ($normalized === null) {
            return $message;
        }

        $rank = [
            WhatsAppMessage::STATUS_QUEUED => 1,
            WhatsAppMessage::STATUS_SENT => 2,
            WhatsAppMessage::STATUS_DELIVERED => 3,
            WhatsAppMessage::STATUS_READ => 4,
            WhatsAppMessage::STATUS_FAILED => 5,
        ];

        $currentRank = $rank[$message->status] ?? 0;
        $nextRank = $rank[$normalized] ?? 0;

        if ($nextRank > $currentRank || $normalized === WhatsAppMessage::STATUS_FAILED) {
            $payload = is_array($message->payload) ? $message->payload : [];
            $payload['webhook_status'] = $rawStatus;

            $message->update([
                'status' => $normalized,
                'payload' => $payload,
            ]);
        }

        return $message->fresh();
    }

    private function maybeSendAfterHoursAutoReply(WhatsAppConversation $conversation, Carbon $referenceTime): void
    {
        $hoursConfig = $this->settings->getWhatsAppBusinessHoursConfig();
        if (! $hoursConfig['enabled']) {
            return;
        }

        $withinHours = $this->settings->isWithinWhatsAppBusinessHours($referenceTime);
        $hasAvailableAgents = User::query()
            ->where('is_active', true)
            ->where('available_for_crm', true)
            ->exists();

        if ($withinHours && $hasAvailableAgents) {
            return;
        }

        if ($conversation->last_auto_reply_at && $conversation->last_auto_reply_at->greaterThan($referenceTime->copy()->subHours(12))) {
            return;
        }

        $reason = ! $withinHours ? 'after_hours' : 'no_available_agents';
        $autoBody = str_replace('{catalog_url}', route('catalog.index'), $hoursConfig['message']);

        $delivered = $this->channel->sendTextMessage($conversation->phone, $autoBody);
        $meta = $this->channel->lastDispatchMetadata();
        $isSimulatedDispatch = (bool) ($meta['simulated'] ?? true);

        WhatsAppMessage::query()->create([
            'conversation_id' => $conversation->id,
            'direction' => WhatsAppMessage::DIRECTION_OUTBOUND,
            'message_type' => WhatsAppMessage::TYPE_TEXT,
            'body' => $autoBody,
            'external_message_id' => $meta['external_message_id'] ?? (($isSimulatedDispatch ? 'sim_auto_' : 'wa_auto_').Str::uuid()),
            'status' => $delivered
                ? ($isSimulatedDispatch ? WhatsAppMessage::STATUS_SIMULATED : WhatsAppMessage::STATUS_SENT)
                : WhatsAppMessage::STATUS_FAILED,
            'sender_user_id' => null,
            'payload' => [
                'auto_reply' => true,
                'reason' => $reason,
                'error' => $meta['error'] ?? null,
                'response' => $meta['payload'] ?? [],
            ],
            'sent_at' => now(),
        ]);

        $conversation->update([
            'last_auto_reply_at' => $referenceTime,
            'last_message_preview' => Str::limit('[Auto] '.$autoBody, 120),
            'last_message_at' => now(),
        ]);
    }

    public function assignConversation(
        WhatsAppConversation $conversation,
        ?int $assignedUserId,
        ?string $assignedArea = null,
        ?string $status = null,
        ?User $actor = null
    ): WhatsAppConversation {
        $previousUserId = $conversation->assigned_user_id ? (int) $conversation->assigned_user_id : null;
        $assignedUser = null;

        $updated = DB::transaction(function () use ($conversation, $assignedUserId, $assignedArea, $status, $previousUserId, &$assignedUser) {
            $user = $assignedUserId
                ? User::query()
                    ->where('is_active', true)
                    ->where(fn (Builder $q) => $q->where('available_for_crm', true)->orWhere('role', User::ROLE_ADMIN))
                    ->find($assignedUserId)
                : null;
            $assignedUser = $user;

            $resolvedArea = $assignedArea && array_key_exists($assignedArea, User::areaOptions())
                ? $assignedArea
                : ($user?->area ?? $conversation->assigned_area);

            $resolvedStatus = $status && array_key_exists($status, WhatsAppConversation::statusOptions())
                ? $status
                : $conversation->status;

            $conversation->update([
                'assigned_user_id' => $user?->id,
                'assigned_area' => $resolvedArea,
                'status' => $resolvedStatus,
            ]);

            if ($user && (int) $user->id !== $previousUserId) {
                $user->update(['last_assigned_crm_at' => now()]);
            }

            return $conversation->fresh(['customer', 'assignedUser']);
        });

        if ($assignedUser && (int) $assignedUser->id !== $previousUserId) {
            $this->pushNotifications->dispatchAssignmentNotification($updated, $assignedUser, $actor);
        }

        return $updated;
    }

    public function reassignRoundRobin(
        WhatsAppConversation $conversation,
        ?string $area = null,
        ?string $status = null,
        ?User $actor = null
    ): ?User {
        $previousUserId = $conversation->assigned_user_id ? (int) $conversation->assigned_user_id : null;

        $assigned = DB::transaction(function () use ($conversation, $area, $status) {
            $candidate = $this->autoAssignRoundRobin($conversation, $area);

            if ($status && array_key_exists($status, WhatsAppConversation::statusOptions())) {
                $conversation->update(['status' => $status]);
            }

            return $candidate;
        });

        if ($assigned && (int) $assigned->id !== $previousUserId) {
            $this->pushNotifications->dispatchAssignmentNotification(
                $conversation->fresh(['customer']),
                $assigned,
                $actor
            );
        }

        return $assigned;
    }

    /**
     * Devuelve un resumen ligero de no leídos y actividad reciente respetando SEG-16.
     *
     * @return array{
     *     unread_total: int,
     *     unread_conversations: int,
     *     assigned_unread_total: int,
     *     latest_conversation_id: ?int,
     *     latest_customer_name: ?string,
     *     latest_preview: ?string,
     *     latest_inbound_at: ?string,
     *     latest_activity_at: ?string,
     *     latest_message_id: int
     * }
     */
    public function getUnreadNotificationState(User $viewer): array
    {
        $visibleQuery = WhatsAppConversation::query();
        if (! $viewer->isAdmin()) {
            $visibleQuery->where(function (Builder $q) use ($viewer) {
                $q->where('assigned_user_id', $viewer->id)
                    ->orWhereNull('assigned_user_id');
            });
        }

        $agg = (clone $visibleQuery)
            ->selectRaw('COALESCE(SUM(unread_count), 0) as unread_total')
            ->selectRaw('COALESCE(SUM(CASE WHEN unread_count > 0 THEN 1 ELSE 0 END), 0) as unread_conversations')
            ->selectRaw('COALESCE(SUM(CASE WHEN assigned_user_id = ? THEN unread_count ELSE 0 END), 0) as assigned_unread_total', [$viewer->id])
            ->selectRaw('MAX(last_inbound_at) as max_inbound_at')
            ->selectRaw('MAX(last_message_at) as max_message_at')
            ->first();

        $unreadTotal = (int) ($agg->unread_total ?? 0);
        $unreadConversations = (int) ($agg->unread_conversations ?? 0);
        $assignedUnreadTotal = (int) ($agg->assigned_unread_total ?? 0);

        $latestMessageId = (int) (WhatsAppMessage::query()
            ->whereIn('conversation_id', (clone $visibleQuery)->select('id'))
            ->max('id') ?? 0);

        $latest = (clone $visibleQuery)
            ->with('customer:id,name,phone')
            ->when($unreadTotal > 0, fn (Builder $q) => $q->where('unread_count', '>', 0))
            ->orderByDesc('last_inbound_at')
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->first(['id', 'customer_id', 'phone', 'last_message_preview', 'last_inbound_at', 'last_message_at']);

        $maxInboundAt = ! empty($agg->max_inbound_at)
            ? Carbon::parse($agg->max_inbound_at)->toIso8601String()
            : null;
        $maxActivityAt = ! empty($agg->max_message_at)
            ? Carbon::parse($agg->max_message_at)->toIso8601String()
            : null;

        return [
            'unread_total' => $unreadTotal,
            'unread_conversations' => $unreadConversations,
            'assigned_unread_total' => $assignedUnreadTotal,
            'latest_conversation_id' => $latest?->id,
            'latest_customer_name' => $latest ? ($latest->customer?->name ?: $latest->phone) : null,
            'latest_preview' => $latest?->last_message_preview,
            'latest_inbound_at' => $maxInboundAt,
            'latest_activity_at' => $maxActivityAt,
            'latest_message_id' => $latestMessageId,
        ];
    }

    public function autoAssignRoundRobin(WhatsAppConversation $conversation, ?string $preferredArea = null): ?User
    {
        $baseQuery = User::query()
            ->where('is_active', true)
            ->where('available_for_crm', true)
            ->orderByRaw('last_assigned_crm_at IS NULL DESC')
            ->orderBy('last_assigned_crm_at')
            ->orderBy('id');

        $candidate = null;
        if ($preferredArea && array_key_exists($preferredArea, User::areaOptions())) {
            $candidate = (clone $baseQuery)->where('area', $preferredArea)->first();
        }

        if (! $candidate) {
            $candidate = $baseQuery->first();
        }

        if (! $candidate) {
            return null;
        }

        $conversation->update([
            'assigned_user_id' => $candidate->id,
            'assigned_area' => $preferredArea ?: $candidate->area,
        ]);

        $candidate->update(['last_assigned_crm_at' => now()]);

        return $candidate;
    }

    public function markAsRead(WhatsAppConversation $conversation): void
    {
        if ((int) $conversation->unread_count > 0) {
            $conversation->update(['unread_count' => 0]);
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getInboxData(User $viewer, array $filters = []): array
    {
        $scope = in_array($filters['scope'] ?? '', ['all', 'mine', 'unassigned'], true)
            ? $filters['scope']
            : 'all';
        $status = (string) ($filters['status'] ?? 'all');
        $area = (string) ($filters['area'] ?? 'all');
        $search = trim((string) ($filters['search'] ?? ''));
        $selectedId = isset($filters['conversation']) ? (int) $filters['conversation'] : null;

        $canViewAll = $viewer->isAdmin();
        $canReassign = $this->canUserReassignConversations($viewer);

        $visibleQuery = WhatsAppConversation::query();
        if (! $canViewAll) {
            $visibleQuery->where(function (Builder $q) use ($viewer) {
                $q->where('assigned_user_id', $viewer->id)
                    ->orWhereNull('assigned_user_id');
            });
        }

        $query = (clone $visibleQuery)
            ->with(['customer', 'assignedUser'])
            ->orderByDesc('last_message_at')
            ->orderByDesc('id');

        if ($scope === 'mine') {
            $query->where('assigned_user_id', $viewer->id);
        } elseif ($scope === 'unassigned') {
            $query->whereNull('assigned_user_id');
        }

        if ($status !== '' && $status !== 'all' && array_key_exists($status, WhatsAppConversation::statusOptions())) {
            $query->where('status', $status);
        }

        if ($area !== '' && $area !== 'all' && array_key_exists($area, User::areaOptions())) {
            $query->where('assigned_area', $area);
        }

        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function (Builder $q) use ($like) {
                $q->where('phone', 'like', $like)
                    ->orWhere('last_message_preview', 'like', $like)
                    ->orWhereHas('customer', fn (Builder $cq) => $cq
                        ->where('name', 'like', $like)
                        ->orWhere('phone', 'like', $like));
            });
        }

        $conversations = $query->limit(60)->get();

        $activeConversation = null;
        if ($selectedId) {
            $activeConversation = (clone $visibleQuery)
                ->with(['customer', 'assignedUser', 'messages.sender'])
                ->find($selectedId);
        } elseif ($conversations->isNotEmpty()) {
            $activeConversation = (clone $visibleQuery)
                ->with(['customer', 'assignedUser', 'messages.sender'])
                ->find($conversations->first()->id);
        }

        $stats = [
            'total' => (clone $visibleQuery)->count(),
            'open' => (clone $visibleQuery)->where('status', WhatsAppConversation::STATUS_OPEN)->count(),
            'pending' => (clone $visibleQuery)->where('status', WhatsAppConversation::STATUS_PENDING)->count(),
            'resolved' => (clone $visibleQuery)->where('status', WhatsAppConversation::STATUS_RESOLVED)->count(),
            'mine' => (clone $visibleQuery)->where('assigned_user_id', $viewer->id)->count(),
            'unassigned' => (clone $visibleQuery)->whereNull('assigned_user_id')->count(),
            'unread_total' => (int) (clone $visibleQuery)->sum('unread_count'),
        ];

        $agents = $canReassign
            ? User::query()
                ->where('is_active', true)
                ->where('available_for_crm', true)
                ->orderBy('name')
                ->get()
                ->map(fn (User $agent) => [
                    'id' => $agent->id,
                    'name' => $agent->name,
                    'role' => $agent->role ?? User::ROLE_ADMIN,
                    'role_label' => $agent->roleLabel(),
                    'area' => $agent->area ?? User::AREA_ADMIN,
                    'area_label' => $agent->areaLabel(),
                    'available_for_crm' => (bool) $agent->available_for_crm,
                ])
                ->values()
                ->all()
            : [];

        $recentOrders = [];
        if ($activeConversation?->customer) {
            $customer = $activeConversation->customer;
            $webRecent = $customer->orders()
                ->limit(4)
                ->get()
                ->map(fn (Order $o) => [
                    'channel' => 'Web',
                    'reference' => $o->order_number,
                    'status' => $o->order_status,
                    'status_label' => $o->orderStatusLabel(),
                    'formatted_total' => $this->priceService->format((float) $o->total),
                    'date_formatted' => $this->formatMexicoTime($o->created_at),
                    'url' => route('admin.orders.show', $o->id),
                ]);

            $mlRecent = $customer->mercadolibreOrders()
                ->limit(4)
                ->get()
                ->map(fn (MercadoLibreOrder $ml) => [
                    'channel' => 'ML',
                    'reference' => '#'.$ml->external_order_id,
                    'status' => (string) $ml->status,
                    'status_label' => $ml->statusLabel(),
                    'formatted_total' => $this->priceService->format((float) $ml->total_amount),
                    'date_formatted' => $this->formatMexicoTime($ml->date_closed ?? $ml->date_created),
                    'url' => null,
                ]);

            $recentOrders = $webRecent->concat($mlRecent)->values()->all();
        }

        $waConfig = $this->settings->getWhatsAppConfig();
        $hoursConfig = $this->settings->getWhatsAppBusinessHoursConfig();

        return [
            'conversations' => $conversations->map(fn (WhatsAppConversation $conv) => $this->serializeConversationSummary($conv))->values()->all(),
            'activeConversation' => $activeConversation ? $this->serializeConversationDetail($activeConversation, $recentOrders) : null,
            'stats' => $stats,
            'agents' => $agents,
            'areas' => User::areaOptions(),
            'statuses' => WhatsAppConversation::statusOptions(),
            'templates' => $this->getAvailableTemplates(),
            'whatsappStatus' => [
                'mode' => $waConfig['mode'],
                'is_simulated' => $waConfig['is_simulated'],
                'has_credentials' => $waConfig['has_credentials'],
                'within_business_hours' => $this->settings->isWithinWhatsAppBusinessHours(),
                'after_hours_enabled' => $hoursConfig['enabled'],
            ],
            'crmPermissions' => [
                'can_reassign' => $canReassign,
                'can_simulate_inbound' => $viewer->isAdmin() && (bool) $waConfig['is_simulated'],
                'can_view_all' => $canViewAll,
            ],
            'filters' => [
                'scope' => $scope,
                'status' => $status,
                'area' => $area,
                'search' => $search,
                'conversation' => $activeConversation?->id,
            ],
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    public function getAvailableTemplates(): array
    {
        return [
            [
                'name' => 'hello_world',
                'label' => 'hello_world (plantilla prueba Meta)',
                'language' => 'en_US',
                'body' => 'Welcome and congratulations!! This message demonstrates your ability to send a WhatsApp message notification from the Cloud API, hosted by Meta.',
            ],
            [
                'name' => 'quote_ready',
                'label' => 'Cotización lista (plantilla)',
                'language' => 'es_MX',
                'body' => 'Hola, en JC Autopartes ya tenemos lista la cotización de tu refacción. ¿Deseas que te compartamos fotos y tiempo de entrega?',
            ],
            [
                'name' => 'order_update',
                'label' => 'Seguimiento de pedido (plantilla)',
                'language' => 'es_MX',
                'body' => 'Hola, te contactamos de JC Autopartes para darte seguimiento sobre el estatus y envío de tu pedido.',
            ],
            [
                'name' => 'follow_up',
                'label' => 'Seguimiento general 24h+ (plantilla)',
                'language' => 'es_MX',
                'body' => 'Hola de nuevo, en JC Autopartes seguimos a tus órdenes por si aún necesitas apoyo con la pieza para tu vehículo.',
            ],
        ];
    }

    private function resolveTemplateLanguage(string $templateName): string
    {
        foreach ($this->getAvailableTemplates() as $template) {
            if (($template['name'] ?? '') === $templateName) {
                return (string) ($template['language'] ?? 'es_MX');
            }
        }

        return 'es_MX';
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeConversationSummary(WhatsAppConversation $conv): array
    {
        return [
            'id' => $conv->id,
            'customer_id' => $conv->customer_id,
            'customer_name' => $conv->customer?->name ?? 'Cliente WhatsApp',
            'phone' => $conv->phone,
            'display_phone' => $conv->customer?->phone ?: $conv->phone,
            'status' => $conv->status,
            'status_label' => WhatsAppConversation::statusOptions()[$conv->status] ?? $conv->status,
            'assigned_user_id' => $conv->assigned_user_id,
            'assigned_user_name' => $conv->assignedUser?->name,
            'assigned_area' => $conv->assigned_area,
            'assigned_area_label' => $conv->assigned_area ? (User::areaOptions()[$conv->assigned_area] ?? $conv->assigned_area) : 'Sin área',
            'last_message_preview' => $conv->last_message_preview ?? 'Conversación iniciada',
            'last_message_at_formatted' => $this->formatMexicoTime($conv->last_message_at ?? $conv->created_at, 'd/m H:i'),
            'unread_count' => (int) $conv->unread_count,
            'within_24h_window' => $conv->isWithin24HourWindow(),
            'is_simulated' => (bool) $conv->is_simulated,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $recentOrders
     * @return array<string, mixed>
     */
    private function serializeConversationDetail(WhatsAppConversation $conv, array $recentOrders): array
    {
        return [
            ...$this->serializeConversationSummary($conv),
            'last_inbound_at_formatted' => $this->formatMexicoTime($conv->last_inbound_at),
            'customer' => $conv->customer ? [
                'id' => $conv->customer->id,
                'name' => $conv->customer->name,
                'phone' => $conv->customer->phone ?: $conv->phone,
                'email' => $conv->customer->email ?? '',
                'city' => $conv->customer->city ?? '',
                'state' => $conv->customer->state ?? '',
                'source' => $conv->customer->source,
                'whatsapp_url' => $conv->customer->whatsapp_url,
                'notes' => $conv->customer->notes ?? '',
            ] : null,
            'recent_orders' => $recentOrders,
            'messages' => $conv->messages->map(fn (WhatsAppMessage $msg) => [
                'id' => $msg->id,
                'direction' => $msg->direction,
                'message_type' => $msg->message_type,
                'body' => $msg->body,
                'template_name' => $msg->template_name,
                'status' => $msg->status,
                'status_label' => $this->messageStatusLabel($msg->status),
                'is_auto_reply' => (bool) ($msg->payload['auto_reply'] ?? false),
                'error_detail' => $msg->payload['error'] ?? null,
                'sender_name' => $msg->sender?->name,
                'sent_at_formatted' => $this->formatMexicoTime($msg->sent_at ?? $msg->created_at),
            ])->values()->all(),
        ];
    }

    private function formatMexicoTime(mixed $value, string $format = 'd/m/Y H:i'): ?string
    {
        if (! $value) {
            return null;
        }

        $carbon = $value instanceof \DateTimeInterface
            ? Carbon::instance($value)
            : Carbon::parse((string) $value);

        return $carbon->copy()->timezone('America/Mexico_City')->format($format);
    }

    private function messageStatusLabel(?string $status): string
    {
        return match ($status) {
            WhatsAppMessage::STATUS_SIMULATED => 'Simulado',
            WhatsAppMessage::STATUS_SENT => 'Enviado',
            WhatsAppMessage::STATUS_DELIVERED => 'Entregado',
            WhatsAppMessage::STATUS_READ => 'Leído',
            WhatsAppMessage::STATUS_FAILED => 'Fallido',
            WhatsAppMessage::STATUS_QUEUED => 'En cola',
            default => (string) $status,
        };
    }
}
