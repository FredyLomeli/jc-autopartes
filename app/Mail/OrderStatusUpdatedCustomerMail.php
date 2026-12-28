<?php

namespace App\Mail;

use App\Models\Order;
use App\Services\CompanySettingService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OrderStatusUpdatedCustomerMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Order $order,
    ) {}

    public function envelope(): Envelope
    {
        $business = app(CompanySettingService::class)->getBusinessProfile();
        $businessName = (string) ($business['name'] ?? 'JC Autopartes');
        $businessEmail = (string) ($business['email'] ?? 'jcautopartes.mx@gmail.com');

        $subject = match ($this->order->order_status) {
            Order::STATUS_PREPARING => "Tu pedido {$this->order->order_number} ya se está alistando en {$businessName}",
            Order::STATUS_READY_FOR_PICKUP => "¡Listo para recoger! Tu orden {$this->order->order_number} te espera en {$businessName}",
            Order::STATUS_READY_TO_SHIP => "Tu pedido {$this->order->order_number} ya está empacado y listo para embarque en {$businessName}",
            Order::STATUS_SHIPPED => "¡Pedido enviado! Tu orden {$this->order->order_number} ya está en paquetería",
            Order::STATUS_DELIVERED => "Pedido {$this->order->order_number} entregado — Gracias por tu compra en {$businessName}",
            Order::STATUS_CANCELLED => "Aviso de cancelación — Pedido {$this->order->order_number} en {$businessName}",
            default => "Actualización de tu pedido {$this->order->order_number} en {$businessName}",
        };

        return new Envelope(
            subject: $subject,
            replyTo: $businessEmail !== '' ? [new Address($businessEmail, $businessName)] : []
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.orders.customer_status_updated',
            with: [
                'order' => $this->order,
                'business' => app(CompanySettingService::class)->getBusinessProfile(),
            ]
        );
    }

    /**
     * @return array<int, \Illuminate\Mail\Mailables\Attachment>
     */
    public function attachments(): array
    {
        return [];
    }
}
