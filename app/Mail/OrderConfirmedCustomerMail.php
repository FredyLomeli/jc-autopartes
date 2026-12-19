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

class OrderConfirmedCustomerMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Order $order
    ) {}

    public function envelope(): Envelope
    {
        $business = app(CompanySettingService::class)->getBusinessProfile();
        $businessName = (string) ($business['name'] ?? 'JC Autopartes');
        $businessEmail = (string) ($business['email'] ?? 'jcautopartes.mx@gmail.com');
        $subject = ($this->order->isCashOnPickup() && ! $this->order->isPaid())
            ? "¡Pedido Apartado! Pago en efectivo al recoger — Orden {$this->order->order_number} en {$businessName}"
            : "¡Pago Confirmado! Tu orden {$this->order->order_number} en {$businessName}";

        return new Envelope(
            subject: $subject,
            replyTo: $businessEmail !== '' ? [new Address($businessEmail, $businessName)] : []
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.orders.customer_confirmed',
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
