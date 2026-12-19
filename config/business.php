<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Datos Oficiales de Marca — JC Autopartes
    |--------------------------------------------------------------------------
    | Fuente: docs/brief_diseno.md
    */

    'name' => 'JC Autopartes',
    'tagline' => 'Refacciones y Autopartes Originales Usadas con Garantía Escrita',
    'address' => 'Bertha Padilla Gutierrez #2020, Col. Los Adobes, C.P. 47656, Tepatitlán de Morelos, Jalisco',
    'city' => 'Tepatitlán de Morelos, Jalisco',
    'postal_code' => '47656',

    'whatsapp_display' => '378 145 5737',
    'whatsapp_number' => '523781455737',
    'phone_display' => '378 688 2205',
    'phone_link' => '+523786882205',
    'email' => 'jcautopartes.mx@gmail.com',

    'hours' => [
        'weekdays' => 'Lunes a Viernes: 8:30 am - 5:30 pm',
        'saturday' => 'Sábados: 8:30 am - 1:30 pm',
        'sunday' => 'Domingos: Cerrado',
    ],

    'warranties' => [
        [
            'days' => 30,
            'title' => 'Motores y Transmisiones',
            'description' => 'Garantía funcional escrita de 30 días naturales en motores 3/4, motores completos y cajas de transmisión.',
        ],
        [
            'days' => 15,
            'title' => 'Partes Internas de Motor',
            'description' => '15 días naturales de respaldo en cabezas de motor, cigüeñales, árboles de levas y componentes internos.',
        ],
        [
            'days' => 7,
            'title' => 'Eléctrico, Mecánica y Carrocería',
            'description' => '7 días naturales en alternadores, marchas, suspensión, colisión, puertas, cofres, faros y calaveras.',
        ],
    ],
];
