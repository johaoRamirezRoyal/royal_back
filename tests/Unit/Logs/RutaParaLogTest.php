<?php

namespace Tests\Unit\Logs;

use App\Http\Middleware\LogDominioMiddleware;
use App\Support\RutaParaLog;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * La ruta que guardan logs_dominio y logs_actividad (columna de 255): sin el token de
 * /api/privado y recortada. Caso real: en producción el insert fallaba con
 * "Data too long for column 'ruta'" y el error copiaba el token en laravel.log.
 */
class RutaParaLogTest extends TestCase
{
    /** La ruta del error de producción del 2026-12-02 (token de /api/privado de ~390 caracteres). */
    private const RUTA_PRIVADO = 'api/privado/eyJpdiI6Ilg4OGRNUUlhR0RuNTRKNDRreDR3Ync9PSIsInZhbHVlIjoiSUhHRTY4TFBjay9Lc2g2SUtmYXV3MEx1aFdseUh6RlAyVjFwWENFeWRsSDRrMVJTNWk5WmxWZ0JxdTVCLzMvdkZtUFQ2TjFwSks4ZzRFNXRqQ1E0NXVlbTlkQ2JVYkVPVXozYklaa1RLeEJUSEdCUlZoQnRXaEVtNDBjWVdQNkZIUUpKZXQwWHdLNEZ2UkRFN25wZmJnPT0iLCJtYWMiOiIyOWY3MDFjMTFmYjk0Yzg5ZTFhMmIwNTlmNjY1MGExN2Q3MzliZmY5OTA4MWI5NmI4YzYxODU3MzhjMGM1MmZjIiwidGFnIjoiIn0/3e8c18bdbc86614bd053c1a608946e0f.png';

    public function test_quita_el_token_y_recorta(): void
    {
        $this->assertGreaterThan(255, strlen(self::RUTA_PRIVADO));
        $this->assertSame('api/privado/{token}/3e8c18bdbc86614bd053c1a608946e0f.png', RutaParaLog::de(Request::create('/' . self::RUTA_PRIVADO)));

        // Las demás rutas quedan igual; una muy larga se recorta (no se pierde el registro).
        $this->assertSame('api/usuarios/123', RutaParaLog::de(Request::create('/api/usuarios/123')));
        $this->assertSame('api/public/fotos-curso/a.jpg', RutaParaLog::de(Request::create('/api/public/fotos-curso/a.jpg?w=256')));
        $larga = RutaParaLog::de(Request::create('/api/public/' . str_repeat('ñ', 400)));
        $this->assertSame(255, mb_strlen($larga));
        $this->assertStringStartsWith('api/public/ñ', $larga);
    }

    public function test_el_log_de_dominio_registra_la_ruta_de_privado(): void
    {
        $sqlite = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
        config(['database.connections.admin_management' => $sqlite]);
        DB::purge('admin_management');
        $this->assertSame('sqlite', DB::connection('admin_management')->getDriverName()); // nunca la BD real
        Schema::connection('admin_management')->create('logs_dominio', function (Blueprint $t) {
            $t->increments('id');
            $t->string('dominio', 190)->nullable();
            $t->string('ip', 45)->nullable();
            $t->integer('id_user')->nullable();
            $t->string('metodo', 10);
            $t->string('ruta', 255);
            $t->integer('status_code')->nullable();
            $t->integer('duracion_ms')->nullable();
            $t->dateTime('fechareg')->nullable();
        });
        Log::spy();

        app(LogDominioMiddleware::class)->handle(Request::create('/' . self::RUTA_PRIVADO), fn () => response('ok'));

        $fila = DB::connection('admin_management')->table('logs_dominio')->first();
        $this->assertNotNull($fila, 'se registró la petición');
        $this->assertSame('api/privado/{token}/3e8c18bdbc86614bd053c1a608946e0f.png', $fila->ruta);
        $this->assertLessThanOrEqual(255, mb_strlen($fila->ruta));
        Log::shouldNotHaveReceived('error');
    }
}
