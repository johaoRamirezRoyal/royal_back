<?php

namespace Tests\Unit;

use App\Http\Controllers\Admissions\AdmissionsController;
use App\Http\Requests\Admissions\VerificationCodeRequest;
use Illuminate\Support\Facades\Cache;
use ReflectionClass;
use Tests\TestCase;

/** El código del correo se anula tras 5 fallos: son 5 dígitos y con él se entra sin contraseña. */
class CodigoVerificacionAdmisionesTest extends TestCase
{
    public function test_tras_cinco_fallos_el_codigo_correcto_ya_no_sirve(): void
    {
        config(['cache.default' => 'array']);
        $token = str_repeat('a', 64);
        Cache::put("verificacion_{$token}", ['code' => '12345', 'email' => 'prueba@example.invalid'], 900);
        Cache::put('email_token_prueba@example.invalid', $token, 900);

        $controller = (new ReflectionClass(AdmissionsController::class))->newInstanceWithoutConstructor();
        $probar = fn (string $codigo) => $controller
            ->forgetVerificationCode(VerificationCodeRequest::create('/', 'POST', ['token' => $token, 'code' => $codigo]))
            ->getStatusCode();

        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(400, $probar('00000'));
        }
        $this->assertSame(429, $probar('00000'));
        $this->assertSame(400, $probar('12345'));
        $this->assertNull(Cache::get('email_token_prueba@example.invalid')); // el siguiente código usa otro token
    }
}
