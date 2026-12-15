<?php

namespace Tests\Unit\Logs;

use App\Services\MailService;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Cada envío de MailService queda en el canal `correos`, con su resultado y sin el cuerpo. */
class LogCorreosTest extends TestCase
{
    private string $archivo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->archivo = sys_get_temp_dir().'/omnia-correos-prueba-'.bin2hex(random_bytes(6)).'.log';
        config([
            'logging.channels.correos' => ['driver' => 'single', 'path' => $this->archivo, 'level' => 'info'],
            'mail.default' => 'array',
            'database.default' => 'sami_play',
        ]);
        Log::forgetChannel('correos');
    }

    protected function tearDown(): void
    {
        @unlink($this->archivo);
        parent::tearDown();
    }

    private function correo(): Mailable
    {
        return (new Mailable)->subject('Asunto de prueba')->html('<p>codigo-secreto</p>');
    }

    public function test_registra_el_envio_con_colegio_y_asunto_sin_el_cuerpo(): void
    {
        $this->assertTrue(app(MailService::class)->send(['a@x.co', 'malo'], $this->correo()));

        $log = (string) file_get_contents($this->archivo);
        $this->assertMatchesRegularExpression('/WARNING: Se omitieron destinatarios.*malo/', $log);
        $this->assertMatchesRegularExpression('/INFO: Correo enviado .*"colegio":"sami_play".*a@x\.co.*Asunto de prueba/', $log);
        $this->assertStringNotContainsString('codigo-secreto', $log);
    }

    public function test_registra_el_fallo_con_su_causa(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP caído'));

        $this->assertFalse(app(MailService::class)->send('a@x.co', $this->correo()));

        $this->assertMatchesRegularExpression('/ERROR: Error al enviar correo .*a@x\.co.*SMTP caído/', (string) file_get_contents($this->archivo));
    }

    public function test_si_el_log_no_se_puede_escribir_el_correo_enviado_no_se_da_por_fallido(): void
    {
        file_put_contents($this->archivo, ''); // un archivo donde debería ir la carpeta
        config(['logging.channels.correos.path' => $this->archivo.'/correos.log']);
        $anterior = ini_set('error_log', $this->archivo);

        try {
            $this->assertTrue(app(MailService::class)->send('a@x.co', $this->correo()));
        } finally {
            ini_set('error_log', (string) $anterior);
        }

        $this->assertCount(1, app('mailer')->getSymfonyTransport()->messages());
    }
}
