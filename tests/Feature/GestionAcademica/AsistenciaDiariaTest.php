<?php

namespace Tests\Feature\GestionAcademica;

use App\Enums\TipoPerfil;
use App\Models\Areas\Cursos;
use App\Models\GestionAcademica\AsistenciaDiaria;
use App\Models\Usuarios\Perfil;
use App\Models\Usuarios\Usuario;
use App\Services\GestionAcademica\AsistenciaClaseService;
use App\Services\JwtService;
use App\Support\Permiso;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Contra la base real (ver CursosAlturaTest). Las tablas de asistencia diaria son InnoDB y se
 * revierten con la transacción; `curso` puede ser MyISAM, así que sus modalidades y director se
 * restauran en tearDown.
 */
class AsistenciaDiariaTest extends TestCase
{
    private Cursos $curso;

    private Usuario $director;

    private Usuario $otroDocente;

    private Usuario $estudiante;

    private string $tokenAdmin;

    /** @var array<int,string> */
    private array $modalidadesOriginales = [];

    private ?int $directorOriginal = null;

    protected function setUp(): void
    {
        parent::setUp();

        $env = file_get_contents(base_path('.env'));
        preg_match('/^DB_DATABASE=(.*)$/m', $env, $match);
        Config::set('database.default', 'mysql');
        Config::set('database.connections.mysql.database', trim($match[1] ?? 'laravel', " \t\n\r\0\x0B\"'"));
        DB::purge('mysql');

        $this->modalidadesOriginales = DB::table('curso')->pluck('modalidad_asistencia', 'id')->all();
        DB::beginTransaction();

        $docentes = Usuario::where('estado', 'activo')->whereIn('perfil', Perfil::idsDeTipo(TipoPerfil::DOCENTE))->limit(2)->get();
        $admin = Usuario::where('estado', 'activo')->where('perfil', Permiso::PERFIL_SUPER_ADMIN)->first();
        $estudiante = Usuario::where('estado', 'activo')->whereIn('perfil', Perfil::idsDeTipo(TipoPerfil::ESTUDIANTE))->whereNotNull('id_curso')->first();
        $curso = $estudiante ? Cursos::find($estudiante->id_curso) : null;

        if ($docentes->count() < 2 || ! $admin || ! $curso) {
            $this->markTestSkipped('Faltan datos reales (dos docentes, super admin y un estudiante con curso).');
        }

        $this->curso = $curso;
        $this->estudiante = $estudiante;
        [$this->director, $this->otroDocente] = [$docentes[0], $docentes[1]];
        $this->directorOriginal = $curso->id_director;
        $curso->update(['modalidad_asistencia' => Cursos::MODALIDAD_DIARIA, 'id_director' => $this->director->id_user]);
        $this->tokenAdmin = app(JwtService::class)->generateToken($admin);
    }

    protected function tearDown(): void
    {
        if (isset($this->curso)) {
            DB::rollBack();
            foreach ($this->modalidadesOriginales as $id => $modalidad) {
                DB::table('curso')->where('id', $id)->update(['modalidad_asistencia' => $modalidad]);
            }
            DB::table('curso')->where('id', $this->curso->id)->update(['id_director' => $this->directorOriginal]);
        }
        parent::tearDown();
    }

    private function auth(Usuario $usuario): array
    {
        return ['Authorization' => 'Bearer '.app(JwtService::class)->generateToken($usuario), 'Accept' => 'application/json'];
    }

    private function admin(): array
    {
        return ['Authorization' => "Bearer {$this->tokenAdmin}", 'Accept' => 'application/json'];
    }

    private function cuerpo(?string $fecha = null, string $estado = 'AUSENTE'): array
    {
        return [
            'id_curso' => $this->curso->id,
            'fecha' => $fecha ?? now()->toDateString(),
            'estudiantes' => [['id_alumno' => $this->estudiante->id_user, 'estado' => $estado]],
        ];
    }

    public function test_el_director_guarda_y_repetir_actualiza_sin_duplicar(): void
    {
        $url = '/api/gestion-academica/asistencia-diaria';
        $this->postJson($url, $this->cuerpo(), $this->auth($this->director))->assertOk();
        $this->postJson($url, $this->cuerpo(estado: 'TARDE'), $this->auth($this->director))->assertOk();

        $this->assertSame(1, AsistenciaDiaria::where('id_curso', $this->curso->id)->whereDate('fecha', now())->count());
        $estado = DB::table('academico_asistencia_diaria_estudiante')->where('id_alumno', $this->estudiante->id_user)->value('estado');
        $this->assertSame('TARDE', $estado);
    }

    public function test_el_roster_trae_documento_y_foto_de_cada_estudiante(): void
    {
        $q = http_build_query(['id_curso' => $this->curso->id, 'fecha' => now()->toDateString()]);
        $estudiantes = $this->getJson("/api/gestion-academica/asistencia-diaria/roster?{$q}", $this->auth($this->director))
            ->assertOk()->json('data.estudiantes');

        $this->assertNotEmpty($estudiantes);
        $this->assertArrayHasKey('documento', $estudiantes[0]);
        $this->assertArrayHasKey('foto', $estudiantes[0]);
    }

