<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Filas de la planilla descargable del registro (2026-12-14): reemplaza la lectura ficha por ficha mientras el sitio
        // del registro no responde desde Hostinger. Teléfono y correo se guardan solo hasta enviarlos a alojarse (después se borran).
        Schema::create('registro_planilla', function (Blueprint $t) {
            $t->id();
            $t->string('numero', 20)->unique();          // «Número de Registro» (no es el ID de la ficha web)
            $t->string('tipo', 4)->index();              // código tipo_servicio (config registro.tipos)
            $t->string('nombre', 200);
            $t->string('clase', 150)->nullable();
            $t->string('region', 100)->nullable();
            $t->string('comuna', 100)->nullable();
            $t->string('localidad', 100)->nullable();
            $t->string('direccion', 250)->nullable();
            $t->string('telefono', 60)->nullable();
            $t->string('email', 160)->nullable();
            $t->boolean('vigente')->nullable();
            $t->date('fecha_registro')->nullable();
            $t->string('web_id', 20)->nullable()->index(); // ID de la ficha web, si se pudo emparejar por tipo y nombre
            $t->string('huella', 40)->nullable();          // sha1 de los datos de la fila (para no reenviar lo mismo)
            $t->string('enviada_huella', 40)->nullable();
            $t->string('estado', 20)->default('pendiente')->index(); // pendiente, enviado, duplicado, en_web, excluido, error
            $t->string('entidad', 30)->nullable();
            $t->string('aviso_id', 40)->nullable();
            $t->unsignedSmallInteger('intentos')->default(0);
            $t->string('error', 250)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('registro_planilla');
    }
};
