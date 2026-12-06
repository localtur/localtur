<?php

namespace App\Registro;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * Guarda las fotos del registro (ya optimizadas en WebP) en el propio Hostinger y devuelve su URL pública.
 * Así no se gastan créditos de integración de Base44 (cada foto subida allá cuesta ~1 crédito; con ~40.000 avisos
 * serían cientos de miles). alojarse.cl guarda solo la URL y la muestra a través del servicio de miniaturas (wsrv.nl).
 *
 * Carpeta y URL: REGISTRO_FOTOS_DIR y REGISTRO_FOTOS_URL (por defecto storage/app/public/registro, publicada en
 * APP_URL/storage/registro con `php artisan storage:link`). La URL debe ser https.
 * Nombre: {2 primeras letras del sha1}/{nombre-del-negocio}-{10 letras del sha1}.webp (la misma foto, el mismo archivo).
 */
class AlmacenFotos
{
    public function __construct(private string $dir, private string $url) {}

    public function guardar(string $webp, string $nombre, string $sha): string
    {
        if (! str_starts_with($this->url, 'https://')) {
            throw new RuntimeException('REGISTRO_FOTOS_URL debe empezar con https:// (alojarse solo acepta fotos https)');
        }
        $slug = Str::slug($nombre) ?: 'foto';
        $rel = substr($sha, 0, 2) . '/' . mb_substr($slug, 0, 60) . '-' . substr($sha, 0, 10) . '.webp';
        $this->prepararCarpeta();
        $ruta = rtrim($this->dir, '/') . '/' . $rel;
        if (! is_file($ruta)) {
            $carpeta = dirname($ruta);
            if (! is_dir($carpeta) && ! @mkdir($carpeta, 0755, true) && ! is_dir($carpeta)) {
                throw new RuntimeException("No se pudo crear la carpeta de fotos: $carpeta");
            }
            $tmp = $ruta . '.' . getmypid() . '.tmp';
            if (file_put_contents($tmp, $webp) === false || ! rename($tmp, $ruta)) {
                @unlink($tmp);
                throw new RuntimeException("No se pudo guardar la foto en $ruta");
            }
            @chmod($ruta, 0644);
        }

        return rtrim($this->url, '/') . '/' . $rel;
    }

    /** La primera vez: crea la carpeta y un .htaccess (caché de un año, sin listado de archivos). */
    private function prepararCarpeta(): void
    {
        $base = rtrim($this->dir, '/');
        if (is_file("$base/.htaccess")) {
            return;
        }
        if (! is_dir($base) && ! @mkdir($base, 0755, true) && ! is_dir($base)) {
            throw new RuntimeException("No se pudo crear la carpeta de fotos: $base");
        }
        @file_put_contents("$base/.htaccess", "Options -Indexes\n<IfModule mod_headers.c>\nHeader set Cache-Control \"public, max-age=31536000, immutable\"\n</IfModule>\n<IfModule mod_expires.c>\nExpiresActive On\nExpiresByType image/webp \"access plus 1 year\"\n</IfModule>\n");
    }
}
