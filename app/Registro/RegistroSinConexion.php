<?php

namespace App\Registro;

/**
 * El registro público no responde (sin conexión, tiempo agotado, DNS). No es culpa de la ficha: no se marca con error
 * ni se le suma un intento; la pasada se detiene y se reintenta en la próxima tanda (2026-12-14).
 */
final class RegistroSinConexion extends \RuntimeException
{
}
