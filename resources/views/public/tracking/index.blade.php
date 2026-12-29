@extends('layouts.public')

@section('title', 'Rastrea tu Pedido — JC Autopartes')

@section('content')
@php
    $waNumber = preg_replace('/\D+/', '', (string) ($business['whatsapp_number'] ?? '523781455737'));
    $steps = [
        1 => 'Documentado',
        2 => 'Recolectado',
        3 => 'En tránsito',
        4 => 'En reparto',
        5 => 'Entregado',
    ];
@endphp

<section class="bg-surface py-10 sm:py-14">
    <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
        <div class="text-center space-y-2">
            <span class="inline-block px-3 py-1 rounded-full bg-primary/10 text-primary text-[11px] font-black uppercase tracking-wider">
                Seguimiento de Envío
            </span>
            <h1 class="text-2xl sm:text-3xl font-black text-dark tracking-tight">
                Rastrea tu Pedido
            </h1>
            <p class="text-sm text-gray-600 max-w-xl mx-auto">
                Consulta el estatus actualizado de tus refacciones con tu folio comercial y tu correo electrónico o los últimos 4 dígitos de tu teléfono.
            </p>
        </div>

        <!-- Formulario de consulta -->
        <div class="bg-white rounded-card border border-border shadow-sm p-5 sm:p-6">
            @if ($errors->any())
                <div class="mb-4 rounded-base bg-red-50 border border-red-200 px-4 py-3 text-xs text-red-800 font-semibold space-y-1">
                    @foreach ($errors->all() as $error)
                        <p>{{ $error }}</p>
                    @endforeach
                </div>
            @endif

            <form action="{{ route('public.tracking.lookup') }}" method="POST" class="grid grid-cols-1 sm:grid-cols-12 gap-3 sm:gap-4 items-end">
                @csrf
                <div class="sm:col-span-5">
                    <label for="order_number" class="block text-xs font-extrabold uppercase text-gray-700 mb-1">
                        Número de Folio
                    </label>
                    <input
                        id="order_number"
                        name="order_number"
                        type="text"
                        value="{{ old('order_number', $prefillOrderNumber ?? '') }}"
                        placeholder="Ej. JC-2026-00012"
                        required
                        class="w-full rounded-base border border-gray-300 bg-surface px-3.5 py-2.5 text-sm font-mono uppercase text-dark focus:border-primary focus:bg-white focus:ring-primary"
                    >
                </div>

                <div class="sm:col-span-5">
                    <label for="verification" class="block text-xs font-extrabold uppercase text-gray-700 mb-1">
                        Correo o últimos 4 dígitos del teléfono
                    </label>
                    <input
                        id="verification"
                        name="verification"
                        type="text"
                        value="{{ old('verification') }}"
                        placeholder="correo@ejemplo.com o 5737"
                        required
                        class="w-full rounded-base border border-gray-300 bg-surface px-3.5 py-2.5 text-sm text-dark focus:border-primary focus:bg-white focus:ring-primary"
                    >
                </div>

                <div class="sm:col-span-2">
                    <button
                        type="submit"
                        class="w-full bg-primary hover:bg-primary-hover text-white font-black uppercase text-xs tracking-wider py-3 px-4 rounded-base transition shadow-sm"
                    >
                        Buscar
                    </button>
                </div>
            </form>
        </div>

        @if ($trackingOrder)
            @php
                $isShipping = ($trackingOrder['delivery_method'] ?? '') === 'shipping';
                $summary = $trackingOrder['tracking']['summary'] ?? [];
                $events = $trackingOrder['tracking']['events'] ?? [];
                $progressStep = (int) ($summary['progress_step'] ?? 0);
                if (! empty($summary['is_delivered']) || ($trackingOrder['order_status'] ?? '') === 'delivered') {
                    $progressStep = 5;
                } elseif ($progressStep === 0 && ($trackingOrder['order_status'] ?? '') === 'shipped') {
                    $progressStep = 1;
                }
                $waText = 'Hola JC Autopartes, tengo una consulta sobre mi pedido ' . ($trackingOrder['order_number'] ?? '') . '.';
            @endphp

            <div class="bg-white rounded-card border border-border shadow-sm p-5 sm:p-6 space-y-6">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-border pb-4">
                    <div>
                        <span class="block text-[11px] font-bold uppercase text-gray-500">Folio de Compra</span>
                        <strong class="font-mono text-xl sm:text-2xl font-black text-primary">
                            {{ $trackingOrder['order_number'] }}
                        </strong>
                        @if (! empty($trackingOrder['created_at_formatted']))
                            <span class="block text-xs text-gray-500 mt-0.5">
                                Registrado el {{ $trackingOrder['created_at_formatted'] }}
                            </span>
                        @endif
                    </div>

                    <div class="sm:text-right space-y-1">
                        <span class="inline-block px-3 py-1 rounded-full text-xs font-extrabold border {{ ($trackingOrder['order_status'] ?? '') === 'delivered' || ! empty($summary['is_delivered']) ? 'bg-emerald-100 text-emerald-800 border-emerald-200' : (($trackingOrder['order_status'] ?? '') === 'cancelled' ? 'bg-red-100 text-red-800 border-red-200' : 'bg-indigo-100 text-indigo-800 border-indigo-200') }}">
                            {{ $trackingOrder['order_status_label'] }}
                        </span>
                        @if (! empty($trackingOrder['destination_summary']))
                            <span class="block text-xs text-gray-600">
                                Destino: <strong>{{ $trackingOrder['destination_summary'] }}</strong>
                            </span>
                        @endif
                    </div>
                </div>

                @if (! $isShipping)
                    <!-- Pedido para recolección en mostrador -->
                    <div class="rounded-base bg-emerald-50 border border-emerald-200 p-4 text-sm text-emerald-950 space-y-1.5">
                        <strong class="block font-extrabold">Modalidad: Recolección en Matriz (Mostrador)</strong>
                        <p class="text-xs sm:text-sm">
                            Estado actual: <strong>{{ $trackingOrder['order_status_label'] }}</strong>.
                            @if (($trackingOrder['order_status'] ?? '') === 'ready_for_pickup')
                                Tu pedido ya está listo para entregarse en mostrador.
                            @endif
                        </p>
                        @if (! empty($business['address']))
                            <p class="text-xs text-emerald-900"><strong>Dirección:</strong> {{ $business['address'] }}</p>
                        @endif
                    </div>
                @else
                    <!-- Guía y fecha estimada -->
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 bg-surface rounded-base border border-border p-4 text-xs">
                        <div>
                            <span class="block text-[10px] font-bold uppercase text-gray-500">Paquetería</span>
                            <strong class="text-dark text-sm">{{ $trackingOrder['tracking_carrier'] ?: 'Por asignar' }}</strong>
                        </div>
                        <div>
                            <span class="block text-[10px] font-bold uppercase text-gray-500">Número de Guía</span>
                            <strong class="font-mono text-dark text-sm">{{ $trackingOrder['tracking_number'] ?: 'En preparación' }}</strong>
                        </div>
                        <div>
                            <span class="block text-[10px] font-bold uppercase text-gray-500">Entrega Estimada</span>
                            <strong class="text-dark text-sm">{{ ! empty($summary['promise_date']) ? $summary['promise_date'] : 'Por confirmar' }}</strong>
                        </div>
                    </div>

                    <!-- Barra de progreso de 5 pasos -->
                    @if (($trackingOrder['order_status'] ?? '') !== 'cancelled')
                        <div class="space-y-2">
                            <div class="grid grid-cols-5 gap-1.5 sm:gap-2">
                                @foreach ($steps as $num => $stepLabel)
                                    @php $done = $progressStep >= $num; @endphp
                                    <div class="text-center space-y-1.5">
                                        <div class="h-2 rounded-full {{ $done ? 'bg-primary' : 'bg-gray-200' }}"></div>
                                        <div class="text-[10px] sm:text-xs font-extrabold leading-tight {{ $done ? 'text-dark' : 'text-gray-400' }}">
                                            {{ $stepLabel }}
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    @if (! empty($summary['latest_label']))
                        <div class="rounded-base border p-3.5 text-xs {{ ($summary['latest_category'] ?? '') === 'exception' ? 'bg-rose-50 border-rose-200 text-rose-900' : (! empty($summary['is_delivered']) ? 'bg-emerald-50 border-emerald-200 text-emerald-900' : 'bg-sky-50 border-sky-200 text-sky-900') }}">
                            <span class="block text-[10px] font-bold uppercase opacity-80">Último movimiento</span>
                            <strong class="text-sm block mt-0.5">{{ $summary['latest_label'] }}</strong>
                            @if (! empty($summary['checked_at_formatted']))
                                <span class="block text-[11px] opacity-80 mt-1">Última consulta: {{ $summary['checked_at_formatted'] }}</span>
                            @endif
                        </div>
                    @endif

                    <!-- Línea de tiempo de eventos -->
                    @if (! empty($events))
                        <div class="space-y-3">
                            <h2 class="text-xs font-black uppercase tracking-wider text-gray-600">
                                Historial de Movimientos
                            </h2>
                            <ol class="relative border-l-2 border-gray-200 ml-2.5 space-y-4">
                                @foreach ($events as $event)
                                    @php
                                        $cat = $event['category'] ?? 'normal';
                                        $dotClass = match ($cat) {
                                            'delivered' => 'bg-emerald-500 border-emerald-200',
                                            'exception' => 'bg-rose-500 border-rose-200',
                                            'cancelled' => 'bg-gray-500 border-gray-200',
                                            default => 'bg-primary border-red-200',
                                        };
                                    @endphp
                                    <li class="pl-5 relative">
                                        <span class="w-3 h-3 rounded-full border-2 {{ $dotClass }} absolute -left-[7px] top-1"></span>
                                        <div class="space-y-0.5">
                                            <div class="flex flex-wrap items-baseline justify-between gap-2">
                                                <strong class="text-sm font-extrabold text-dark">{{ $event['label'] }}</strong>
                                                <span class="text-[11px] text-gray-500 font-mono">
                                                    {{ trim(($event['date'] ?? '') . ' ' . ($event['time'] ?? '')) }}
                                                </span>
                                            </div>
                                            @if (! empty($event['city']) || ! empty($event['branch']))
                                                <div class="text-xs font-semibold text-gray-600">
                                                    {{ $event['city'] ?: $event['branch'] }}
                                                </div>
                                            @endif
                                            @if (! empty($event['description']))
                                                <p class="text-xs text-gray-500">{{ $event['description'] }}</p>
                                            @endif
                                        </div>
                                    </li>
                                @endforeach
                            </ol>
                        </div>
                    @else
                        <div class="rounded-base bg-gray-50 border border-border p-4 text-xs text-gray-600 text-center">
                            @if (! empty($trackingOrder['tracking_number']))
                                Tu guía ya fue registrada con <strong>{{ $trackingOrder['tracking_carrier'] ?: 'paquetería' }}</strong>. Los movimientos aparecerán aquí en cuanto el paquete sea escaneado.
                            @else
                                Estamos preparando y empacando tus refacciones. En cuanto sea recolectado por paquetería podrás ver aquí los movimientos en tiempo real.
                            @endif
                        </div>
                    @endif
                @endif

                <div class="pt-4 border-t border-border text-center">
                    <a
                        href="https://wa.me/{{ $waNumber }}?text={{ urlencode($waText) }}"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="inline-flex items-center justify-center gap-2 bg-whatsapp hover:bg-emerald-600 text-white font-bold text-xs px-5 py-2.5 rounded-base transition shadow-sm"
                    >
                        ¿Necesitas ayuda con tu envío? Escríbenos por WhatsApp
                    </a>
                </div>
            </div>
        @endif
    </div>
</section>
@endsection
