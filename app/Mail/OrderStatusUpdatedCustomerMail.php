<?php

namespace App\Mail;

use App\Models\Order;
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
        $businessName = (string) config('business.name', 'JC Autopartes');

        $subject = match ($this->order->order_status) {
            Order::STATUS_PREPARING => "Tu pedido {$this->order->order_number} ya se está alistando en {$businessName}",
            Order::STATUS_READY_FOR_PICKUP => "¡Listo para recoger! Tu orden {$this->order->order_number} te espera en {$businessName}",
            Order::STATUS_SHIPPED => "¡Pedido enviado! Tu orden {$this->order->order_number} ya está en paquetería",
            Order::STATUS_DELIVERED => "Pedido {$this->order->order_number} entregado — Gracias por tu compra en {$businessName}",
            Order::STATUS_CANCELLED => "Aviso de cancelación — Pedido {$this->order->order_number} en {$businessName}",
            default => "Actualización de tu pedido {$this->order->order_number} en {$businessName}",
        };

        return new Envelope(
            subject: $subject,
            replyTo: [
                new Address((string) config('business.email', 'jcautopartes.mx@gmail.com'), $businessName),
            ]
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.orders.customer_status_updated',
            with: [
                'order' => $this->order,
                'business' => config('business'),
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
