<?php

namespace App\Mail;

use App\Models\Order;
use App\Models\OrderRefund;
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
        $businessName = (string) config('business.name', 'JC Autopartes');
        $kind = $this->refund->is_partial ? 'Reembolso Parcial' : 'Reembolso Procesado';

        return new Envelope(
            subject: "{$kind} — Orden {$this->order->order_number} en {$businessName}",
            replyTo: [
                new Address((string) config('business.email', 'jcautopartes.mx@gmail.com'), $businessName),
            ]
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.orders.customer_refunded',
            with: [
                'order' => $this->order,
                'refund' => $this->refund,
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
