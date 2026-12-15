<?php

namespace App\Console\Commands;

use App\Registro\ClienteAlojarse;
use App\Registro\Geocodificador;
use App\Registro\AlmacenFotos;
use App\Registro\OptimizadorFotos;
use App\Registro\Parser;
use App\Registro\Planilla;
use App\Registro\RegistroSinConexion;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Importador nocturno del registro público de prestadores turísticos hacia alojarse.cl.
 *
 * 1. Recorre el listado de cada tipo de servicio (todos menos transporte aéreo y ferroviario) y anota las fichas.
 * 2. Lee cada ficha: datos, coordenadas (las del mapa o, si no hay, OpenStreetMap) y fotos.
 * 3. Fotos: hasta 10 de las que el propio negocio publicó al inscribirse; descarta "sin foto", imágenes genéricas
 *    que se repiten en muchas fichas, íconos y duplicados (aunque estén en otro tamaño); las deja en WebP liviano
 *    y las sube a alojarse.
 * 4. Envía los avisos a alojarse en lotes de 25. Alojarse no toca los avisos activados por su dueño y guarda el
 *    teléfono y el correo del registro en privado.
 *
 * Avanza por partes cada noche (límite de fichas, páginas y minutos) y retoma donde quedó.
 */
class ImportarRegistro extends Command
{
    protected $signature = 'registro:importar
        {--tipo=* : Solo estos tipo_servicio del registro (ej. --tipo=1 --tipo=2)}
        {--fichas= : Máximo de fichas a leer en esta pasada}
        {--paginas= : Máximo de páginas del listado en esta pasada}
        {--minutos= : Máximo de minutos de esta pasada}
        {--solo-listado : Solo recorrer el listado, sin leer fichas}
        {--ficha= : Leer solo esta ficha (número de inscripción) y mostrar lo que se enviaría}
        {--simular : No sube fotos ni envía nada a alojarse}
        {--probar : Probar la conexión con alojarse y terminar}
        {--reencolar-limite : Vuelve a poner en cola las fichas que fallaron solo por el límite de peticiones de Base44}
        {--reencolar-fotos : Vuelve a poner en cola los avisos enviados sin fotos (cuando se activa REGISTRO_SUBIR_FOTOS)}
        {--reencolar-no-vigentes : Vuelve a poner en cola las fichas «no vigentes» que alojarse no copió antes del 12-dic-2026}
        {--cargar-planilla= : Carga la planilla descargable del registro (xlsx o csv) desde esta ruta y termina}
        {--planilla= : Máximo de filas de la planilla a enviar en esta pasada}';

    protected $description = 'Importa el registro de prestadores turísticos a alojarse.cl (con fotos optimizadas)';

    private Parser $parser;

    private OptimizadorFotos $optimizador;

    private ?Geocodificador $geo = null;

    private ClienteAlojarse $alojarse;

    private AlmacenFotos $almacen;

    private float $limite;

    /** Último fallo de conexión con el registro (para el registro y el panel). */
    private string $ultimoFallo = '';

    private array $cuenta = ['planilla' => 0, 'paginas' => 0, 'nuevas' => 0, 'leidas' => 0, 'enviadas' => 0, 'sin_cambios' => 0, 'fotos_subidas' => 0, 'fotos_descartadas' => 0, 'errores' => 0, 'limite' => 0];

