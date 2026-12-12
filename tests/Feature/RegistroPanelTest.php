<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RegistroPanelTest extends TestCase
{
    use RefreshDatabase;

    private function fichas(): void
    {
        $ahora = now();
        DB::table('registro_fichas')->insert([
            ['registro_id' => '1', 'tipo' => '1', 'url' => 'u1', 'estado' => 'creado', 'fotos' => 3, 'created_at' => $ahora, 'updated_at' => $ahora],
            ['registro_id' => '2', 'tipo' => '1', 'url' => 'u2', 'estado' => 'creado', 'fotos' => 0, 'created_at' => $ahora, 'updated_at' => $ahora],
            ['registro_id' => '3', 'tipo' => '2', 'url' => 'u3', 'estado' => 'pendiente', 'fotos' => 0, 'created_at' => $ahora, 'updated_at' => $ahora],
        ]);
    }

    public function test_sin_secreto_responde_403(): void
    {
        config(['registro.alojarse.secreto' => 'sek']);
        $this->postJson('/registro-panel', ['accion' => 'estado'])->assertStatus(403);
        $this->postJson('/registro-panel', ['accion' => 'estado'], ['x-cron-secret' => 'otro'])->assertStatus(403);
    }

    public function test_estado_y_reencolar_fotos(): void
    {
        $dir = sys_get_temp_dir() . '/panel-' . uniqid();
        config(['registro.alojarse.secreto' => 'sek', 'registro.fotos.dir' => $dir, 'registro.fotos.url' => 'https://fotos.localtur.com/registro']);
        $this->fichas();
        DB::table('registro_fotos')->insert(['sha1' => str_repeat('a', 40), 'url' => 'https://fotos.localtur.com/registro/aa/x.webp', 'created_at' => now(), 'updated_at' => now()]);

        $r = $this->postJson('/registro-panel', ['accion' => 'estado'], ['x-cron-secret' => 'sek'])->assertOk();
        $this->assertSame(3, $r->json('fichas.total'));
        $this->assertSame(1, $r->json('fichas.con_fotos'));
        $this->assertSame(1, $r->json('fichas.en_cola'));
        $this->assertSame(1, $r->json('fotos.en_hostinger'));
        $this->assertSame(0, $r->json('fotos.espacio.archivos'));

        $r = $this->postJson('/registro-panel', ['accion' => 'reencolar_fotos'], ['x-cron-secret' => 'sek'])->assertOk();
        $this->assertStringContainsString('1 avisos sin fotos', $r->json('salida'));
        $this->assertSame('pendiente', DB::table('registro_fichas')->where('registro_id', '2')->value('estado'));

        $this->postJson('/registro-panel', ['accion' => 'borrar_todo'], ['x-cron-secret' => 'sek'])->assertStatus(400);
    }

    public function test_reencolar_no_vigentes(): void
    {
        config(['registro.alojarse.secreto' => 'sek']);
        $ahora = now();
        DB::table('registro_fichas')->insert([
            ['registro_id' => '10', 'tipo' => '1', 'url' => 'u10', 'estado' => 'no_vigente', 'huella' => 'abc', 'fotos' => 0, 'created_at' => $ahora, 'updated_at' => $ahora],
            ['registro_id' => '11', 'tipo' => '1', 'url' => 'u11', 'estado' => 'creado', 'huella' => 'def', 'fotos' => 0, 'created_at' => $ahora, 'updated_at' => $ahora],
        ]);
        $r = $this->postJson('/registro-panel', ['accion' => 'reencolar_no_vigentes'], ['x-cron-secret' => 'sek'])->assertOk();
        $this->assertStringContainsString('1 fichas', $r->json('salida'));
        $this->assertSame('pendiente', DB::table('registro_fichas')->where('registro_id', '10')->value('estado'));
        $this->assertNull(DB::table('registro_fichas')->where('registro_id', '10')->value('huella'));
        $this->assertSame('creado', DB::table('registro_fichas')->where('registro_id', '11')->value('estado'));
    }
}
