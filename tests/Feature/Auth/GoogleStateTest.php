<?php

namespace Tests\Feature\Auth;

use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

/** El callback de Google exige el `state` que se guardó en la cookie al salir hacia Google. */
class GoogleStateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Sin MySQL ni caché de archivos: el chequeo del state corta antes de tocar la base.
        config([
            'session.driver' => 'array',
            'cache.default' => 'array',
            'app.frontend_url' => 'https://front.test',
            'services.google.client_id' => 'cliente',
            'services.google.client_secret' => 'secreto',
            'services.google.redirect' => 'https://api.test/auth/google/callback',
        ]);
    }

    public function test_la_salida_a_google_lleva_el_state_y_lo_guarda_en_cookie(): void
    {
        $res = $this->get('/auth/google');

        $res->assertRedirect();
        parse_str((string) parse_url($res->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertNotEmpty($query['state'] ?? null);
        $res->assertCookie('google_oauth_state', $query['state']);
    }

    public function test_callback_sin_state_o_con_state_distinto_no_inicia_sesion(): void
    {
        $this->get('/auth/google/callback?code=x&state=abc')
            ->assertRedirect('https://front.test/?error=google_auth_failed')
            ->assertCookieMissing('token');

        $this->withCookie('google_oauth_state', 'esperado')
            ->get('/auth/google/callback?code=x&state=otro')
            ->assertRedirect('https://front.test/?error=google_auth_failed')
            ->assertCookieMissing('token');

        $this->withCookie('google_oauth_state', 'esperado')
            ->get('/auth/google/callback?code=x')
            ->assertRedirect('https://front.test/?error=google_auth_failed');
    }

    public function test_callback_con_el_state_correcto_pasa_a_google(): void
    {
        // Un dominio fuera del mapa: `dominio_invalido` solo sale si el state ya se aceptó.
        $usuario = Mockery::mock(SocialiteUser::class);
        $usuario->shouldReceive('getEmail')->andReturn('alguien@gmail.com');
        Socialite::shouldReceive('driver->stateless->user')->andReturn($usuario);

        $this->withCookie('google_oauth_state', 'esperado')
            ->get('/auth/google/callback?code=x&state=esperado')
            ->assertRedirect('https://front.test/?error=dominio_invalido');
    }
}
