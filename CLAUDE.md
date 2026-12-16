# localtur — notas para retomar el trabajo

Prototipo del sistema nuevo de **LocalTur.com** (América Latina) y **alojarse.cl** (Chile), mismo código.
Estado al 2026-11-06: pausado para trabajar en alojarse.cl. Respuestas al usuario siempre en español.

## Stack y despliegue
- Laravel 12 + Filament 3.3 + PHP 8.3 + MySQL (Hostinger Cloud Startup, cuenta u223144618).
- En el entorno de Claude **no hay acceso a Packagist**: composer corre solo en GitHub Actions.
- `.github/workflows/ci.yml`: en cada push a `main` instala, migra, importa la muestra, corre `php artisan test`,
  escribe `informe.txt` en la rama **`ci-report`** y, si todo pasa, publica la rama **`deploy`** (código + vendor/).
  Leer el resultado: `git fetch -f origin ci-report:refs/remotes/origin/ci-report && git show origin/ci-report:informe.txt`.
- Hostinger despliega `deploy` automáticamente en `~/domains/staging.localtur.com/public_html` (raíz con `.htaccess` → `public/`).
- Después de un despliegue con migraciones, el usuario corre por SSH (`ssh -p 65002 u223144618@82.197.85.205`, PowerShell permite pegar):
  `cd ~/domains/staging.localtur.com/public_html && php artisan migrate --force`. El CLI usa PHP 8.3 vía alias en `~/.bashrc`.
- `.env` del servidor lo edita el usuario (nunca pedir contraseñas por chat). Respaldo en `~/staging-localtur.env`.
- Correo: SMTP Hostinger `no.responder@localtur.com` (smtps 465). Prueba: `php artisan localtur:probar-correo correo@x`.
- Ver en local sin composer: `git worktree add <dir> origin/deploy` (trae vendor/, sin dev deps) y copiar el código encima.

## Decisión 2026-11-07 (reemplaza lo de abajo sobre Chile)
- localtur.com será un **clon de la nueva versión de alojarse.cl** (la que se reconstruye en Base44 según el Canvas).
- localtur.com **no incluye Chile** (evita confusión y avisos dobles): quitar `cl` y el reparto Metropolitana/resto.
- Retomar localtur recién cuando la nueva alojarse.cl esté terminada.
- 2026-11-09: al terminar el Canvas en alojarse.cl se hace una copia completa para localtur.com y se adapta con la portada
  propuesta: tarjetas por localidad con botones Alojar / Comer / Qué hacer / Comercio / Servicios (al usuario le pareció más funcional).

## Importador del registro de prestadores → alojarse.cl (2026-11-09)
- `php artisan registro:importar` (App\Registro\*, config/registro.php). Programado en tandas cada 10 min de 01:00 a 06:50 Chile (routes/console.php, log storage/logs/registro.log);
  en Hostinger hace falta un cron cada minuto con `php artisan schedule:run`. **Configurado el 2026-12-16** en hPanel → Avanzado →
  Cron Jobs, tipo Personalizado, `* * * * *`: `/opt/alt/php83/usr/bin/php /home/u223144618/domains/staging.localtur.com/public_html/artisan schedule:run >> …/storage/logs/cron.log 2>&1`.
  Ojo: hPanel no ejecuta comandos que empiezan con `cd …`, y `/usr/bin/php` es PHP 8.2 (no hay alias). La salida se ve en «Ver resultado»;
  la prueba de que corre es «Última ejecución» en el panel. `crontab -l` no muestra las tareas de hPanel.
- Recorre todos los tipos menos aéreo (6) y ferroviario (8), lee fichas por partes (1.500/noche), fotos ≤6 en WebP (REGISTRO_FOTOS_MAX; antes 10)
  (descarta sin-foto, genéricas repetidas, íconos y duplicados por aHash) y envía a Base44 `importarRegistro` con
  `x-cron-secret` = CRON_SECRET de Base44 (`ALOJARSE_CRON_SECRET` en .env). Opciones: --probar, --ficha=ID --simular, --tipo=.
