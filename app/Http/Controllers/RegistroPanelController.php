<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Estado y acciones del importador del registro para el admin de alojarse.cl (2026-12-06: «evitar SSH y terminal»).
 * alojarse.cl (función importadorRegistro de Base44, solo admin) llama aquí con el mismo secreto compartido que usa el
 * importador (x-cron-secret = ALOJARSE_CRON_SECRET). Sin el secreto correcto responde 403.
 * Acciones: estado (por defecto), probar (conexión y fotos), reencolar_fotos, reencolar_limite, reencolar_no_vigentes,
 * baja { numero } (2026-12-15): el negocio pidió salir; la fila queda en estado «baja», sin datos de contacto, y no se
 * vuelve a cargar ni a enviar aunque cambie la planilla.
 */
class RegistroPanelController
{
    public function __invoke(Request $request): JsonResponse
    {
        $secreto = (string) config('registro.alojarse.secreto');
        if ($secreto === '' || ! hash_equals($secreto, (string) $request->header('x-cron-secret'))) {
            return response()->json(['error' => 'No autorizado'], 403);
        }

        $accion = (string) $request->input('accion', 'estado');
        $comandos = ['probar' => '--probar', 'reencolar_fotos' => '--reencolar-fotos', 'reencolar_limite' => '--reencolar-limite', 'reencolar_no_vigentes' => '--reencolar-no-vigentes'];
        if (isset($comandos[$accion])) {
            Artisan::call('registro:importar', [$comandos[$accion] => true]);

            return response()->json(['ok' => true, 'salida' => trim(Artisan::output())]);
        }
        if ($accion === 'baja') {
            return response()->json($this->baja((string) $request->input('numero', '')));
        }
        if ($accion !== 'estado') {
            return response()->json(['error' => 'Acción desconocida'], 400);
        }

        return response()->json($this->estado());
    }

    private function baja(string $numero): array
    {
        $numero = preg_replace('/\D/', '', $numero);
        if ($numero === '') {
            return ['error' => 'Falta el número de registro'];
        }
        $fila = DB::table('registro_planilla')->where('numero', $numero)->first();
        $datos = ['estado' => 'baja', 'telefono' => null, 'email' => null, 'direccion' => null, 'error' => 'Baja pedida por el negocio', 'updated_at' => now()];
        if ($fila) {
            DB::table('registro_planilla')->where('id', $fila->id)->update($datos);
        } else {
            // Aún no está en la planilla cargada: se deja la marca para que no entre cuando se cargue
            DB::table('registro_planilla')->insert($datos + ['numero' => $numero, 'tipo' => '', 'nombre' => '', 'created_at' => now()]);
        }

        return [
            'ok' => true, 'numero' => $numero, 'estaba' => (bool) $fila, 'estado_anterior' => $fila->estado ?? null,
            'nombre' => $fila->nombre ?? '', 'comuna' => $fila->comuna ?? '', 'aviso_id' => $fila->aviso_id ?? null, 'entidad' => $fila->entidad ?? null,
        ];
    }

    private function estado(): array
    {
        $f = config('registro.fotos');
        $porEstado = DB::table('registro_fichas')->select('estado', DB::raw('count(*) as n'))->groupBy('estado')->pluck('n', 'estado');
        $tipos = config('registro.tipos');
        $listados = DB::table('registro_listados')->get()->map(fn ($l) => [
            'tipo' => $l->tipo, 'nombre' => $tipos[$l->tipo] ?? $l->tipo, 'pagina' => (int) $l->siguiente_pagina,
            'total' => $l->total !== null ? (int) $l->total : null, 'completado_at' => $l->completado_at,
        ])->values();

        return [
            'ahora' => now('America/Santiago')->toIso8601String(),
            'config' => [
                'subir_fotos' => (bool) $f['subir'], 'destino' => $f['destino'], 'max_fotos' => (int) $f['max'], 'url_fotos' => $f['url'],
                'horario' => 'cada 10 min de 01:00 a 06:50 (hora de Chile)',
                'tanda' => config('registro.tanda'),
            ],
            'fichas' => [
                'total' => (int) DB::table('registro_fichas')->count(),
                'por_estado' => $porEstado,
                'con_fotos' => (int) DB::table('registro_fichas')->where('fotos', '>', 0)->count(),
                'en_cola' => (int) ($porEstado['pendiente'] ?? 0),
                'ultima_actividad' => DB::table('registro_fichas')->max('updated_at'),
            ],
            'fotos' => [
                'en_hostinger' => (int) DB::table('registro_fotos')->where('url', 'like', rtrim($f['url'], '/') . '/%')->count(),
                'en_base44' => (int) DB::table('registro_fotos')->whereNotNull('url')->where('url', 'not like', rtrim($f['url'], '/') . '/%')->count(),
                'descartadas' => (int) DB::table('registro_fotos')->where('descartada', true)->count(),
            ] + $this->espacio($f['dir']),
            'listados' => $listados,
            // Planilla descargable del registro (2026-12-14): filas por estado y última carga
            'planilla' => [
                'archivo' => is_file((string) config('registro.planilla.archivo')),
                'ultima_carga' => is_file($e = storage_path('app/private/registro-planilla.estado.json')) ? json_decode((string) file_get_contents($e), true) : null,
                'por_estado' => DB::table('registro_planilla')->select('estado', DB::raw('count(*) as n'))->groupBy('estado')->pluck('n', 'estado'),
            ],
            'registro' => $this->ultimasLineas(storage_path('logs/registro.log'), 60),
        ];
    }

    /** Espacio de la carpeta de fotos (se recorre como mucho cada 30 min) y espacio libre del disco. */
    private function espacio(string $dir): array
    {
        $uso = Cache::remember('registro-panel:espacio', 1800, function () use ($dir) {
            $bytes = 0;
            $archivos = 0;
            if (is_dir($dir)) {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $a) {
                    if ($a->isFile() && str_ends_with($a->getFilename(), '.webp')) {
                        $bytes += $a->getSize();
                        $archivos++;
                    }
                }
            }

            return ['bytes' => $bytes, 'archivos' => $archivos, 'medido_at' => now('America/Santiago')->toIso8601String()];
        });
        $libre = @disk_free_space(is_dir($dir) ? $dir : storage_path());

        return ['espacio' => $uso, 'disco_libre_bytes' => $libre === false ? null : (int) $libre];
    }

    private function ultimasLineas(string $ruta, int $n): array
    {
        if (! is_file($ruta)) {
            return [];
        }
        $tam = filesize($ruta);
        $h = fopen($ruta, 'r');
        fseek($h, max(0, $tam - 24000));
        $texto = stream_get_contents($h);
        fclose($h);
        $lineas = array_values(array_filter(array_map('rtrim', explode("\n", (string) $texto)), fn ($l) => $l !== ''));

        return array_slice($lineas, -$n);
    }
}
