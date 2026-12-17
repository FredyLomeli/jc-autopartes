<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notificación de Reembolso — JC Autopartes</title>
    <style>
        body { margin: 0; padding: 0; background-color: #f3f4f6; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #1f2937; -webkit-font-smoothing: antialiased; }
        .wrapper { width: 100%; table-layout: fixed; background-color: #f3f4f6; padding: 24px 0; }
        .main-card { background-color: #ffffff; margin: 0 auto; max-width: 600px; border-radius: 8px; border: 1px solid #e5e7eb; overflow: hidden; }
        .header { background-color: #111827; padding: 24px; text-align: center; }
        .header h1 { margin: 0; font-size: 20px; font-weight: 800; color: #ffffff; letter-spacing: 0.5px; text-transform: uppercase; }
        .header p { margin: 4px 0 0 0; font-size: 11px; color: #9ca3af; text-transform: uppercase; letter-spacing: 1px; }
        .content { padding: 32px 24px; }
        .badge-refund { display: inline-block; background-color: #ede9fe; color: #5b21b6; font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: 1px; padding: 4px 12px; border-radius: 9999px; }
        .order-number { font-size: 24px; font-weight: 800; color: #D9381E; margin: 8px 0; font-family: monospace; }
        .info-box { background-color: #f9fafb; border: 1px solid #e5e7eb; border-radius: 6px; padding: 16px; margin: 20px 0; font-size: 13px; line-height: 1.6; }
        .footer { background-color: #f9fafb; padding: 24px; border-top: 1px solid #e5e7eb; font-size: 11px; color: #6b7280; line-height: 1.5; text-align: center; }
    </style>
</head>
<body>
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
                        <span class="badge-refund">
                            {{ $refund->is_partial ? 'Reembolso Parcial Procesado' : 'Reembolso Total Procesado' }}
                        </span>
                        <h2 style="font-size: 20px; font-weight: 800; color: #111827; margin: 12px 0 6px 0;">
                            Hola, {{ $order->customer_name }}
                        </h2>
                        <p style="font-size: 13px; color: #4b5563; margin: 0;">
                            Te confirmamos que hemos emitido un {{ $refund->is_partial ? 'reembolso parcial' : 'reembolso total' }} por tu pedido:
                        </p>
                        <div class="order-number">{{ $order->order_number }}</div>
                        <div style="font-size: 22px; font-weight: 800; color: #059669; margin-top: 6px;">
                            ${{ number_format($refund->amount, 2) }} MXN
                        </div>
                    </div>

                    <div class="info-box">
                        <div><strong>Método de devolución:</strong> {{ $order->isCashOnPickup() ? 'Efectivo directo en sucursal (Tepatitlán)' : 'Mercado Pago (al mismo medio de pago utilizado)' }}</div>
                        @if($refund->gateway_refund_id)
                            <div><strong>Referencia de reembolso:</strong> <span style="font-family: monospace;">{{ $refund->gateway_refund_id }}</span></div>
                        @endif
                        <div><strong>Motivo registrado:</strong> {{ $refund->reason }}</div>
                        <div><strong>Fecha de emisión:</strong> {{ ($refund->created_at ?? now())->format('d/m/Y H:i') }} hrs</div>
                    </div>

                    @if(! $order->isCashOnPickup())
                        <p style="font-size: 12px; color: #4b5563; line-height: 1.6;">
                            El tiempo en que se refleja el abono depende de tu banco o emisor de tarjeta (generalmente de forma inmediata en cuenta Mercado Pago y de 3 a 15 días hábiles en tarjetas de crédito o débito).
                        </p>
                    @endif

                    <p style="font-size: 12px; color: #6b7280; margin-top: 20px;">
                        Si tienes alguna duda sobre tu devolución, contáctanos por WhatsApp al <strong>{{ $business['whatsapp_display'] ?? '378 145 5737' }}</strong> indicando tu folio <strong>{{ $order->order_number }}</strong>.
                    </p>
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
