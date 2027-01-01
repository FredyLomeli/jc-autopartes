<?php

namespace App\Contracts;

/**
 * Contrato para envío de notificaciones Web Push (VAPID).
 */
interface WebPushChannel
{
    /**
     * Indica si el canal cuenta con las llaves VAPID requeridas para enviar notificaciones.
     */
    public function isConfigured(): bool;

    /**
     * Devuelve únicamente la llave pública VAPID (segura para compartir con el navegador).
     */
    public function getPublicKey(): string;

    /**
     * Envía una notificación push a una suscripción concreta del navegador.
     *
     * @param  array{endpoint: string, public_key: string, auth_token: string, content_encoding?: string}  $subscription
     * @param  array<string, mixed>  $payload
     * @return array{ok: bool, expired: bool, status_code: ?int, reason: ?string}
     */
    public function sendNotification(array $subscription, array $payload): array;
}
