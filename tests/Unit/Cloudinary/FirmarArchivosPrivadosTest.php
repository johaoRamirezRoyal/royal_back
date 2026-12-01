<?php

namespace Tests\Unit\Cloudinary;

use App\Http\Middleware\FirmarArchivosPrivados;
use App\Services\Cloudinary\ArchivosPrivados;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Tests\TestCase;

class FirmarArchivosPrivadosTest extends TestCase
{
    private const DOCUMENTO = 'https://res.cloudinary.com/nube/image/upload/v1/royal/Admisiones/documentos/1/c.pdf';

    private const FOTO = 'https://res.cloudinary.com/nube/image/upload/royal/carnets/f.jpg';

    private function responder(): array
    {
        config(['cloudinary.cloud_name' => 'nube', 'cloudinary.api_secret' => 'secreto']);

        $respuesta = (new FirmarArchivosPrivados)->handle(new Request, fn () => response()->json([
            'data' => [['url_archivo' => self::DOCUMENTO, 'foto' => self::FOTO, 'extra' => new \stdClass]],
        ]));

        return [$respuesta->getContent(), $respuesta->getData()->data[0]];
    }

    public function test_sin_sesion_no_toca_nada(): void
    {
        [$json] = $this->responder();

        $this->assertStringNotContainsString('authenticated', $json);
        $this->assertStringNotContainsString('privado', $json);
    }
}
