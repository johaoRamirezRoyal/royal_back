<?php

namespace Tests\Feature\Auth;

use Tests\TestCase;

/** Sin sesión no se pueden crear usuarios: `register` aceptaba cualquier perfil, incluso Super Admin. */
class SinRegistroPublicoTest extends TestCase
{
    public function test_no_existe_el_registro_publico(): void
    {
        $this->postJson('/api/auth/register', ['perfil' => 1])->assertNotFound();
    }

    public function test_crear_usuarios_exige_sesion(): void
    {
        $this->postJson('/api/usuarios', ['perfil' => 1])->assertUnauthorized();
    }
}
