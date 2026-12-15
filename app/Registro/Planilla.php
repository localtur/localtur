<?php

namespace App\Registro;

use Illuminate\Support\Str;
use OpenSpout\Reader\CSV\Reader as LectorCsv;
use OpenSpout\Reader\XLSX\Reader as LectorXlsx;

/**
 * Lee la planilla descargable del registro de prestadores (xlsx, o csv con las mismas columnas) y entrega cada fila
 * normalizada (2026-12-14). Las columnas se reconocen por su encabezado, sin importar mayúsculas, tildes ni espacios.
 * «Dato protegido» (personas naturales) se trata como vacío. RUT y razón social no se leen: nunca se publican.
 */
final class Planilla
{
    private const COLUMNAS = [
        'numero' => 'numero de registro', 'tipo' => 'tipo de servicio', 'clase' => 'clase', 'nombre' => 'nombre comercial',
        'region' => 'region', 'comuna' => 'comuna', 'localidad' => 'localidad', 'direccion' => 'direccion',
        'telefono' => 'telefono', 'email' => 'email', 'vigencia' => 'vigencia', 'fecha_registro' => 'fecha registro',
    ];

    public static function clave(?string $texto): string
    {
        return trim(preg_replace('/\s+/', ' ', Str::lower(Str::ascii((string) $texto))));
    }

    /** @return \Generator<array> filas normalizadas */
    public static function filas(string $archivo, string $hoja, array $tipos): \Generator
    {
        $lector = str_ends_with(strtolower($archivo), '.csv') ? new LectorCsv() : new LectorXlsx();
        $lector->open($archivo);
        try {
            foreach ($lector->getSheetIterator() as $h) {
                if ($lector instanceof LectorXlsx && self::clave($h->getName()) !== self::clave($hoja)) {
                    continue;
                }
                $pos = null;
                foreach ($h->getRowIterator() as $fila) {
                    $c = $fila->toArray();
                    if ($pos === null) {
                        $enc = array_map(fn ($v) => self::clave(is_scalar($v) ? (string) $v : ''), $c);
                        $p = [];
                        foreach (self::COLUMNAS as $k => $nombre) {
                            $i = array_search($nombre, $enc, true);
                            if ($i !== false) {
                                $p[$k] = $i;
                            }
                        }
                        if (isset($p['numero'], $p['nombre'], $p['tipo'])) {
                            $pos = $p;
                        }

                        continue;
                    }
                    $v = fn (string $k) => isset($pos[$k]) ? ($c[$pos[$k]] ?? null) : null;
                    $numero = preg_replace('/\D/', '', (string) $v('numero'));
                    $nombre = self::texto($v('nombre'), 200);
                    if ($numero === '' || ! $nombre) {
                        continue;
                    }
                    $fecha = $v('fecha_registro');
                    yield [
                        'numero' => $numero,
                        'tipo' => $tipos[self::clave(str_replace(['ó', 'í'], ['o', 'i'], (string) $v('tipo')))] ?? '',
                        'nombre' => $nombre,
                        'clase' => self::texto($v('clase'), 150),
                        'region' => self::texto($v('region'), 100),
                        'comuna' => self::texto($v('comuna'), 100),
                        'localidad' => self::texto(preg_replace('/\s*\(p\)\s*$/i', '', (string) $v('localidad')), 100),
                        'direccion' => self::texto($v('direccion'), 250),
                        'telefono' => self::telefono($v('telefono')),
                        'email' => self::correo($v('email')),
                        'vigente' => self::clave((string) $v('vigencia')) === 'vigente',
                        'fecha_registro' => $fecha instanceof \DateTimeInterface ? $fecha->format('Y-m-d') : (preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $fecha) ? substr((string) $fecha, 0, 10) : null),
                    ];
                }
                break;
            }
        } finally {
            $lector->close();
        }
    }

    private static function texto(mixed $v, int $max): ?string
    {
        $s = trim(preg_replace('/\s+/u', ' ', is_scalar($v) ? (string) $v : ''));
        if ($s === '' || self::clave($s) === 'dato protegido') {
            return null;
        }

        return mb_substr($s, 0, $max);
    }

    private static function telefono(mixed $v): ?string
    {
        $s = self::texto($v, 60);

        return $s && strlen(preg_replace('/\D/', '', $s)) >= 8 ? $s : null;
    }

    private static function correo(mixed $v): ?string
    {
        $s = strtolower((string) self::texto($v, 160));

        return filter_var($s, FILTER_VALIDATE_EMAIL) ? $s : null;
    }

    /** Clave para reconocer la misma inscripción repetida: grupo de destino + nombre (sin plurales) + comuna. */
    public static function claveNegocio(array|object $f): string
    {
        $f = (array) $f;
        $grupo = match ($f['tipo']) { '1' => 'aloja', '2' => 'resto', '16' => 'guia', default => 'otros' };
        $nombre = implode(' ', array_map(fn ($w) => rtrim($w, 's'), explode('-', Str::slug((string) $f['nombre']))));

        return $grupo . '|' . $nombre . '|' . Str::slug((string) $f['comuna']);
    }
}
