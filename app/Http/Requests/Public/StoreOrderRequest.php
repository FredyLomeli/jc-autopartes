<?php

namespace App\Http\Requests\Public;

use App\Models\Order;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('requires_invoice')) {
            $this->merge([
                'requires_invoice' => $this->boolean('requires_invoice'),
            ]);
        }

        if ($this->filled('billing_rfc')) {
            $this->merge([
                'billing_rfc' => strtoupper(trim((string) $this->input('billing_rfc'))),
            ]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'customer_name' => ['required', 'string', 'min:3', 'max:150'],
            'customer_phone' => ['required', 'string', 'min:10', 'max:20'],
            'customer_email' => ['required', 'email', 'max:150'],
            'delivery_method' => ['required', 'string', 'in:' . Order::DELIVERY_SHIPPING . ',' . Order::DELIVERY_PICKUP],
            'delivery_variant' => ['nullable', 'string', 'in:domicilio,ocurre,pickup'],
            'payment_gateway' => ['nullable', 'string', Rule::in([Order::GATEWAY_MERCADOPAGO, Order::GATEWAY_CASH_ON_PICKUP])],
            'shipping_postal_code' => ['required_if:delivery_method,' . Order::DELIVERY_SHIPPING, 'nullable', 'regex:/^[0-9]{5}$/'],
            'shipping_address' => ['required_if:delivery_method,' . Order::DELIVERY_SHIPPING, 'nullable', 'string', 'max:255'],
            'shipping_neighborhood' => ['required_if:delivery_method,' . Order::DELIVERY_SHIPPING, 'nullable', 'string', 'max:150'],
            'shipping_city' => ['required_if:delivery_method,' . Order::DELIVERY_SHIPPING, 'nullable', 'string', 'max:100'],
            'shipping_state' => ['required_if:delivery_method,' . Order::DELIVERY_SHIPPING, 'nullable', 'string', 'max:100'],
            'shipping_notes' => ['nullable', 'string', 'max:500'],
            'requires_invoice' => ['nullable', 'boolean'],
            'billing_rfc' => ['required_if:requires_invoice,true', 'nullable', 'regex:/^[A-ZÑ&]{3,4}[0-9]{6}[A-Z0-9]{3}$/i'],
            'billing_name' => ['required_if:requires_invoice,true', 'nullable', 'string', 'min:3', 'max:255'],
            'billing_tax_regime' => ['required_if:requires_invoice,true', 'nullable', 'string', Rule::in(array_keys(Order::TAX_REGIMES))],
            'billing_cfdi_use' => ['required_if:requires_invoice,true', 'nullable', 'string', Rule::in(array_keys(Order::CFDI_USES))],
            'billing_postal_code' => ['required_if:requires_invoice,true', 'nullable', 'regex:/^[0-9]{5}$/'],
            'website' => ['nullable', 'string', 'max:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'customer_name.required' => 'Ingresa tu nombre completo para el pedido.',
            'customer_name.min' => 'El nombre debe tener al menos 3 caracteres.',
            'customer_phone.required' => 'Ingresa un teléfono o WhatsApp de contacto a 10 dígitos.',
            'customer_phone.min' => 'El teléfono de contacto debe tener al menos 10 dígitos.',
            'customer_email.required' => 'Ingresa un correo electrónico válido para recibir tu comprobante.',
            'customer_email.email' => 'El correo electrónico no tiene un formato válido.',
            'delivery_method.required' => 'Selecciona si deseas envío a domicilio o recolección en mostrador.',
            'shipping_postal_code.required_if' => 'El Código Postal es obligatorio para envíos a domicilio.',
            'shipping_postal_code.regex' => 'El Código Postal debe constar exactamente de 5 dígitos numéricos.',
            'shipping_address.required_if' => 'La calle y número exterior/interior son obligatorios.',
            'shipping_neighborhood.required_if' => 'La colonia es obligatoria para la entrega.',
            'shipping_city.required_if' => 'La ciudad o municipio es obligatorio.',
            'shipping_state.required_if' => 'El estado de la República es obligatorio.',
            'billing_rfc.required_if' => 'El RFC es obligatorio cuando solicitas factura.',
            'billing_rfc.regex' => 'Ingresa un RFC válido de 12 o 13 caracteres (sin espacios ni guiones).',
            'billing_name.required_if' => 'La Razón Social o Nombre fiscal es obligatoria para facturar.',
            'billing_tax_regime.required_if' => 'Selecciona el Régimen Fiscal para facturar.',
            'billing_cfdi_use.required_if' => 'Selecciona el Uso de CFDI para facturar.',
            'billing_postal_code.required_if' => 'El Código Postal fiscal (5 dígitos) es obligatorio para facturar.',
            'billing_postal_code.regex' => 'El Código Postal fiscal debe tener exactamente 5 dígitos.',
            'payment_gateway.in' => 'El método de pago seleccionado no es válido.',
            'website.max' => 'No se pudo procesar la solicitud.',
        ];
    }

    public function withValidator(\Illuminate\Validation\Validator $validator): void
    {
        $validator->after(function (\Illuminate\Validation\Validator $validator) {
            if (
                $this->input('payment_gateway') === Order::GATEWAY_CASH_ON_PICKUP
                && $this->input('delivery_method') !== Order::DELIVERY_PICKUP
            ) {
                $validator->errors()->add(
                    'payment_gateway',
                    'El pago en efectivo contra entrega solo está disponible al seleccionar Recoger en Tienda.'
                );
            }
        });
    }
}