    public function test_el_historial_trae_las_tomas_del_director_con_sus_excepciones(): void
    {
        $hoy = now()->toDateString();
        $this->postJson('/api/gestion-academica/asistencia-diaria', $this->cuerpo(), $this->auth($this->director))->assertOk();

        $propias = collect($this->getJson("/api/gestion-academica/asistencia-diaria/historial?fecha_inicio={$hoy}&fecha_fin={$hoy}", $this->auth($this->director))
            ->assertOk()->json('data'))->where('id_curso', $this->curso->id);

        $this->assertCount(1, $propias);
        $this->assertSame(['fecha' => $hoy, 'ausentes' => 1, 'tardes' => 0, 'permisos' => 0], collect($propias->first())->only(['fecha', 'ausentes', 'tardes', 'permisos'])->all());
    }

    // Aparte del anterior: dentro de un mismo test el JWT recuerda al usuario de la primera petición.
    public function test_el_historial_no_muestra_las_tomas_de_un_curso_que_no_dirige(): void
    {
        $hoy = now()->toDateString();
        AsistenciaDiaria::create(['id_curso' => $this->curso->id, 'fecha' => $hoy, 'id_registrador' => $this->director->id_user]);

        $ajenas = collect($this->getJson("/api/gestion-academica/asistencia-diaria/historial?fecha_inicio={$hoy}&fecha_fin={$hoy}", $this->auth($this->otroDocente))
            ->assertOk()->json('data'))->where('id_curso', $this->curso->id);

        $this->assertCount(0, $ajenas);
    }

    public function test_solo_el_director_puede_tomarla_y_solo_hoy(): void
    {
        $url = '/api/gestion-academica/asistencia-diaria';
        $this->postJson($url, $this->cuerpo(), $this->auth($this->otroDocente))->assertStatus(403);
        $this->postJson($url, $this->cuerpo(now()->subDay()->toDateString()), $this->auth($this->director))->assertStatus(403);
    }

    public function test_el_admin_puede_cualquier_fecha_pasada_pero_no_futura(): void
    {
        $url = '/api/gestion-academica/asistencia-diaria';
        $this->postJson($url, $this->cuerpo(now()->subDays(3)->toDateString()), $this->admin())->assertOk();
        $this->postJson($url, $this->cuerpo(now()->addDay()->toDateString()), $this->admin())->assertStatus(422);
    }

    public function test_un_curso_por_clase_no_acepta_la_diaria_y_uno_diario_no_acepta_por_clase(): void
    {
        $url = '/api/gestion-academica/asistencia-diaria';
        $horario = DB::table('academico_horario_clase as hc')
            ->join('academico_carga_academica as ca', 'ca.id', '=', 'hc.id_carga_academica')
            ->where('ca.id_curso', $this->curso->id)->value('hc.id');

        if ($horario) {
            $r = app(AsistenciaClaseService::class)->guardarLote([$horario], now()->toDateString(), 'DICTADA', null);
            $this->assertTrue($r['error']);
            $this->assertSame(422, $r['status']);
        }

        $this->curso->update(['modalidad_asistencia' => Cursos::MODALIDAD_POR_CLASE]);
        $this->postJson($url, $this->cuerpo(), $this->admin())->assertStatus(422);
    }

    public function test_la_modalidad_por_nivel_solo_afecta_a_ese_nivel_y_se_puede_sobrescribir_por_curso(): void
    {
        if (! $this->curso->id_nivel) {
            $this->markTestSkipped('El curso de prueba no tiene nivel.');
        }
        $base = '/api/gestion-academica/modalidad-asistencia';
        $fuera = DB::table('curso')->where('activo', 1)->where('id_nivel', '!=', $this->curso->id_nivel)->pluck('modalidad_asistencia', 'id')->all();

        $this->putJson("{$base}/nivel/{$this->curso->id_nivel}", ['modalidad' => 'POR_CLASE'], $this->admin())->assertOk();
        $this->assertSame('POR_CLASE', DB::table('curso')->where('id', $this->curso->id)->value('modalidad_asistencia'));
        $this->assertSame($fuera, DB::table('curso')->where('activo', 1)->where('id_nivel', '!=', $this->curso->id_nivel)->pluck('modalidad_asistencia', 'id')->all());

        $this->putJson("{$base}/curso/{$this->curso->id}", ['modalidad' => 'DIARIA'], $this->admin())->assertOk();
        $this->assertSame('DIARIA', DB::table('curso')->where('id', $this->curso->id)->value('modalidad_asistencia'));
        $this->putJson("{$base}/curso/{$this->curso->id}", ['modalidad' => 'OTRA'], $this->admin())->assertStatus(422);
    }

    public function test_un_docente_sin_la_99_no_configura_modalidades(): void
    {
        $this->putJson("/api/gestion-academica/modalidad-asistencia/curso/{$this->curso->id}", ['modalidad' => 'POR_CLASE'], $this->auth($this->director))->assertStatus(403);
    }
}
