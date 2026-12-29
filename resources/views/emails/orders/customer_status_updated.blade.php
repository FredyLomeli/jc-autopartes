<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Actualización de Pedido — JC Autopartes</title>
    <style>
        body { margin: 0; padding: 0; background-color: #f3f4f6; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #1f2937; -webkit-font-smoothing: antialiased; }
        .wrapper { width: 100%; table-layout: fixed; background-color: #f3f4f6; padding: 24px 0; }
        .main-card { background-color: #ffffff; margin: 0 auto; max-width: 600px; border-radius: 8px; border: 1px solid #e5e7eb; overflow: hidden; }
        .header { background-color: #111827; padding: 24px; text-align: center; }
        .header h1 { margin: 0; font-size: 20px; font-weight: 800; color: #ffffff; letter-spacing: 0.5px; text-transform: uppercase; }
        .header p { margin: 4px 0 0 0; font-size: 11px; color: #9ca3af; text-transform: uppercase; letter-spacing: 1px; }
        .content { padding: 32px 24px; }
        .badge { display: inline-block; font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: 1px; padding: 4px 12px; border-radius: 9999px; }
        .order-number { font-size: 24px; font-weight: 800; color: #D9381E; margin: 8px 0; font-family: monospace; }
        .info-box { background-color: #f9fafb; border: 1px solid #e5e7eb; border-radius: 6px; padding: 16px; margin: 20px 0; font-size: 13px; line-height: 1.6; }
        .highlight-box { background-color: #eef2ff; border: 1px solid #c7d2fe; border-radius: 6px; padding: 16px; margin: 20px 0; font-size: 13px; line-height: 1.6; }
        .pickup-box { background-color: #ecfdf5; border: 1px solid #a7f3d0; border-radius: 6px; padding: 16px; margin: 20px 0; font-size: 13px; line-height: 1.6; }
        .cancel-box { background-color: #fef2f2; border: 1px solid #fecaca; border-radius: 6px; padding: 16px; margin: 20px 0; font-size: 13px; line-height: 1.6; color: #991b1b; }
        .btn-whatsapp { display: inline-block; background-color: #25D366; color: #ffffff; text-decoration: none; font-size: 13px; font-weight: 700; padding: 12px 24px; border-radius: 6px; text-align: center; }
        .footer { background-color: #f9fafb; padding: 24px; border-top: 1px solid #e5e7eb; font-size: 11px; color: #6b7280; line-height: 1.5; text-align: center; }
    </style>
</head>
<body>
    @php
        $status = $order->order_status;
        $badgeStyle = match ($status) {
            \App\Models\Order::STATUS_READY_FOR_PICKUP => 'background-color: #ccfbf1; color: #115e59;',
            \App\Models\Order::STATUS_READY_TO_SHIP => 'background-color: #e0f2fe; color: #075985;',
            \App\Models\Order::STATUS_SHIPPED => 'background-color: #e0e7ff; color: #3730a3;',
            \App\Models\Order::STATUS_DELIVERED => 'background-color: #d1fae5; color: #065f46;',
            \App\Models\Order::STATUS_CANCELLED => 'background-color: #fee2e2; color: #991b1b;',
            default => 'background-color: #dbeafe; color: #1e40af;',
        };
        $headline = match ($status) {
            \App\Models\Order::STATUS_PREPARING => 'Tu refacción ya se está alistando en almacén',
            \App\Models\Order::STATUS_READY_FOR_PICKUP => '¡Tu pedido está listo para recoger en Matriz!',
            \App\Models\Order::STATUS_READY_TO_SHIP => '¡Tu pedido ya está empacado y listo para embarque!',
            \App\Models\Order::STATUS_SHIPPED => '¡Tu pedido ya fue entregado a paquetería!',
            \App\Models\Order::STATUS_DELIVERED => 'Pedido entregado — ¡Gracias por tu preferencia!',
            \App\Models\Order::STATUS_CANCELLED => 'Tu pedido ha sido cancelado',
            default => 'Actualización en el estado de tu pedido',
        };
        $waText = "Hola JC Autopartes, tengo una consulta sobre mi pedido {$order->order_number}.";
        $waNumber = preg_replace('/\D+/', '', (string) ($business['whatsapp_number'] ?? '523781455737'));
    @endphp
    <div class="wrapper">
        <table role="presentation" class="main-card" align="center" cellpadding="0" cellspacing="0">
            <tr>
                <td class="header">
                    <h1>JC AUTOPARTES</h1>
                    <p>{{ $business['tagline'] ?? 'Refacciones Usadas con Garantía' }}</p>
                </td>
            </tr>
            <tr>
                <td class="content">
                    <div style="text-align: center; margin-bottom: 24px;">
                        <span class="badge" style="{{ $badgeStyle }}">{{ $order->orderStatusLabel() }}</span>
                        <h2 style="font-size: 20px; font-weight: 800; color: #111827; margin: 12px 0 6px 0;">
                            {{ $headline }}
                        </h2>
                        <p style="font-size: 13px; color: #4b5563; margin: 0;">
                            Hola <strong>{{ $order->customer_name }}</strong>, te compartimos el estatus actualizado de tu orden:
                        </p>
                        <div class="order-number">{{ $order->order_number }}</div>
                    </div>

                    @if($status === \App\Models\Order::STATUS_PREPARING)
                        <div class="info-box">
                            Nuestro equipo en Tepatitlán ya se encuentra localizando, revisando y preparando tus piezas para empaque o entrega. Te notificaremos en cuanto cambie al siguiente paso.
                        </div>
                    @elseif($status === \App\Models\Order::STATUS_READY_FOR_PICKUP)
                        <div class="pickup-box">
                            <strong style="display: block; color: #065f46; margin-bottom: 6px;">📍 Tu pedido ya te espera en mostrador</strong>
                            <div><strong>Dirección de Matriz:</strong> {{ $business['address'] }}</div>
                            <div><strong>Horarios:</strong> {{ $business['hours']['weekdays'] }} · {{ $business['hours']['saturday'] }}</div>
                            <div><strong>Requisitos de entrega:</strong> Presenta tu folio <strong>{{ $order->order_number }}</strong> e identificación oficial.</div>
                            @if($order->isCashOnPickup() && ! $order->isPaid())
                                <div style="margin-top: 8px; padding-top: 8px; border-top: 1px solid #a7f3d0; font-weight: 700; color: #065f46;">
                                    Importe a cubrir en efectivo al recoger: ${{ number_format($order->total, 2) }} MXN
                                </div>
                            @endif
                        </div>
                    @elseif($status === \App\Models\Order::STATUS_READY_TO_SHIP)
                        <div class="info-box" style="background-color: #f0f9ff; border-color: #bae6fd; color: #0c4a6e;">
                            <strong style="display: block; color: #075985; margin-bottom: 6px;">📦 Empaque listo para recolección</strong>
                            <div>Tus refacciones ya están empacadas y verificadas en nuestro almacén, en espera de recolección por parte de <strong>Paquetexpress</strong>. En cuanto el paquete sea recolectado te enviaremos tu número de guía para rastreo.</div>
                        </div>
                    @elseif($status === \App\Models\Order::STATUS_SHIPPED)
                        <div class="highlight-box">
                            <strong style="display: block; color: #3730a3; margin-bottom: 6px;">🚚 Información de Envío y Rastreo</strong>
                            <div><strong>Paquetería:</strong> {{ $order->trackingCarrier() ?? 'Paquetería asignada' }}</div>
                            <div><strong>Número de Guía:</strong> <span style="font-family: monospace; font-size: 14px; font-weight: 800; color: #111827;">{{ $order->trackingNumber() ?? 'En confirmación' }}</span></div>
                            @if($order->isShipping())
                                <div style="margin-top: 6px; color: #4b5563;">
                                    <strong>Destino:</strong> {{ $order->shipping_address }}, Col. {{ $order->shipping_neighborhood }}, {{ $order->shipping_city }}, {{ $order->shipping_state }} (C.P. {{ $order->shipping_postal_code }})
                                </div>
                            @endif
                            @if(! empty($order->order_number))
                                <div style="margin-top: 14px; text-align: center;">
                                    <a href="{{ \Illuminate\Support\Facades\URL::signedRoute('public.tracking.index', ['order' => $order->order_number]) }}" style="display: inline-block; background-color: #3730a3; color: #ffffff; text-decoration: none; font-size: 13px; font-weight: 700; padding: 10px 20px; border-radius: 6px;">
                                        Rastrear mi Envío en Línea
                                    </a>
                                </div>
                            @endif
                        </div>
                    @elseif($status === \App\Models\Order::STATUS_DELIVERED)
                        <div class="pickup-box">
                            Confirmamos la entrega exitosa de tus refacciones. Conserva tu número de folio <strong>{{ $order->order_number }}</strong> para cualquier validación de garantía escrita (7 a 30 días según categoría).
                        </div>
                    @elseif($status === \App\Models\Order::STATUS_CANCELLED)
                        <div class="cancel-box">
                            <strong style="display: block; margin-bottom: 4px;">Pedido cancelado</strong>
                            @if($order->cancellationReason())
                                <div><strong>Motivo:</strong> {{ $order->cancellationReason() }}</div>
                            @endif
                            <div style="margin-top: 6px;">Si realizaste un pago previo y tienes dudas sobre tu devolución, contáctanos por WhatsApp indicando tu folio.</div>
                        </div>
                    @endif

                    @if($status !== \App\Models\Order::STATUS_CANCELLED && $order->adminNotes())
                        <div class="info-box">
                            <strong>Nota de almacén:</strong> {{ $order->adminNotes() }}
                        </div>
                    @endif

                    @if($order->relationLoaded('items') && $order->items->isNotEmpty())
                        <div class="info-box" style="margin-top: 16px;">
                            <strong style="display: block; margin-bottom: 6px;">Refacciones en este pedido:</strong>
                            @foreach($order->items as $item)
                                <div>• {{ $item->quantity }}x {{ $item->product_title }} ({{ $item->product_sku }})</div>
                            @endforeach
                        </div>
                    @endif

                    <div style="text-align: center; margin-top: 24px;">
                        <a href="https://wa.me/{{ $waNumber }}?text={{ urlencode($waText) }}" class="btn-whatsapp">
                            Escribir a Atención al Cliente por WhatsApp
                        </a>
                    </div>
                </td>
            </tr>
            <tr>
                <td class="footer">
                    <strong>{{ $business['name'] ?? 'JC Autopartes' }}</strong><br>
                    {{ $business['address'] ?? 'Tepatitlán de Morelos, Jalisco' }}
                </td>
            </tr>
        </table>
    </div>
</body>
</html>
