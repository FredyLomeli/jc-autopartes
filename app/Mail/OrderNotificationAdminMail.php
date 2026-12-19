<?php

namespace App\Mail;

use App\Models\Order;
use App\Services\CompanySettingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OrderNotificationAdminMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Order $order
    ) {}

    public function envelope(): Envelope
    {
        $subject = ($this->order->isCashOnPickup() && ! $this->order->isPaid())
            ? "🏪 [Pedido Apartado — Cobro en Tienda] Orden {$this->order->order_number} — Apartar refacción"
            : "🚨 [Nueva Venta Web] Orden {$this->order->order_number} — Preparar refacción";

        return new Envelope(
            subject: $subject,
            replyTo: [
                new Address($this->order->customer_email, $this->order->customer_name),
            ]
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.orders.admin_notification',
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