    public function handle(): int
    {
        $cfg = config('registro');
        $this->parser = new Parser($cfg['base']);
        $this->optimizador = new OptimizadorFotos($cfg['fotos']);
        $this->alojarse = new ClienteAlojarse($cfg['alojarse']['url'], $cfg['alojarse']['secreto']);
        $this->almacen = new AlmacenFotos($cfg['fotos']['dir'], $cfg['fotos']['url']);
        if ($cfg['geocodificar']) {
            $this->geo = new Geocodificador($cfg['nominatim'], $cfg['agente']);
        }
        $this->limite = microtime(true) + 60 * ((int) $this->option('minutos') ?: $cfg['minutos_max']);

        if ($this->option('probar')) {
            if (! $cfg['web']) {
                $this->info('Sitio del registro: no se usa (fuente: planilla descargable; REGISTRO_LEER_WEB=false)');
            } else {
                [$ok, $detalle] = $this->registroResponde();
                $ok ? $this->info("Registro público: OK ($detalle)") : $this->error("Registro público: NO RESPONDE desde este servidor ($detalle)");
            }
            $r = $this->alojarse->estado();
            $this->info('Conexión con alojarse: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
            if ($cfg['fotos']['destino'] === 'hostinger') {
                $this->probarFotos();
            }

            return self::SUCCESS;
        }

        if ($this->option('reencolar-limite')) {
            $n = DB::table('registro_fichas')->where('estado', 'error')
                ->where(fn ($q) => $q->where('error', 'like', '%rate limit%')->orWhere('error', 'like', '%traffic volume limit%')->orWhere('error', 'like', '%too many requests%'))
                ->update(['estado' => 'pendiente', 'intentos' => 0, 'error' => null, 'updated_at' => now()]);
            $this->info("$n fichas que fallaron por el límite de Base44 quedaron en cola de nuevo.");

            return self::SUCCESS;
        }

        // 2026-12-12: la vigencia del registro es solo informativa en alojarse.cl (decisión del dueño). Las fichas que antes
        // volvieron como «no_vigente» (sin copiar) se leen y se envían de nuevo; alojarse ahora las crea y publica con sus criterios.
        if ($this->option('reencolar-no-vigentes')) {
            $n = DB::table('registro_fichas')->where('estado', 'no_vigente')
                ->update(['estado' => 'pendiente', 'huella' => null, 'intentos' => 0, 'error' => null, 'updated_at' => now()]);
            $this->info("$n fichas «no vigentes» quedaron en cola: se copian en las próximas noches.");

            return self::SUCCESS;
        }

        if ($this->option('reencolar-fotos')) {
            $n = DB::table('registro_fichas')->whereIn('estado', ['creado', 'actualizado'])->where('fotos', 0)
                ->update(['estado' => 'pendiente', 'huella' => null, 'updated_at' => now()]);
            $this->info("$n avisos sin fotos quedaron en cola para leerlos de nuevo.");

            return self::SUCCESS;
        }

        if ($ruta = $this->option('cargar-planilla')) {
            $this->cargarPlanilla((string) $ruta, true);

            return self::SUCCESS;
        }

        if ($id = $this->option('ficha')) {
            return $this->unaFicha((string) $id);
        }

        $tipos = array_keys($cfg['tipos']);
        if ($this->option('tipo')) {
            $tipos = array_values(array_intersect($tipos, $this->option('tipo')));
        }
        $tipos = array_values(array_diff($tipos, $cfg['excluidos']));

        // 2026-12-14: desde el 7-dic el registro no respondía desde Hostinger y cada tanda gastaba su tiempo esperando y marcaba
        // fichas con error («respondió 0»), que tras 5 intentos ya no se reintentaban. Ahora se prueba primero: si no responde,
        // no se toca ninguna ficha y se sigue en la próxima tanda. Cuando vuelve, las que fallaron por eso vuelven a la cola.
        // Planilla descargable (2026-12-14): si el archivo cambió desde la última carga, se carga antes de seguir
        $this->cargarPlanillaSiCambio();

        [$ok, $detalle] = $cfg['web'] ? $this->registroResponde() : [false, ''];
        if (! $cfg['web']) {
            // Sitio del registro apagado (config registro.web): solo la planilla
        } elseif (! $ok) {
            $this->warn("El registro público no responde desde este servidor ($detalle). No se marca ninguna ficha; se reintenta en la próxima tanda.");
        } else {
            $n = DB::table('registro_fichas')->where('estado', 'error')->where('error', 'like', 'La ficha respondió 0%')
                ->update(['estado' => 'pendiente', 'intentos' => 0, 'error' => null, 'updated_at' => now()]);
            if ($n) {
                $this->info("$n fichas que fallaron por falta de conexión volvieron a la cola.");
            }
            $this->listar($tipos, (int) ($this->option('paginas') ?: $cfg['paginas_por_noche']));
            if (! $this->option('solo-listado')) {
                $this->leerFichas($tipos, (int) ($this->option('fichas') ?: $cfg['fichas_por_noche']));
            }
        }
        if (! $this->option('solo-listado') && ! $this->option('tipo')) {
            $this->enviarPlanilla((int) ($this->option('planilla') ?: 1000));
        }

        $this->line(now('America/Santiago')->format('Y-m-d H:i') . ' · fin de la pasada');
        $this->table(array_keys($this->cuenta), [array_values($this->cuenta)]);
        $this->resumenEstados();

        return self::SUCCESS;
    }

    /** Paso 1: anota las fichas del listado. Cada tipo se recorre completo cada `relistar_dias`. */
    private function listar(array $tipos, int $maxPaginas): void
    {
        $cfg = config('registro');
        foreach ($tipos as $tipo) {
            $l = DB::table('registro_listados')->where('tipo', $tipo)->first();
            if (! $l) {
                DB::table('registro_listados')->insert(['tipo' => $tipo, 'siguiente_pagina' => 1, 'created_at' => now(), 'updated_at' => now()]);
                $l = DB::table('registro_listados')->where('tipo', $tipo)->first();
            }
            if ($l->completado_at && $l->siguiente_pagina == 1 && now()->subDays($cfg['relistar_dias'])->lt($l->completado_at)) {
                continue;
            }
            $pagina = (int) $l->siguiente_pagina;
            while ($this->cuenta['paginas'] < $maxPaginas && $this->hayTiempo()) {
                $url = $cfg['base'] . '/resultado.php?' . http_build_query(['page' => $pagina, 'nombre' => '', 'tipo_servicio' => $tipo, 'comuna_nombre' => '']);
                [$estado, $html] = $this->leer($url);
                $this->cuenta['paginas']++;
                if ($estado === 0) {
                    $this->warn("Listado tipo $tipo página $pagina: sin conexión con el registro ({$this->ultimoFallo}); se deja para la próxima tanda.");

                    return;
                }
                if ($estado !== 200) {
                    $this->warn("Listado tipo $tipo página $pagina: respuesta $estado; se retoma otro día.");
                    break;
                }
                $fichas = $this->parser->listado($html);
                $total = max((int) $this->parser->total($html), (int) $l->total) ?: null;
                if (! $fichas) {
                    DB::table('registro_listados')->where('tipo', $tipo)->update(['siguiente_pagina' => 1, 'total' => $total, 'completado_at' => now(), 'updated_at' => now()]);
                    $this->line("Tipo $tipo: listado completo ($total servicios).");
                    break;
                }
                foreach ($fichas as $f) {
                    $this->cuenta['nuevas'] += DB::table('registro_fichas')->insertOrIgnore([
                        'registro_id' => $f['id'], 'tipo' => $tipo, 'url' => $f['url'], 'estado' => 'pendiente', 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                $pagina++;
                DB::table('registro_listados')->where('tipo', $tipo)->update(['siguiente_pagina' => $pagina, 'total' => $total, 'updated_at' => now()]);
                if ($total && ($pagina - 1) * 20 >= $total + 20) {
                    DB::table('registro_listados')->where('tipo', $tipo)->update(['siguiente_pagina' => 1, 'completado_at' => now()]);
                    break;
                }
            }
        }
    }

    /** Paso 2: lee fichas nuevas, con error o que hace tiempo no se revisan, y las envía en lotes. */
    private function leerFichas(array $tipos, int $max): void
    {
        $cfg = config('registro');
        $fichas = DB::table('registro_fichas')
            ->whereIn('tipo', $tipos)
            ->where(fn ($q) => $q->where('estado', 'pendiente')
                ->orWhere(fn ($q) => $q->where('estado', 'error')->where('intentos', '<', 5))
                ->orWhere('revisado_at', '<', now()->subDays($cfg['revisar_dias'])))
            ->orderByRaw('revisado_at is not null, revisado_at')
            ->limit($max)->get();

        $lote = [];
        $fallosSeguidos = 0;
        foreach ($fichas as $ficha) {
            if (! $this->hayTiempo()) {
                $this->warn('Se acabó el tiempo de esta noche; mañana sigue.');
                break;
            }
            try {
                $item = $this->armarItem($ficha);
                $this->cuenta['leidas']++;
                if ($item === null) {
                    continue;
                }
                $huella = sha1(json_encode($item));
                if ($huella === $ficha->huella && in_array($ficha->estado, ['creado', 'actualizado', 'protegido'], true)) {
                    DB::table('registro_fichas')->where('id', $ficha->id)->update(['revisado_at' => now(), 'updated_at' => now()]);
                    $this->cuenta['sin_cambios']++;

                    continue;
                }
                $lote[$item['id']] = ['item' => $item, 'huella' => $huella];
            } catch (RegistroSinConexion $e) {
                $this->warn("Sin conexión con el registro ({$e->getMessage()}); la ficha {$ficha->registro_id} sigue en cola y se sigue en la próxima tanda.");
                break;
            } catch (Throwable $e) {
                $this->marcarError($ficha->registro_id, $e->getMessage());
            }
            if (count($lote) >= $cfg['alojarse']['lote']) {
                $fallosSeguidos = $this->enviar($lote) ? 0 : $fallosSeguidos + 1;
                $lote = [];
                $this->dormir((int) $cfg['alojarse']['pausa_lote_s']);
                if ($fallosSeguidos >= 3) {
                    $this->error('alojarse no responde; se detiene y sigue mañana.');

                    return;
                }
            }
        }
        if ($lote) {
            $this->enviar($lote);
        }
    }

    /** Lee una ficha y arma lo que se envía. null si la ficha ya no existe o no sirve. */
    private function armarItem(object $ficha): ?array
    {
        [$estado, $html] = $this->leer($ficha->url);
        if ($estado === 404 || $estado === 410) {
            DB::table('registro_fichas')->where('id', $ficha->id)->update(['estado' => 'no_encontrada', 'revisado_at' => now(), 'updated_at' => now()]);

            return null;
        }
        if ($estado === 0) {
            throw new RegistroSinConexion($this->ultimoFallo ?: 'sin respuesta');
        }
        if ($estado !== 200) {
            throw new \RuntimeException("La ficha respondió $estado");
        }
        $d = $this->parser->detalle($html, $ficha->url);
        if (! $d['nombre']) {
            throw new \RuntimeException('La ficha no trae nombre (¿cambió la página?)');
        }
        if ($d['lat'] === null && $this->geo) {
            [$d['lat'], $d['lng']] = $this->geo->buscar($d['direccion'], $d['localidad'], $d['comuna'], $d['region']) ?? [null, null];
        }
        [$fotos, $completas] = $this->fotos($ficha->registro_id, $d['nombre'], $d['fotos']);

        return [
            'id' => $ficha->registro_id, 'tipo' => $ficha->tipo, 'url' => $ficha->url,
            'nombre' => $d['nombre'], 'clasificacion' => $d['clasificacion'], 'region' => $d['region'],
            'comuna' => $d['comuna'], 'localidad' => $d['localidad'], 'direccion' => $d['direccion'],
            'telefono' => $d['telefono'], 'email' => $d['email'], // alojarse los guarda en privado (ContactoRegistro) y los usa para activar y avisar consultas
            'lat' => $d['lat'], 'lng' => $d['lng'], 'vigente' => $d['vigente'],
            'fotos' => $fotos, 'fotos_completas' => $completas,
        ];
    }

    /** Guarda una foto de prueba en la carpeta pública y comprueba que se ve desde internet. */
    private function probarFotos(): void
    {
        $cfg = config('registro.fotos');
        $img = imagecreatetruecolor(8, 8);
        ob_start();
        imagewebp($img, null, 80);
        $webp = ob_get_clean();
        try {
            $url = $this->almacen->guardar($webp, 'prueba-alojarse', sha1('prueba-alojarse'));
            $r = Http::timeout(20)->get($url);
            $ok = $r->successful() && str_starts_with((string) $r->body(), 'RIFF');
            $ok ? $this->info("Fotos en Hostinger: OK ($url)") : $this->error("Fotos en Hostinger: la URL respondió {$r->status()} ($url). Revisa REGISTRO_FOTOS_URL o corre php artisan storage:link");
        } catch (\Throwable $e) {
            $this->error('Fotos en Hostinger: ' . $e->getMessage() . " (carpeta {$cfg['dir']})");
        }
    }

    /**
     * Descarga, filtra, optimiza y sube las fotos. Devuelve [urls, completas]; completas = false si alguna
     * descarga falló por la red (así alojarse no borra fotos buenas por un error pasajero).
     */
    private function fotos(string $fichaId, string $nombre, array $fuentes): array
    {
        $cfg = config('registro.fotos');
        if (! $cfg['subir'] && ! $this->option('simular')) {
            return [[], false]; // sin fotos por ahora; "incompletas" para que alojarse no borre las que ya hay
        }
        $urls = [];
        $huellas = [];
        $completas = true;
        foreach (array_slice($fuentes, 0, 20) as $src) {
            if (count($urls) >= $cfg['max']) {
                break;
            }
            [$estado, $bytes] = $this->leer($src, true);
            if ($estado !== 200 || $bytes === '') {
                $completas = $completas && $estado >= 400 && $estado < 500;

                continue;
            }
            $sha = sha1($bytes);
            $fila = DB::table('registro_fotos')->where('sha1', $sha)->first();
            if ($fila) {
                if ($fila->primera_ficha !== $fichaId && ! $fila->descartada) {
                    $usos = $fila->usos + 1;
                    $generica = $usos >= $cfg['generica_usos'];
                    DB::table('registro_fotos')->where('id', $fila->id)->update(['usos' => $usos, 'descartada' => $generica, 'updated_at' => now()]);
                    if ($generica) {
                        $this->cuenta['fotos_descartadas']++;

                        continue;
                    }
                }
                if ($fila->descartada || ! $fila->url || $this->parecida($fila->ahash, $huellas)) {
                    continue;
                }
                $urls[] = $fila->url;
                $huellas[] = $fila->ahash;

                continue;
            }
            $opt = $this->optimizador->procesar($bytes);
            if (! $opt || $this->parecida($opt['ahash'], $huellas)) {
                DB::table('registro_fotos')->insert(['sha1' => $sha, 'ahash' => $opt['ahash'] ?? null, 'url' => null, 'primera_ficha' => $fichaId, 'descartada' => ! $opt, 'created_at' => now(), 'updated_at' => now()]);
                $this->cuenta['fotos_descartadas']++;

                continue;
            }
            $url = match (true) {
                (bool) $this->option('simular') => 'https://simulada.invalid/' . $sha . '.webp',
                $cfg['destino'] === 'hostinger' => $this->almacen->guardar($opt['webp'], $nombre, $sha),
                default => $this->alojarse->subirFoto($opt['webp'], Str::slug($nombre) . '-' . (count($urls) + 1)),
            };
            if (! $this->option('simular')) {
                DB::table('registro_fotos')->insert(['sha1' => $sha, 'ahash' => $opt['ahash'], 'url' => $url, 'primera_ficha' => $fichaId, 'created_at' => now(), 'updated_at' => now()]);
                $this->cuenta['fotos_subidas']++;
            }
            $urls[] = $url;
            $huellas[] = $opt['ahash'];
        }

        return [$urls, $completas];
    }

    private function parecida(?string $h, array $huellas): bool
    {
        if (! $h) {
            return false;
        }
        foreach ($huellas as $o) {
            if ($o && OptimizadorFotos::distancia($h, $o) <= config('registro.fotos.parecidas')) {
                return true;
            }
        }

        return false;
    }

    /** Envía un lote a alojarse y anota el resultado de cada ficha. */
    /**
     * Envía un lote a alojarse. $guardar($id, $resultado, $l) y $fallo($id, $mensaje) permiten usarlo con otra tabla
     * (filas de la planilla); por defecto actualizan registro_fichas.
     */
    private function enviar(array $lote, ?\Closure $guardar = null, ?\Closure $fallo = null): bool
    {
        $fallo ??= fn (string $id, string $m) => $this->marcarError($id, $m);
        $guardar ??= function (string $id, array $res, array $l) {
            DB::table('registro_fichas')->where('registro_id', $id)->update([
                'estado' => $res['estado'] ?? 'enviado', 'entidad' => $res['entidad'] ?? null, 'aviso_id' => $res['aviso_id'] ?? null,
                'huella' => $l['huella'], 'fotos' => count($l['item']['fotos']), 'intentos' => 0, 'error' => null,
                'revisado_at' => now(), 'updated_at' => now(),
            ]);
        };
        if ($this->option('simular')) {
            foreach ($lote as $id => $l) {
                $this->line("[simulado] $id {$l['item']['nombre']} · " . count($l['item']['fotos']) . ' fotos');
            }

            return true;
        }
        try {
            $r = $this->alojarse->avisos(array_column($lote, 'item'));
        } catch (Throwable $e) {
            if (($espera = $this->esperaPorLimite($e->getMessage())) !== null) {
                $this->cuenta['limite'] += count($lote);
                $this->warn('Base44 pidió esperar; el lote queda en cola. ' . $e->getMessage());
                $this->dormir($espera);

                return false;
            }
            foreach (array_keys($lote) as $id) {
                $fallo((string) $id, $e->getMessage());
            }
            $this->warn($e->getMessage());

            return false;
        }
        $espera = null;
        foreach ($r['resultados'] ?? [] as $res) {
            $id = (string) ($res['id'] ?? '');
            if (! isset($lote[$id])) {
                continue;
            }
            if (($res['estado'] ?? '') === 'error') {
                // Límite de peticiones de Base44: no es culpa de la ficha. No se anota error ni se suma intento: sigue en cola.
                if (($e = $this->esperaPorLimite((string) ($res['error'] ?? ''))) !== null) {
                    $espera = max($espera ?? 0, $e);
                    $this->cuenta['limite']++;

                    continue;
                }
                $fallo($id, $res['error'] ?? 'error en alojarse');

                continue;
            }
            $guardar($id, $res, $lote[$id]);
            $this->cuenta['enviadas']++;
        }
        if ($espera !== null) {
            $this->warn("Base44 pidió esperar {$espera}s; las fichas afectadas siguen en cola.");
            $this->dormir($espera);

            return false;
        }

        return true;
    }

    /** Si el mensaje es el límite de peticiones de Base44, los segundos a esperar ("Retry after 47s" + margen, con tope); si no, null. */
    private function esperaPorLimite(string $mensaje): ?int
    {
        if (! preg_match('/rate limit|too many requests|traffic volume limit/i', $mensaje)) {
            return null;
        }
        $s = preg_match('/retry after (\d+)\s*s/i', $mensaje, $m) ? (int) $m[1] + 3 : 60;

        return min($s, (int) config('registro.alojarse.espera_max_s', 70));
    }

    /** Pausa sin pasarse del tiempo de la pasada. */
    private function dormir(int $segundos): void
    {
        if ($segundos > 0 && ! $this->option('simular')) {
            sleep(min($segundos, max(0, (int) ($this->limite - microtime(true)))));
        }
    }

    private function unaFicha(string $id): int
    {
        $ficha = DB::table('registro_fichas')->where('registro_id', $id)->first()
            ?? (object) ['id' => 0, 'registro_id' => $id, 'tipo' => (string) ($this->option('tipo')[0] ?? '1'), 'url' => config('registro.base') . "/$id-", 'huella' => null, 'estado' => 'pendiente'];
        $item = $this->armarItem($ficha);
        if (! $item) {
            $this->warn('La ficha no existe.');

            return self::FAILURE;
        }
        $mostrar = $item;
        $mostrar['telefono'] = $item['telefono'] ? '(privado)' : '';
        $mostrar['email'] = $item['email'] ? '(privado)' : '';
        $this->line(json_encode($mostrar, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if (! $this->option('simular') && $ficha->id) {
            $this->enviar([$id => ['item' => $item, 'huella' => sha1(json_encode($item))]]);
        }

        return self::SUCCESS;
    }

    private function marcarError(string $id, string $mensaje): void
    {
        $this->cuenta['errores']++;
        DB::table('registro_fichas')->where('registro_id', $id)->update([
            'estado' => 'error', 'error' => mb_substr($mensaje, 0, 250), 'intentos' => DB::raw('intentos + 1'), 'revisado_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** GET con pausa entre peticiones. Devuelve [código, cuerpo] (cuerpo en UTF-8 salvo que sea binario). */
    private function leer(string $url, bool $binario = false): array
    {
        usleep(config('registro.pausa_ms') * 1000);
        try {
            $r = Http::withHeaders(['User-Agent' => config('registro.agente')])->timeout(40)
                ->retry(2, 3000, fn ($e) => ! ($e instanceof \Illuminate\Http\Client\RequestException) || $e->response->serverError(), throw: false)
                ->get($url);
        } catch (Throwable $e) {
            $this->ultimoFallo = mb_substr($e->getMessage(), 0, 160);

            return [0, ''];
        }
        $cuerpo = $r->body();
        if ($binario) {
            $tipo = strtolower((string) $r->header('Content-Type'));

            return [$r->status(), $r->ok() && ($tipo === '' || str_starts_with($tipo, 'image/') || str_contains($tipo, 'octet-stream')) && strlen($cuerpo) <= 15 * 1024 * 1024 ? $cuerpo : ''];
        }
        if (! mb_check_encoding($cuerpo, 'UTF-8')) {
            $cuerpo = mb_convert_encoding($cuerpo, 'UTF-8', 'Windows-1252');
        }

        return [$r->status(), $cuerpo];
    }

    // ——— Planilla descargable del registro (2026-12-14) ———

    private function estadoPlanillaRuta(): string
    {
        return storage_path('app/private/registro-planilla.estado.json');
    }

    /** Carga la planilla configurada si el archivo es nuevo o cambió (tamaño o fecha) desde la última carga. */
    private function cargarPlanillaSiCambio(): void
    {
        $archivo = (string) config('registro.planilla.archivo');
        if (! is_file($archivo)) {
            return;
        }
        $firma = filesize($archivo) . ':' . filemtime($archivo);
        $estado = is_file($this->estadoPlanillaRuta()) ? json_decode((string) file_get_contents($this->estadoPlanillaRuta()), true) : null;
        if (($estado['firma'] ?? '') !== $firma) {
            $this->cargarPlanilla($archivo, false, $firma);
        }
    }

    /**
     * Guarda las filas (nuevas o cambiadas) y decide qué enviar: se emparejan con su ficha web por tipo y nombre (si es única),
     * se saltan las ya copiadas desde la web, y de cada negocio inscrito varias veces se envía solo la mejor fila
     * (vigente y más reciente); las demás quedan como «duplicado».
     */
    private function cargarPlanilla(string $archivo, bool $mostrar, ?string $firma = null): array
    {
        if (! is_file($archivo)) {
            $this->error("No se encontró la planilla en $archivo");

            return [];
        }
        $cfg = config('registro.planilla');
        $huellas = DB::table('registro_planilla')->pluck('huella', 'numero')->all();
        // Bajas pedidas por el negocio (2026-12-15): esas filas no se vuelven a cargar aunque cambie la planilla
        $bajas = DB::table('registro_planilla')->where('estado', 'baja')->pluck('numero')->flip()->all();
        $nuevas = $cambiadas = $leidas = 0;
        $buffer = [];
        $guardar = function () use (&$buffer) {
            if ($buffer) {
                DB::table('registro_planilla')->upsert($buffer, ['numero'], ['tipo', 'nombre', 'clase', 'region', 'comuna', 'localidad', 'direccion', 'telefono', 'email', 'vigente', 'fecha_registro', 'huella', 'estado', 'intentos', 'error', 'updated_at']);
                $buffer = [];
            }
        };
        foreach (Planilla::filas($archivo, $cfg['hoja'], $cfg['tipos']) as $f) {
            $leidas++;
            if (isset($bajas[$f['numero']])) {
                continue;
            }
            $h = sha1(json_encode($f));
            if (($huellas[$f['numero']] ?? null) === $h) {
                continue;
            }
            isset($huellas[$f['numero']]) ? $cambiadas++ : $nuevas++;
            $excluido = $f['tipo'] === '' || in_array($f['tipo'], config('registro.excluidos'), true);
            $buffer[] = $f + ['huella' => $h, 'estado' => $excluido ? 'excluido' : 'pendiente', 'intentos' => 0, 'error' => null, 'created_at' => now(), 'updated_at' => now()];
            if (count($buffer) >= 500) {
                $guardar();
            }
        }
        $guardar();

        // Ficha web por tipo + nombre: solo si el par es único en las dos listas
        $web = [];
        foreach (DB::table('registro_fichas')->select('registro_id', 'tipo', 'url', 'estado')->cursor() as $w) {
            $slug = preg_replace('/^\d+-/', '', basename((string) $w->url));
            $web[$w->tipo . '|' . $slug][] = $w;
        }
        $filas = DB::table('registro_planilla')->whereNotIn('estado', ['excluido', 'baja'])->get(['id', 'numero', 'tipo', 'nombre', 'comuna', 'vigente', 'fecha_registro', 'estado', 'web_id']);
        $porNombre = [];
        foreach ($filas as $f) {
            $porNombre[$f->tipo . '|' . Str::slug($f->nombre)][] = $f->id;
        }
        $cambios = [];
        foreach ($filas as $f) {
            $k = $f->tipo . '|' . Str::slug($f->nombre);
            $w = (count($web[$k] ?? []) === 1 && count($porNombre[$k]) === 1) ? $web[$k][0] : null;
            $cambios[$f->id] = ['web_id' => $w?->registro_id];
            if ($w && $f->estado === 'pendiente' && in_array($w->estado, ['creado', 'actualizado', 'protegido'], true)) {
                $cambios[$f->id]['estado'] = 'en_web';
            }
        }
        // Inscripciones repetidas del mismo negocio: se queda la vigente y más reciente
        $grupos = [];
        foreach ($filas as $f) {
            $grupos[Planilla::claveNegocio($f)][] = $f;
        }
        foreach ($grupos as $g) {
            if (count($g) < 2) {
                continue;
            }
            usort($g, fn ($a, $b) => [(int) $b->vigente, (string) $b->fecha_registro, (int) $b->numero] <=> [(int) $a->vigente, (string) $a->fecha_registro, (int) $a->numero]);
            foreach (array_slice($g, 1) as $f) {
                if ($f->estado === 'pendiente' && ($cambios[$f->id]['estado'] ?? 'pendiente') === 'pendiente') {
                    $cambios[$f->id]['estado'] = 'duplicado';
                }
            }
        }
        foreach (array_chunk($cambios, 500, true) as $parte) {
            foreach ($parte as $id => $c) {
                DB::table('registro_planilla')->where('id', $id)->update($c);
            }
        }

        $porEstado = DB::table('registro_planilla')->select('estado', DB::raw('count(*) as n'))->groupBy('estado')->pluck('n', 'estado')->all();
        $resumen = ['archivo' => basename($archivo), 'cargada_at' => now('America/Santiago')->toIso8601String(), 'leidas' => $leidas, 'nuevas' => $nuevas, 'cambiadas' => $cambiadas, 'por_estado' => $porEstado, 'firma' => $firma];
        @mkdir(dirname($this->estadoPlanillaRuta()), 0775, true);
        file_put_contents($this->estadoPlanillaRuta(), json_encode($resumen, JSON_UNESCAPED_UNICODE));
        $this->info("Planilla cargada: $leidas filas ($nuevas nuevas, $cambiadas con cambios). Por estado: " . json_encode($porEstado, JSON_UNESCAPED_UNICODE));

        return $resumen;
    }

    /** Envía a alojarse las filas pendientes de la planilla, por lotes y con las mismas pausas que las fichas. */
    private function enviarPlanilla(int $max): void
    {
        $cfg = config('registro');
        $orden = array_flip($cfg['planilla']['orden']);
        $filas = DB::table('registro_planilla')
            ->where(fn ($q) => $q->where('estado', 'pendiente')->orWhere(fn ($q) => $q->where('estado', 'error')->where('intentos', '<', 5)))
            ->get()
            ->sortBy(fn ($f) => [($orden[$f->tipo] ?? 99), $f->vigente ? 0 : 1, $f->id])
            ->take($max);
        if ($filas->isEmpty()) {
            return;
        }
        $urlsWeb = DB::table('registro_fichas')->whereIn('registro_id', $filas->pluck('web_id')->filter()->all())->pluck('url', 'registro_id');
        $numeroDe = [];
        $guardar = function (string $id, array $res, array $l) use (&$numeroDe) {
            DB::table('registro_planilla')->where('numero', $numeroDe[$id])->update([
                'estado' => in_array($res['estado'] ?? '', ['excluido', 'invalido'], true) ? 'excluido' : 'enviado',
                'entidad' => $res['entidad'] ?? null, 'aviso_id' => $res['aviso_id'] ?? null, 'enviada_huella' => $l['huella'],
                // El contacto ya quedó guardado en privado en alojarse: aquí no se conserva
                'telefono' => null, 'email' => null, 'intentos' => 0, 'error' => null, 'updated_at' => now(),
            ]);
            $this->cuenta['planilla']++;
        };
        $fallo = function (string $id, string $m) use (&$numeroDe) {
            $this->cuenta['errores']++;
            DB::table('registro_planilla')->where('numero', $numeroDe[$id])->update(['estado' => 'error', 'error' => mb_substr($m, 0, 250), 'intentos' => DB::raw('intentos + 1'), 'updated_at' => now()]);
        };
        $lote = [];
        $fallos = 0;
        foreach ($filas as $f) {
            if (! $this->hayTiempo()) {
                break;
            }
            $id = $f->web_id ?: 'P' . $f->numero;
            $numeroDe[$id] = $f->numero;
            $lote[$id] = ['huella' => $f->huella, 'item' => [
                'id' => $id, 'numero' => $f->numero, 'tipo' => $f->tipo, 'url' => $f->web_id ? (string) ($urlsWeb[$f->web_id] ?? '') : '',
                'nombre' => $f->nombre, 'clasificacion' => (string) $f->clase, 'region' => (string) $f->region, 'comuna' => (string) $f->comuna,
                'localidad' => (string) ($f->localidad ?: $f->comuna), 'direccion' => (string) $f->direccion,
                'telefono' => (string) $f->telefono, 'email' => (string) $f->email, 'lat' => null, 'lng' => null,
                'vigente' => $f->vigente === null ? null : (bool) $f->vigente,
                // Sin fotos en la planilla: «incompletas» para que alojarse no borre las que ya tiene el aviso
                'fotos' => [], 'fotos_completas' => false,
            ]];
            if (count($lote) >= $cfg['alojarse']['lote']) {
                $fallos = $this->enviar($lote, $guardar, $fallo) ? 0 : $fallos + 1;
                $lote = [];
                $this->dormir((int) $cfg['alojarse']['pausa_lote_s']);
                if ($fallos >= 3) {
                    $this->error('alojarse no responde; la planilla sigue en la próxima tanda.');

                    return;
                }
            }
        }
        if ($lote) {
            $this->enviar($lote, $guardar, $fallo);
        }
    }

    /** ¿Responde el registro público desde este servidor? [ok, detalle] (una sola petición, sin reintentos). */
    private function registroResponde(): array
    {
        try {
            $r = Http::withHeaders(['User-Agent' => config('registro.agente')])->timeout(20)->get(rtrim(config('registro.base'), '/') . '/');

            // 403/429 también es «no responde»: el sitio rechaza a este servidor y no sirve seguir pidiendo fichas
            return [$r->successful() || $r->redirect(), 'respuesta ' . $r->status()];
        } catch (Throwable $e) {
            return [false, mb_substr($e->getMessage(), 0, 160)];
        }
    }

    private function hayTiempo(): bool
    {
        return microtime(true) < $this->limite;
    }

    private function resumenEstados(): void
    {
        $filas = DB::table('registro_fichas')->select('estado', DB::raw('count(*) as n'))->groupBy('estado')->pluck('n', 'estado')->all();
        $this->line('Fichas por estado: ' . json_encode($filas, JSON_UNESCAPED_UNICODE));
        $p = DB::table('registro_planilla')->select('estado', DB::raw('count(*) as n'))->groupBy('estado')->pluck('n', 'estado')->all();
        if ($p) {
            $this->line('Planilla por estado: ' . json_encode($p, JSON_UNESCAPED_UNICODE));
        }
    }
}