- Subida de fotos APAGADA por defecto: `REGISTRO_SUBIR_FOTOS=true` en .env la activa;
  luego `php artisan registro:importar --reencolar-fotos` vuelve a poner en cola los avisos enviados sin fotos.
- 2026-12-06: las fotos quedan **en Hostinger**, no en Base44 (`REGISTRO_FOTOS_DESTINO=hostinger`, por defecto; App\Registro\AlmacenFotos):
  WebP en `REGISTRO_FOTOS_DIR` (por defecto storage/app/public/registro) servidas en `REGISTRO_FOTOS_URL` (https; por defecto
  APP_URL/storage/registro). Recomendado: subdominio fotos.localtur.com → `~/domains/fotos.localtur.com/public_html`, con
  `REGISTRO_FOTOS_DIR=/home/u223144618/domains/fotos.localtur.com/public_html/registro` y `REGISTRO_FOTOS_URL=https://fotos.localtur.com/registro`.
  `php artisan registro:importar --probar` guarda una foto de prueba y comprueba que se ve desde internet. alojarse.cl solo guarda la URL.
  `REGISTRO_FOTOS_DESTINO=alojarse` vuelve a subirlas a Base44 (~1 crédito por foto).
- 2026-12-06: **panel en el admin de alojarse.cl** (sin SSH): `POST /registro-panel` (RegistroPanelController, header `x-cron-secret` =
  ALOJARSE_CRON_SECRET, sin CSRF) devuelve estado (fichas por estado, en cola, fotos en Hostinger/Base44, espacio usado cada 30 min,
  disco libre, avance de listados, últimas 60 líneas de registro.log) y corre `probar`, `reencolar_fotos`, `reencolar_limite`.
  Lo llama la función `importadorRegistro` de Base44 (solo admin) → Admin → Herramientas SEO → «Importador del registro».
- 2026-12-12: **la vigencia del registro es solo informativa** (decisión del dueño: alojarse.cl no es autoridad). alojarse crea y publica también las fichas «no vigentes» y guarda `registro_vigente` en el aviso. `php artisan registro:importar --reencolar-no-vigentes` (o el botón del panel, acción `reencolar_no_vigentes`) vuelve a poner en cola las que antes quedaron como `no_vigente`.
- 2026-12-14: **sin conexión con el registro** (desde el 7-dic el sitio del registro no respondía desde Hostinger: «respuesta 0» en todo).
  Cada pasada prueba primero el registro (`registroResponde`); si no responde, no toca ninguna ficha y sigue en la próxima tanda.
  Un corte a mitad de pasada (`RegistroSinConexion`) deja la ficha en cola sin sumar intento. Cuando vuelve, las fichas con error
  «La ficha respondió 0» vuelven solas a la cola. `--probar` (botón del panel) muestra también si el registro responde.
- 2026-12-14: **planilla descargable del registro** (portal de servicios turísticos → Recursos, «Registro público descargable»,
  xlsx ~45.600 filas, 20 MB; personas naturales vienen como «Dato protegido»). Se sube al servidor como
  `storage/app/private/registro-planilla.xlsx` (REGISTRO_PLANILLA) y cada tanda la carga sola si el archivo cambió (~3 min), o a mano
  `--cargar-planilla=ruta`. Tabla `registro_planilla` (App\Registro\Planilla). El «Número de Registro» NO es el ID de la ficha web:
  se empareja por tipo + nombre (slug de la URL) si es único → se envía con el ID web; si no, con ID `P<número>` y `numero`.
  Duplicados del mismo negocio (grupo + nombre sin plurales + comuna) → solo la fila vigente y más reciente. Las ya copiadas
  desde la web → `en_web`. Se envía sin fotos (`fotos_completas=false`) ni coordenadas, primero alojamientos y guías al final;
  teléfono y correo se borran de la tabla al enviarse. alojarse.cl guarda `registro_numero` y no reemplaza un ID web por uno «P».
  **Decisión del dueño (2026-12-14): no se usa el sitio web del registro** (`registro.web` = REGISTRO_LEER_WEB, por defecto false):
  las tandas solo cargan y envían la planilla; los avisos sin fotos usan las ilustraciones propias. Las fichas web ya leídas
  (registro_fichas) sirven solo para emparejar IDs.
