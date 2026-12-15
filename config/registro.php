<?php

// Importador nocturno del registro público de prestadores de servicios turísticos (Chile) hacia alojarse.cl.
// Corre en Hostinger: lee las fichas, optimiza las fotos que el propio negocio publicó al inscribirse y
// envía todo a alojarse por un endpoint protegido. Ver App\Console\Commands\ImportarRegistro.
return [
    'base' => 'https://serviciosturisticos.sernatur.cl',

    // tipo_servicio del registro → se importan todos menos transporte aéreo (6) y ferroviario (8)
    'tipos' => [
        '1' => 'Alojamiento turístico', '2' => 'Restaurantes y similares', '18' => 'Tour operador',
        '13' => 'Turismo aventura', '16' => 'Guías de turismo', '3' => 'Agencia de viajes',
        '5' => 'Transporte marítimo', '10' => 'Arriendo de vehículos', '12' => 'Servicios culturales',
        '14' => 'Servicios de esparcimiento', '15' => 'Producción artesanal', '17' => 'Servicios deportivos',
        '19' => 'Transporte terrestre', '22' => 'Souvenirs',
    ],
    'excluidos' => ['6', '8'],

    // Planilla descargable del registro (portal de servicios turísticos → Recursos). Se sube al servidor con este nombre y el
    // importador la carga sola cuando cambia el archivo (2026-12-14). Nombres de «Tipo de Servicio» → código tipo_servicio.
    'planilla' => [
        'archivo' => env('REGISTRO_PLANILLA', storage_path('app/private/registro-planilla.xlsx')),
        'hoja' => 'Registro Público Descargable',
        'tipos' => [
            'alojamiento turistico' => '1', 'restaurantes y similares' => '2', 'tour operador' => '18', 'turismo aventura' => '13',
            'guias de turismo' => '16', 'agencia de viajes' => '3', 'transporte de pasajeros por via maritima' => '5',
            'arriendo de vehiculos' => '10', 'servicios culturales' => '12', 'servicios de esparcimiento' => '14',
            'servicios de produccion artesanal' => '15', 'servicios deportivos' => '17', 'transporte de pasajeros via terrestre' => '19',
            'servicios de souvenir' => '22', 'transporte de pasajeros por via aerea' => '6', 'transporte de pasajeros por ferrocarril' => '8',
        ],
        // Orden de envío: primero lo que más buscan los viajeros; guías (lista privada) al final
        'orden' => ['1', '2', '18', '13', '3', '14', '12', '17', '10', '5', '19', '15', '22', '16'],
    ],

    // Lectura del sitio web del registro (listado y fichas, con fotos). 2026-12-14, decisión del dueño: APAGADA; la fuente es
    // la planilla descargable y los avisos sin fotos usan las ilustraciones propias. REGISTRO_LEER_WEB=true la vuelve a encender.
    'web' => (bool) env('REGISTRO_LEER_WEB', false),

    'agente' => 'AlojarseImportador/1.0 (+https://alojarse.cl)',
    'pausa_ms' => (int) env('REGISTRO_PAUSA_MS', 1500),      // entre peticiones al registro (ser amables)
    'fichas_por_noche' => (int) env('REGISTRO_FICHAS_POR_NOCHE', 1500),
    'paginas_por_noche' => (int) env('REGISTRO_PAGINAS_POR_NOCHE', 400),
    'minutos_max' => (int) env('REGISTRO_MINUTOS_MAX', 240),
    // Tandas programadas: Hostinger corta procesos largos, así que de noche corren tandas cortas
    // cada 10 minutos (01:00–06:50, 36 tandas). Cada una lista pocas páginas y lee pocas fichas.
    'tanda' => [
        'paginas' => (int) env('REGISTRO_TANDA_PAGINAS', 12),
        'fichas' => (int) env('REGISTRO_TANDA_FICHAS', 40),
        'minutos' => (int) env('REGISTRO_TANDA_MINUTOS', 8),
    ],
    'relistar_dias' => 7,     // cada cuánto se recorre de nuevo el listado de un tipo
    'revisar_dias' => 30,     // cada cuánto se vuelve a leer una ficha ya enviada

    'fotos' => [
        // Cada foto subida gasta créditos de integración de Base44. Apagado por defecto (nov. 2026: quedaban
        // pocos créditos del mes). Con false los avisos se envían sin fotos (no se borran las que ya tienen)
        // y después se vuelven a poner en cola con: php artisan registro:importar --reencolar-fotos
        'subir' => (bool) env('REGISTRO_SUBIR_FOTOS', false),
        // Dónde quedan las fotos (2026-12-06): 'hostinger' = en este mismo servidor (sin créditos de Base44; ver
        // App\Registro\AlmacenFotos) o 'alojarse' = subidas a Base44 (gasta ~1 crédito por foto).
        'destino' => env('REGISTRO_FOTOS_DESTINO', 'hostinger'),
        'dir' => env('REGISTRO_FOTOS_DIR', storage_path('app/public/registro')),
        'url' => env('REGISTRO_FOTOS_URL', rtrim((string) env('APP_URL', ''), '/') . '/storage/registro'),
        'max' => (int) env('REGISTRO_FOTOS_MAX', 6), // 2026-12-06: antes 10; menos espacio en Hostinger (las primeras suelen ser las mejores)
        'lado_max' => 1280,
        'lado_min' => 240,        // más chica que esto no sirve (íconos, logos)
        'calidad' => 74,
        'peso_max' => 350 * 1024, // si pesa más, se vuelve a comprimir
        'parecidas' => 5,         // distancia máxima entre huellas para considerarlas la misma foto
        'generica_usos' => 3,     // la misma imagen en 3 fichas distintas = imagen genérica, se descarta
    ],

    'geocodificar' => env('REGISTRO_GEOCODIFICAR', true),
    'nominatim' => 'https://nominatim.openstreetmap.org/search',

    'alojarse' => [
        'url' => env('ALOJARSE_IMPORTAR_URL', 'https://alojarse.cl/functions/importarRegistro'),
        'secreto' => env('ALOJARSE_CRON_SECRET'),
        'lote' => (int) env('REGISTRO_LOTE', 8),                 // alojarse.cl (Base44) limita las lecturas: lotes chicos y espaciados
        'pausa_lote_s' => (int) env('REGISTRO_PAUSA_LOTE_S', 20), // entre un lote y el siguiente
        'espera_max_s' => 70,                                     // tope de espera cuando Base44 pide "Retry after"
    ],
];
