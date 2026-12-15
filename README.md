# OMNIA: backend (Royal Backend)

API REST de OMNIA, sistema de gestión institucional y educativa. Laravel 12 y PHP 8.2+, con sesión JWT en cookie
httpOnly y una base de datos por colegio. La consume
[`frontend-New_S.A.M.I`](https://github.com/Jhoni-dev/frontend-New_S.A.M.I).

## Arrancar en local con el lanzador (recomendado)

El [lanzador de OMNIA](https://github.com/Jhoni-dev/lanzadores/tree/main/omnia) (Windows 10 u 11) revisa el equipo,
instala las dependencias, crea los `.env` que falten y abre en una sola ventana esta API, la cola y el frontend.

1. Descarga `OMNIA.zip` de la versión más reciente en
   [Releases](https://github.com/Jhoni-dev/lanzadores/releases?q=omnia) (etiquetas `omnia-v…`) y extráelo completo
   (clic derecho → *Extraer todo*) donde quieras, fuera de este proyecto.
2. Enciende MariaDB (en XAMPP, *MySQL*) y abre `arrancar.cmd` con doble clic. Windows puede
   avisar de que viene de internet: comprueba que lo descargaste de ese repositorio.
3. La primera vez, elige **M** (manual) e indica las carpetas de este repositorio y del frontend, o **A** (automática)
   para que descargue los dos.
4. Si avisa de que falta la base, sigue [Base de datos](#base-de-datos) y vuelve a abrirlo.
5. Responde si quieres las tareas programadas. Intro es «No», lo normal para desarrollar: con un respaldo de producción
   pueden cambiar el reloj de las terminales de asistencia reales y enviar correos de verdad.

Cuando la cabecera diga «En marcha», la API está en http://localhost:8000 y la aplicación en http://localhost:5173.
Ctrl+C o cerrar la ventana detiene todo.

- Los repositorios son privados: tu cuenta de GitHub necesita acceso a los tres.
- La cola y las tareas solo arrancan con `APP_ENV=local` y todas las bases en tu equipo.
- Si el 8000 está ocupado usa otro puerto, pero entonces no funciona entrar con Google.
- No se actualiza solo: para cambiar de versión, descarga la nueva y reemplaza la carpeta.
- Requisitos, opciones y registros: [README del lanzador](https://github.com/Jhoni-dev/lanzadores/blob/main/omnia/README.md).

## Base de datos

OMNIA tiene tablas antiguas sin migración, así que **la base no se puede crear con `php artisan migrate`**:

1. Pide al equipo un respaldo (`.sql`) e impórtalo en una base nueva de MariaDB.
2. Escribe su nombre en `DB_DATABASE`, en `.env`.

Solo es imprescindible la principal. Las demás (`DB_ADMIN_DATABASE` y las de los otros colegios, en
[`config/database.php`](config/database.php)) hacen falta para lo que depende de ellas.

Las migraciones pendientes se aplican en la base de cada colegio con `php artisan migrate:colegios`. El lanzador avisa
de cuántas faltan, pero no las aplica. Comprueba antes en `.env` que las bases son las de tu equipo.

## Arrancar a mano

Necesitas PHP 8.2+, Composer, MariaDB y Node (para la cola en `composer run dev` y los PDFs).

```bash
composer install --no-scripts   # sin scripts: boost:update cambia archivos del repositorio
cp .env.example .env
php artisan key:generate
php artisan jwt:secret
php artisan storage:link        # para ver los archivos subidos en local
```

En `.env`, pon `SESSION_DRIVER=file`, `CACHE_STORE=file` y `QUEUE_CONNECTION=sync`: los valores del ejemplo usan tablas
que las bases de OMNIA no tienen. Prepara la [base de datos](#base-de-datos) y arranca:

```bash
composer run dev                # API en http://localhost:8000 y cola
```

No uses `composer run setup` para empezar: ejecuta las migraciones sobre la base que haya en `.env`.

## Comandos

| Comando | Para qué |
| --- | --- |
| `composer run dev` | API y cola |
| `composer run test` | Pruebas. Usan la base del `.env`: no las corras contra una compartida |
| `php artisan schedule:work` | Tareas programadas en local |
| `php artisan route:list --path=api/usuarios` | Endpoints de un módulo (sin `--path`, todos) |
| `php artisan migrate:colegios` | Migraciones en la base de cada colegio |
| `vendor/bin/pint --dirty` | Formato de los archivos cambiados |

## Despliegue

Se trabaja en `main`. Cada push a `produccion` despliega ([workflows](.github/workflows)): `main` se fusiona en ella solo
cuando se pida.

## Documentación

[`AGENTS.md`](AGENTS.md) tiene las reglas, las trampas conocidas y el índice de `docs/contexto/` por tema. Léelo antes de
tocar código.