- 2026-12-15: **bajas pedidas por el negocio**: panel `accion: 'baja'` con `numero` → la fila de `registro_planilla` queda en
  estado `baja`, sin teléfono/correo/dirección, y `cargarPlanilla` la salta aunque cambie el archivo (si no existía, se crea la marca).
  Lo llama `importadorRegistro` de alojarse (Admin → Importador del registro → «Baja pedida por el negocio»). Primer caso: N° 78710.
- Las fotos NO se atribuyen a SERNATUR: son del negocio, publicadas en su inscripción. Sin fotos → ilustraciones propias.
- Tablas de control: registro_fichas, registro_fotos, registro_geocodigos (OSM Nominatim, 1/s), registro_listados.

## Marcas y países
- `config/marca.php`: `localtur` (multipaís, hosts localtur.com y staging.localtur.com) y `alojarse` (`pais_fijo` cl,
  hosts alojarse.cl y prueba-alojarse.localtur.com — subdominio aún por crear). Alias `www.` redirigen 301.
- Reparto de Chile: localtur `/cl` = solo región `metropolitana-de-santiago`; alojarse = todas menos esa. Otros países: todo.
- `config/paises.php`: cl, pe, co, mx con colores, moneda, prefijo, id fiscal, nombres de división, destinos. Pagos: solo Mercado Pago y PayPal.
- URLs: alojarse `/{categoria}/{localidad}/{aviso}`; localtur `/{pais}/{categoria}/{localidad}/{aviso}`; `/` en localtur = elegir país.
- Generar enlaces siempre con `App\Support\Pais::ruta()` (o `rutaParaRegion()` cuando el aviso puede ser de otra marca).
- `ResolverPais` fija marca/país por petición y recuerda el último país en sesión (páginas de cuenta).

## Datos
- Tablas: paises → regiones → comunas → localidades → avisos (+ `avisos_privados` con RUT/teléfonos del registro, nunca públicos).
- Semilla SERNATUR (5.002 filas, datos ~2012–2017): `php artisan localtur:importar-semilla [--comuna=] [--simular]`,
  CSV en `storage/app/private/` (no van al repo: datos personales). Idempotente; no pisa avisos activados.
- Fotos: máx. 10 por aviso, disco `public`, `App\Support\Fotos` (≤1600 px, WebP). Sin fotos: ilustraciones del usuario en
  `public/img/referenciales/*.webp` (4 al azar en la ficha) y fallback SVG `App\Support\Ilustracion`.

## Cuentas
- `/registro`, `/ingresar`, `/olvide-mi-clave`, `/cuenta` (mis avisos), `/cuenta/reclamar/{aviso}` ("¿Es tu negocio?"),
  `/cuenta/avisos/nuevo`, `/cuenta/avisos/{aviso}/editar`. Panel `/admin` solo rol admin/moderador (`php artisan localtur:admin email`).
- Reclamos se aprueban en Filament → Solicitudes; correos `ReclamoRecibido` (a `MAIL_EQUIPO`) y `ReclamoResuelto`.

## Pendiente
1. Planes de pago (Mercado Pago y PayPal): tramos por categoría/tamaño, descuentos fundador/comuna pequeña, aviso básico permanente.
2. Directorio de Administradores, alianzas, consulta múltiple, gastos y resultados, asistente IA (diseños en el Canvas del proyecto).
3. Migrar contenido de Base44 (usuarios, fotos, cuentas pagadas, blog, avisos) y pasar alojarse.cl a este sistema.
4. Hacer privado el repositorio GitHub.
