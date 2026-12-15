<?php

namespace Tests\Feature;

use App\Registro\OptimizadorFotos;
use App\Registro\Parser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RegistroImportarTest extends TestCase
{
    use RefreshDatabase;

    private function html(string $f): string
    {
        return file_get_contents(base_path("tests/fixtures/registro/$f"));
    }

    /** Foto de prueba con textura (no uniforme), en JPEG. */
    private function foto(int $w, int $h, int $semilla): string
    {
        mt_srand($semilla);
        $img = imagecreatetruecolor($w, $h);
        for ($i = 0; $i < 40; $i++) {
            imagefilledrectangle($img, mt_rand(0, $w), mt_rand(0, $h), mt_rand(0, $w), mt_rand(0, $h), imagecolorallocate($img, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
        }
        ob_start();
        imagejpeg($img, null, 90);

        return ob_get_clean();
    }

    private function escalar(string $jpg, int $w, int $h): string
    {
        $o = imagecreatefromstring($jpg);
        $n = imagecreatetruecolor($w, $h);
        imagecopyresampled($n, $o, 0, 0, 0, 0, $w, $h, imagesx($o), imagesy($o));
        ob_start();
        imagepng($n);

        return ob_get_clean();
    }

    public function test_lee_listado_y_ficha(): void
    {
        $p = new Parser();
        $l = $p->listado($this->html('listado.html'));
        $this->assertSame(['25890', '31002'], array_column($l, 'id'));
        $this->assertSame('https://serviciosturisticos.sernatur.cl/25890-hostel-piedras-rojas', $l[0]['url']);
        $this->assertSame(2, $p->total($this->html('listado.html')));

        $d = $p->detalle($this->html('ficha.html'), 'https://serviciosturisticos.sernatur.cl/31002-cabanas-el-arrayan');
        $this->assertSame('31002', $d['id']);
        $this->assertSame('Cabañas El Arrayán', $d['nombre']);
        $this->assertSame('Cabaña', $d['clasificacion']);
        $this->assertSame('Región de Los Lagos', $d['region']);
        $this->assertSame('Puerto Varas', $d['comuna']);
        $this->assertSame('Ensenada', $d['localidad']);
        $this->assertSame('contacto@arrayan.cl', $d['email']);
        $this->assertTrue($d['vigente']);
        $this->assertSame([-41.2153, -72.5361], [$d['lat'], $d['lng']]);
        $this->assertSame([
            'https://serviciosturisticos.sernatur.cl/fotos/perfil.jpg',
            'https://serviciosturisticos.sernatur.cl/fotos/g1-grande.jpg',
            'https://serviciosturisticos.sernatur.cl/fotos/g2.jpg',
            'https://serviciosturisticos.sernatur.cl/fotos/g3.jpg',
            'https://serviciosturisticos.sernatur.cl/fotos/logo.png',
        ], $d['fotos']);

        // Una ficha leída antes de terminar de cargar no envía «Cargando...» como clasificación
        $cargando = str_replace('<h5>Cabaña</h5>', '<h5>Cargando...</h5>', $this->html('ficha.html'));
        $this->assertSame('', $p->detalle($cargando, 'https://serviciosturisticos.sernatur.cl/31002-cabanas-el-arrayan')['clasificacion']);
    }

    public function test_optimiza_y_reconoce_duplicados(): void
    {
        $o = new OptimizadorFotos(config('registro.fotos'));
        $a = $o->procesar($this->foto(2400, 1600, 1));
        $this->assertNotNull($a);
        $this->assertSame('RIFF', substr($a['webp'], 0, 4));
        $this->assertSame(1280, $a['ancho']);
        $this->assertLessThanOrEqual(350 * 1024, strlen($a['webp']));
        $b = $o->procesar($this->escalar($this->foto(2400, 1600, 1), 800, 533));
        $this->assertLessThanOrEqual(5, OptimizadorFotos::distancia($a['ahash'], $b['ahash']), 'la misma foto en otro tamaño es duplicada');
        $c = $o->procesar($this->foto(1600, 1200, 7));
        $this->assertGreaterThan(5, OptimizadorFotos::distancia($a['ahash'], $c['ahash']));
        $this->assertNull($o->procesar($this->foto(120, 120, 3)), 'íconos chicos se descartan');
        $gris = imagecreatetruecolor(900, 600);
        imagefill($gris, 0, 0, imagecolorallocate($gris, 200, 200, 200));
        ob_start();
        imagejpeg($gris);
        $this->assertNull($o->procesar(ob_get_clean()), 'imagen vacía se descarta');
    }

    public function test_importa_y_envia_a_alojarse(): void
    {
        config(['registro.web' => true, 'registro.pausa_ms' => 0, 'registro.geocodificar' => false, 'registro.alojarse.secreto' => 'sek', 'registro.tipos' => ['1' => 'Alojamiento'], 'registro.fotos.subir' => true, 'registro.fotos.destino' => 'alojarse']);
        $perfil = $this->foto(1600, 1200, 11);
        $enviados = [];
        $subidas = 0;
        Http::fake(function (Request $r) use ($perfil, &$enviados, &$subidas) {
            $u = $r->url();
            if (str_contains($u, 'alojarse.cl')) {
                $this->assertSame('sek', $r->header('x-cron-secret')[0]);
                if ($r['accion'] === 'subir_foto') {
                    $subidas++;
                    $this->assertSame('RIFF', substr(base64_decode($r['base64']), 0, 4));

                    return Http::response(['url' => "https://base44.app/f/$subidas.webp"]);
                }
                $enviados = array_merge($enviados, $r['items']);

                return Http::response(['resultados' => array_map(fn ($i) => ['id' => $i['id'], 'estado' => 'creado', 'aviso_id' => 'c' . $i['id'], 'entidad' => 'Cabin'], $r['items'])]);
            }
            if (str_contains($u, 'resultado.php')) {
                return Http::response(str_contains($u, 'page=1') ? $this->html('listado.html') : '<html>0 Servicios</html>');
            }
            if (str_contains($u, '/fotos/perfil.jpg') || str_contains($u, '/fotos/g2.jpg')) {
                return Http::response($perfil, 200, ['Content-Type' => 'image/jpeg']); // g2 = misma foto que el perfil
            }
            if (str_contains($u, '/fotos/g1-grande.jpg')) {
                return Http::response($this->foto(1200, 900, 12), 200, ['Content-Type' => 'image/jpeg']);
            }
            if (str_contains($u, '/fotos/g3.jpg')) {
                return Http::response($this->escalar($perfil, 640, 480), 200, ['Content-Type' => 'image/png']); // perfil achicado
            }
            if (str_contains($u, '/fotos/logo.png')) {
                return Http::response($this->foto(150, 60, 5), 200, ['Content-Type' => 'image/png']);
            }
            if (str_contains($u, '25890')) {
                return Http::response('no', 404);
            }

            return Http::response($this->html('ficha.html'));
        });

        $this->artisan('registro:importar')->assertSuccessful();

        $this->assertSame(2, DB::table('registro_fichas')->count());
        $this->assertSame('no_encontrada', DB::table('registro_fichas')->where('registro_id', '25890')->value('estado'));
        $this->assertCount(1, $enviados);
        $i = $enviados[0];
        $this->assertSame('31002', $i['id']);
        $this->assertSame('1', $i['tipo']);
        $this->assertSame(['https://base44.app/f/1.webp', 'https://base44.app/f/2.webp'], $i['fotos'], 'perfil + g1; g2 y g3 son la misma foto, el logo y "sin foto" se descartan');
        $this->assertSame(2, $subidas);
        $this->assertTrue($i['fotos_completas']);
        $this->assertArrayNotHasKey('web', $i, 'el sitio web no se importa');
        $ficha = DB::table('registro_fichas')->where('registro_id', '31002')->first();
        $this->assertSame('creado', $ficha->estado);
        $this->assertSame('c31002', $ficha->aviso_id);
        $this->assertSame(2, (int) $ficha->fotos);
        $this->assertSame(0, DB::table('registro_fichas')->whereNotNull('error')->count());

        // Otra noche: la ficha recién enviada no se vuelve a leer ni a subir
        $enviados = [];
        $this->artisan('registro:importar')->assertSuccessful();
        $this->assertSame([], $enviados);
        $this->assertSame(2, $subidas);
    }

    public function test_fotos_quedan_en_hostinger_sin_subirlas_a_base44(): void
    {
        $dir = sys_get_temp_dir() . '/fotos-' . uniqid();
        config(['registro.web' => true, 'registro.pausa_ms' => 0, 'registro.geocodificar' => false, 'registro.alojarse.secreto' => 'sek', 'registro.tipos' => ['1' => 'Alojamiento'],
            'registro.fotos.subir' => true, 'registro.fotos.destino' => 'hostinger', 'registro.fotos.dir' => $dir, 'registro.fotos.url' => 'https://fotos.localtur.com/registro']);
        $perfil = $this->foto(1600, 1200, 11);
        $enviados = [];
        Http::fake(function (Request $r) use ($perfil, &$enviados) {
            $u = $r->url();
            if (str_contains($u, 'alojarse.cl')) {
                $this->assertNotSame('subir_foto', $r['accion'], 'con destino hostinger no se sube nada a Base44');
                $enviados = array_merge($enviados, $r['items']);

                return Http::response(['resultados' => array_map(fn ($i) => ['id' => $i['id'], 'estado' => 'creado', 'aviso_id' => 'c' . $i['id'], 'entidad' => 'Cabin'], $r['items'])]);
            }
            if (str_contains($u, 'resultado.php')) {
                return Http::response(str_contains($u, 'page=1') ? $this->html('listado.html') : '<html>0 Servicios</html>');
            }
            if (str_contains($u, '/fotos/perfil.jpg') || str_contains($u, '/fotos/g2.jpg')) {
                return Http::response($perfil, 200, ['Content-Type' => 'image/jpeg']);
            }
            if (str_contains($u, '/fotos/g1-grande.jpg')) {
                return Http::response($this->foto(1200, 900, 12), 200, ['Content-Type' => 'image/jpeg']);
            }
            if (str_contains($u, '/fotos/')) {
                return Http::response('no', 404);
            }
            if (str_contains($u, '25890')) {
                return Http::response('no', 404);
            }

            return Http::response($this->html('ficha.html'));
        });

        $this->artisan('registro:importar')->assertSuccessful();

        $this->assertCount(1, $enviados);
        $fotos = $enviados[0]['fotos'];
        $this->assertCount(2, $fotos);
        foreach ($fotos as $url) {
            $this->assertMatchesRegularExpression('#^https://fotos\.localtur\.com/registro/[0-9a-f]{2}/cabanas-el-arrayan-[0-9a-f]{10}\.webp$#', $url);
            $archivo = $dir . substr($url, strlen('https://fotos.localtur.com/registro'));
            $this->assertFileExists($archivo);
            $this->assertSame('RIFF', substr(file_get_contents($archivo), 0, 4));
        }
        $this->assertSame($fotos, DB::table('registro_fotos')->whereNotNull('url')->orderBy('id')->pluck('url')->all());
    }

    public function test_sin_subir_fotos_envia_sin_fotos_y_luego_reencola(): void
    {
        config(['registro.web' => true, 'registro.pausa_ms' => 0, 'registro.geocodificar' => false, 'registro.alojarse.secreto' => 'sek', 'registro.tipos' => ['1' => 'Alojamiento'], 'registro.fotos.subir' => false]);
        $enviados = [];
        Http::fake(function (Request $r) use (&$enviados) {
            $u = $r->url();
            if (str_contains($u, 'alojarse.cl')) {
                $this->assertNotSame('subir_foto', $r['accion'], 'no debe subir fotos');
                $enviados = array_merge($enviados, $r['items']);

                return Http::response(['resultados' => array_map(fn ($i) => ['id' => $i['id'], 'estado' => 'creado', 'aviso_id' => 'c' . $i['id'], 'entidad' => 'Cabin'], $r['items'])]);
            }
            if (str_contains($u, 'resultado.php')) {
                return Http::response(str_contains($u, 'page=1') ? $this->html('listado.html') : '<html>0 Servicios</html>');
            }
            if (str_contains($u, '/fotos/')) {
                $this->fail('no debe descargar fotos');
            }
            if (str_contains($u, '25890')) {
                return Http::response('no', 404);
            }

            return Http::response($this->html('ficha.html'));
        });

        $this->artisan('registro:importar')->assertSuccessful();
        $this->assertCount(1, $enviados);
        $this->assertSame([], $enviados[0]['fotos']);
        $this->assertFalse($enviados[0]['fotos_completas'], 'incompletas: alojarse no borra fotos que ya tenga');

        $this->artisan('registro:importar', ['--reencolar-fotos' => true])->assertSuccessful();
        $this->assertSame('pendiente', DB::table('registro_fichas')->where('registro_id', '31002')->value('estado'));
    }

    public function test_limite_de_base44_no_marca_error_ni_suma_intentos(): void
    {
        config(['registro.web' => true, 'registro.pausa_ms' => 0, 'registro.geocodificar' => false, 'registro.alojarse.secreto' => 'sek', 'registro.tipos' => ['1' => 'Alojamiento'],
            'registro.fotos.subir' => false, 'registro.alojarse.espera_max_s' => 0, 'registro.alojarse.pausa_lote_s' => 0]);
        $limite = 'Rate limit exceeded: entity_list allows 140 requests per 60s for each caller of this app. Retry after 47s.';
        $llamadas = 0;
        Http::fake(function (Request $r) use ($limite, &$llamadas) {
            $u = $r->url();
            if (str_contains($u, 'alojarse.cl')) {
                $llamadas++;

                return Http::response(['resultados' => array_map(fn ($i) => ['id' => $i['id'], 'estado' => 'error', 'error' => $limite], $r['items'])]);
            }
            if (str_contains($u, 'resultado.php')) {
                return Http::response(str_contains($u, 'page=1') ? $this->html('listado.html') : '<html>0 Servicios</html>');
            }
            if (str_contains($u, '25890')) {
                return Http::response('no', 404);
            }

            return Http::response($this->html('ficha.html'));
        });

        $this->artisan('registro:importar')->assertSuccessful();
        $this->assertSame(1, $llamadas);
        $f = DB::table('registro_fichas')->where('registro_id', '31002')->first();
        $this->assertSame('pendiente', $f->estado, 'sigue en cola');
        $this->assertSame(0, (int) $f->intentos, 'el límite no cuenta como intento');
        $this->assertNull($f->error);
    }

    public function test_reencolar_fichas_que_fallaron_por_el_limite(): void
    {
        $fila = fn (string $id, string $error, int $intentos) => ['registro_id' => $id, 'tipo' => '1', 'url' => "https://x.cl/$id-a", 'estado' => 'error', 'error' => $error, 'intentos' => $intentos, 'created_at' => now(), 'updated_at' => now()];
        DB::table('registro_fichas')->insert([
            $fila('1', 'Rate limit exceeded: entity_list allows 140 requests per 60s. Retry after 47s.', 5),
            $fila('2', 'La ficha respondió 500', 2),
        ]);
        $this->artisan('registro:importar', ['--reencolar-limite' => true])->assertSuccessful();
        $a = DB::table('registro_fichas')->where('registro_id', '1')->first();
        $this->assertSame(['pendiente', 0, null], [$a->estado, (int) $a->intentos, $a->error]);
        $b = DB::table('registro_fichas')->where('registro_id', '2')->first();
        $this->assertSame(['error', 2], [$b->estado, (int) $b->intentos], 'los otros errores no se tocan');
    }

    public function test_sin_conexion_con_el_registro_no_marca_errores(): void
    {
        config(['registro.web' => true, 'registro.pausa_ms' => 0, 'registro.geocodificar' => false, 'registro.alojarse.secreto' => 'sek', 'registro.tipos' => ['1' => 'Alojamiento']]);
        $fila = fn (string $id, string $estado, ?string $error, int $intentos) => ['registro_id' => $id, 'tipo' => '1', 'url' => "https://serviciosturisticos.sernatur.cl/$id-a", 'estado' => $estado, 'error' => $error, 'intentos' => $intentos, 'created_at' => now(), 'updated_at' => now()];
        DB::table('registro_fichas')->insert([$fila('1', 'pendiente', null, 0), $fila('2', 'error', 'La ficha respondió 0', 5)]);
        $alojarse = 0;
        Http::fake(function (Request $r) use (&$alojarse) {
            if (str_contains($r->url(), 'alojarse.cl')) {
                $alojarse++;

                return Http::response(['resultados' => []]);
            }
            throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Connection timed out');
        });

        $this->artisan('registro:importar')->expectsOutputToContain('no responde')->assertSuccessful();
        $this->assertSame(0, $alojarse);
        $a = DB::table('registro_fichas')->where('registro_id', '1')->first();
        $this->assertSame(['pendiente', 0], [$a->estado, (int) $a->intentos], 'la ficha sigue en cola, sin intento');
        $this->assertSame('error', DB::table('registro_fichas')->where('registro_id', '2')->value('estado'), 'mientras no hay conexión no se toca');
    }

    public function test_al_volver_la_conexion_reencola_las_que_fallaron_por_ella(): void
    {
        config(['registro.web' => true, 'registro.pausa_ms' => 0, 'registro.geocodificar' => false, 'registro.tipos' => ['1' => 'Alojamiento']]);
        $fila = fn (string $id, string $error, int $intentos) => ['registro_id' => $id, 'tipo' => '1', 'url' => "https://serviciosturisticos.sernatur.cl/$id-a", 'estado' => 'error', 'error' => $error, 'intentos' => $intentos, 'created_at' => now(), 'updated_at' => now()];
        DB::table('registro_fichas')->insert([$fila('1', 'La ficha respondió 0', 5), $fila('2', 'La ficha respondió 500', 5)]);
        Http::fake(fn (Request $r) => str_contains($r->url(), 'resultado.php') ? Http::response('<html>0 Servicios</html>') : Http::response('<html>ok</html>'));

        $this->artisan('registro:importar', ['--solo-listado' => true])->assertSuccessful();
        $a = DB::table('registro_fichas')->where('registro_id', '1')->first();
        $this->assertSame(['pendiente', 0, null], [$a->estado, (int) $a->intentos, $a->error]);
        $this->assertSame('error', DB::table('registro_fichas')->where('registro_id', '2')->value('estado'), 'los otros errores no se tocan');
    }

    /** Planilla xlsx como la descargable del registro (hoja de notas primero y encabezados con espacios). */
    private function planillaXlsx(array $filas): string
    {
        $ruta = sys_get_temp_dir() . '/planilla-' . uniqid() . '.xlsx';
        $w = new \OpenSpout\Writer\XLSX\Writer();
        $w->openToFile($ruta);
        $w->getCurrentSheet()->setName('Notas');
        $w->addRow(\OpenSpout\Common\Entity\Row::fromValues(['Notas del registro']));
        $w->addNewSheetAndMakeItCurrent()->setName('Registro Público Descargable');
        $w->addRow(\OpenSpout\Common\Entity\Row::fromValues(['N°', 'Rut ', 'Región  ', 'Comuna  ', 'Localidad  ', 'Dirección ', 'Número de Registro  ', 'Tipo de Servicio ', 'Clase', 'Nombre Comercial ', 'Teléfono  ', 'EMAIL ', 'Vigencia ', 'Fecha Registro  ']));
        foreach ($filas as $i => $f) {
            $w->addRow(\OpenSpout\Common\Entity\Row::fromValues([(string) ($i + 1), 'Dato Protegido', ...$f]));
        }
        $w->close();

        return $ruta;
    }

    public function test_planilla_se_carga_deduplica_y_se_envia_sin_el_sitio_del_registro(): void
    {
        config(['registro.web' => false, 'registro.pausa_ms' => 0, 'registro.geocodificar' => false, 'registro.alojarse.secreto' => 'sek', 'registro.alojarse.pausa_lote_s' => 0]);
        DB::table('registro_fichas')->insert([
            ['registro_id' => '26624', 'tipo' => '1', 'url' => 'https://serviciosturisticos.sernatur.cl/26624-cabanas-pukelahue', 'estado' => 'pendiente', 'created_at' => now(), 'updated_at' => now()],
            ['registro_id' => '30001', 'tipo' => '2', 'url' => 'https://serviciosturisticos.sernatur.cl/30001-restaurant-vistamar', 'estado' => 'creado', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $ar = 'Región de La Araucanía';
        $ruta = $this->planillaXlsx([
            [$ar, 'Curacautin', 'Curacautin (p)', 'Camino 1', '44377', 'Alojamiento turístico', 'Cabañas', 'CABAÑAS PUKELAHUE', '(56) 452222222', 'pukelahue@x.cl', 'Vigente', '2015-01-01'],
            ['Región del Maule', 'Molina', 'Molina', 'Ruta 5', '14028', 'Alojamiento turístico', 'Cabañas', 'CABAÑAS LOS QUILLAYES', '0', 'Dato protegido', 'No Vigente', '2012-03-01'],
            ['Región del Maule', 'Molina', 'Molina', 'Ruta 5', '64607', 'Alojamiento turístico', 'Cabañas', 'Cabaña los Quillayes', '(56) 75111111', 'quillayes@x.cl', 'No Vigente', '2020-05-01'],
            [$ar, 'Pucón', 'Pucón', '', '5', 'Guías de Turismo', 'Guía local', 'Juan Pérez', 'Dato Protegido', 'Dato protegido', 'Vigente', '2019-01-01'],
            [$ar, 'Temuco', 'Temuco', '', '6', 'Transporte de pasajeros por vía aérea', 'Aerotaxi', 'Aerotaxi Sur', '', '', 'Vigente', '2019-01-01'],
            ['Región de Magallanes', 'Punta Arenas', 'Punta Arenas', '', '14118', 'Restaurantes y similares', 'Restaurante', 'RESTAURANT VISTAMAR', '', '', 'No Vigente', '2014-01-01'],
        ]);

        $this->artisan('registro:importar', ['--cargar-planilla' => $ruta])->assertSuccessful();
        $estado = DB::table('registro_planilla')->pluck('estado', 'numero')->all();
        $this->assertSame(['44377' => 'pendiente', '14028' => 'duplicado', '64607' => 'pendiente', '5' => 'pendiente', '6' => 'excluido', '14118' => 'en_web'], $estado);
        $this->assertSame('26624', DB::table('registro_planilla')->where('numero', '44377')->value('web_id'), 'emparejada con su ficha web por tipo y nombre');
        $this->assertNull(DB::table('registro_planilla')->where('numero', '5')->value('telefono'), '«Dato protegido» queda vacío');

        $enviados = [];
        Http::fake(function (Request $r) use (&$enviados) {
            if (str_contains($r->url(), 'alojarse.cl')) {
                $enviados = array_merge($enviados, $r['items']);

                return Http::response(['resultados' => array_map(fn ($i) => ['id' => $i['id'], 'estado' => 'creado', 'aviso_id' => 'a' . $i['id'], 'entidad' => 'Cabin'], $r['items'])]);
            }
            $this->fail('con el sitio apagado no se pide nada al registro: ' . $r->url());
        });
        $this->artisan('registro:importar')->assertSuccessful();

        $porId = array_column($enviados, null, 'id');
        $this->assertEqualsCanonicalizing(['26624', 'P64607', 'P5'], array_keys($porId));
        $this->assertSame('44377', $porId['26624']['numero']);
        $this->assertSame('https://serviciosturisticos.sernatur.cl/26624-cabanas-pukelahue', $porId['26624']['url']);
        $this->assertSame(['Curacautin', 'pukelahue@x.cl', true, [], false], [$porId['26624']['localidad'], $porId['26624']['email'], $porId['26624']['vigente'], $porId['26624']['fotos'], $porId['26624']['fotos_completas']]);
        $this->assertFalse($porId['P64607']['vigente']);
        $f = DB::table('registro_planilla')->where('numero', '64607')->first();
        $this->assertSame(['enviado', 'aP64607', null, null], [$f->estado, $f->aviso_id, $f->telefono, $f->email], 'el contacto no se conserva después de enviarlo');

        // La misma planilla otra vez: nada cambia ni se reenvía
        $this->artisan('registro:importar', ['--cargar-planilla' => $ruta])->expectsOutputToContain('0 nuevas, 0 con cambios')->assertSuccessful();
        $this->assertSame('enviado', DB::table('registro_planilla')->where('numero', '64607')->value('estado'));
        @unlink($ruta);
    }

    public function test_baja_pedida_por_el_negocio_no_se_carga_ni_se_envia(): void
    {
        config(['registro.web' => false, 'registro.pausa_ms' => 0, 'registro.geocodificar' => false, 'registro.alojarse.secreto' => 'sek', 'registro.alojarse.pausa_lote_s' => 0]);
        $fila = fn ($n, $nombre) => ['Región Metropolitana', 'Las Condes', 'Metropolitana', 'Puerta del Sol 80', $n, 'Agencia de viajes', 'Emisiva', $nombre, '2 3378 0400', 'front@x.cl', 'Vigente', '2024-02-20'];
        // Baja antes de cargar la planilla: queda la marca
        $this->postJson('/registro-panel', ['accion' => 'baja', 'numero' => '78710'], ['x-cron-secret' => 'sek'])->assertOk()->assertJson(['ok' => true, 'estaba' => false]);
        $ruta = $this->planillaXlsx([$fila('78710', 'RESERVANDO'), $fila('11111', 'OTRA AGENCIA')]);
        $this->artisan('registro:importar', ['--cargar-planilla' => $ruta])->assertSuccessful();
        $b = DB::table('registro_planilla')->where('numero', '78710')->first();
        $this->assertSame(['baja', '', null], [$b->estado, $b->nombre, $b->telefono], 'la fila dada de baja no se vuelve a cargar');
        // Baja después de cargar: se borran los datos de contacto
        $r = $this->postJson('/registro-panel', ['accion' => 'baja', 'numero' => '11111'], ['x-cron-secret' => 'sek'])->assertOk();
        $r->assertJson(['estaba' => true, 'estado_anterior' => 'pendiente']);
        $o = DB::table('registro_planilla')->where('numero', '11111')->first();
        $this->assertSame(['baja', null, null], [$o->estado, $o->telefono, $o->email]);
        $enviados = [];
        Http::fake(function (Request $r) use (&$enviados) {
            $enviados = array_merge($enviados, $r['items'] ?? []);

            return Http::response(['resultados' => []]);
        });
        $this->artisan('registro:importar')->assertSuccessful();
        $this->assertSame([], $enviados, 'nada de lo dado de baja se envía');
        // Otra planilla con datos cambiados: siguen de baja
        $ruta2 = $this->planillaXlsx([$fila('78710', 'RESERVANDO SPA'), $fila('11111', 'OTRA AGENCIA 2')]);
        $this->artisan('registro:importar', ['--cargar-planilla' => $ruta2])->assertSuccessful();
        $this->assertSame(['78710' => 'baja', '11111' => 'baja'], DB::table('registro_planilla')->pluck('estado', 'numero')->all());
        @unlink($ruta);
        @unlink($ruta2);
    }

    public function test_sin_secreto_no_envia(): void
    {
        config(['registro.alojarse.secreto' => null]);
        Http::fake(['serviciosturisticos.sernatur.cl/*' => Http::response('ok')]);
        $this->expectException(\RuntimeException::class);
        $this->artisan('registro:importar', ['--probar' => true]);
    }
}
