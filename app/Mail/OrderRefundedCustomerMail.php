<?php

namespace App\Mail;

use App\Models\Order;
use App\Models\OrderRefund;
use App\Services\CompanySettingService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OrderRefundedCustomerMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Order $order,
        public readonly OrderRefund $refund,
    ) {}

    public function envelope(): Envelope
    {
        $business = app(CompanySettingService::class)->getBusinessProfile();
        $businessName = (string) ($business['name'] ?? 'JC Autopartes');
        $businessEmail = (string) ($business['email'] ?? 'jcautopartes.mx@gmail.com');
        $kind = $this->refund->is_partial ? 'Reembolso Parcial' : 'Reembolso Procesado';

        return new Envelope(
            subject: "{$kind} — Orden {$this->order->order_number} en {$businessName}",
            replyTo: $businessEmail !== '' ? [new Address($businessEmail, $businessName)] : []
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.orders.customer_refunded',
            with: [
                'order' => $this->order,
                'refund' => $this->refund,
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
