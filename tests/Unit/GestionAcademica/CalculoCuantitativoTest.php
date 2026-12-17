<?php

namespace Tests\Unit\GestionAcademica;

use App\Services\GestionAcademica\CalculoCuantitativo as C;
use PHPUnit\Framework\TestCase;

/**
 * Motor de notas cuantitativas (CalculoCuantitativo): lectura de notas, redondeo, rangos de
 * desempeño, validación de la configuración, promedios, definitiva y estados. Configuración de
 * prueba: la de referencia de Royal School (20–100, 1 decimal, PCP 65 / Final 25 / Actitudinal 10;
 * Bajo desde 20, Básico 70, Alto 89, Superior 95). Ids de desempeño: 1 Bajo … 4 Superior.
 */
class CalculoCuantitativoTest extends TestCase
{
    private const BAJO = 1;
    private const BASICO = 2;
    private const ALTO = 3;
    private const SUPERIOR = 4;

    private function config(array $cambios = []): array
    {
        return $cambios + [
            'minima' => 2000, 'maxima' => 10000, 'decimales' => 1, 'redondeo' => 'MITAD_ARRIBA',
            'componentes' => [['id' => 10, 'porcentaje' => 6500], ['id' => 20, 'porcentaje' => 2500], ['id' => 30, 'porcentaje' => 1000]],
            'rangos' => [
                ['id_escala' => self::BAJO, 'desde' => 2000], ['id_escala' => self::BASICO, 'desde' => 7000],
                ['id_escala' => self::ALTO, 'desde' => 8900], ['id_escala' => self::SUPERIOR, 'desde' => 9500],
            ],
        ];
    }

    /** PCP con 3 notas (actividades 1–3), Final con 1 (4), Actitudinal con 2 (5–6). */
    private const ACTIVIDADES = [1 => 10, 2 => 10, 3 => 10, 4 => 20, 5 => 30, 6 => 30];

    public function test_lee_notas_en_centesimas_sin_float(): void
    {
        $this->assertSame(8895, C::aCentesimas('88,95'));
        $this->assertSame(8895, C::aCentesimas('88.95'));
        $this->assertSame(8895, C::aCentesimas(88.95));
        $this->assertSame(8890, C::aCentesimas('88.9'));
        $this->assertSame(8800, C::aCentesimas(88));
        $this->assertSame(0, C::aCentesimas('0'));
        foreach (['', 'abc', '-5', '88.951', '1e2', '12345', null] as $malo) {
            $this->assertNull(C::aCentesimas($malo), var_export($malo, true));
        }
    }

    public function test_redondeo(): void
    {
        // 88,95 a un decimal: mitad hacia arriba → 89,0; truncar → 88,9.
        $this->assertSame(8900, C::redondear(8895, 1, 1, 'MITAD_ARRIBA'));
        $this->assertSame(8890, C::redondear(8895, 1, 1, 'TRUNCAR'));
        $this->assertSame(8890, C::redondear(8894, 1, 1, 'MITAD_ARRIBA'));
        // Fracciones: 266/3 = 88,666… → 88,7 (1 decimal), 89 (0 decimales), 88,67 (2 decimales).
        $this->assertSame(8870, C::redondear(26600, 3, 1, 'MITAD_ARRIBA'));
        $this->assertSame(8900, C::redondear(26600, 3, 0, 'MITAD_ARRIBA'));
        $this->assertSame(8867, C::redondear(26600, 3, 2, 'MITAD_ARRIBA'));
    }

    public function test_limites_de_desempeno(): void
    {
        $c = $this->config();
        $casos = [2000 => self::BAJO, 6990 => self::BAJO, 7000 => self::BASICO, 8890 => self::BASICO,
            8900 => self::ALTO, 9490 => self::ALTO, 9500 => self::SUPERIOR, 10000 => self::SUPERIOR];
        foreach ($casos as $valor => $esperado) {
            $this->assertSame($esperado, C::desempeno($c, $valor), "nota {$valor}");
        }
        $this->assertNull(C::desempeno($c, 1990));
        $this->assertNull(C::desempeno($c, 10010));
        // El orden de los rangos no importa.
        $this->assertSame(self::ALTO, C::desempeno($this->config(['rangos' => array_reverse($c['rangos'])]), 9000));
    }

    public function test_rangos_con_hasta(): void
    {
        $c = $this->config(['rangos' => array_reverse($this->config()['rangos'])]);
        $this->assertSame([
            ['id_escala' => self::BAJO, 'desde' => 2000, 'hasta' => 6990],
            ['id_escala' => self::BASICO, 'desde' => 7000, 'hasta' => 8890],
            ['id_escala' => self::ALTO, 'desde' => 8900, 'hasta' => 9490],
            ['id_escala' => self::SUPERIOR, 'desde' => 9500, 'hasta' => 10000],
        ], C::rangosConHasta($c));
        // Con 2 decimales el paso es 0,01 y sin decimales, 1.
        $this->assertSame(6999, C::rangosConHasta($this->config(['decimales' => 2]))[0]['hasta']);
        $this->assertSame(6900, C::rangosConHasta($this->config(['decimales' => 0]))[0]['hasta']);
    }

    public function test_error_de_nota(): void
    {
        $c = $this->config();
        $this->assertNull(C::errorDeNota($c, '88,5'));
        $this->assertNull(C::errorDeNota($c, 20));
        $this->assertNull(C::errorDeNota($c, '100'));
        $this->assertSame('La nota debe estar entre 20 y 100.', C::errorDeNota($c, '19,9'));
        $this->assertSame('La nota debe estar entre 20 y 100.', C::errorDeNota($c, '100,1'));
        $this->assertSame('La nota lleva máximo 1 decimal.', C::errorDeNota($c, '88,55'));
        $this->assertSame('No es una nota válida.', C::errorDeNota($c, 'x'));
        $this->assertSame('La nota no lleva decimales.', C::errorDeNota($this->config(['decimales' => 0]), '88,5'));
    }

    public function test_configuracion_valida_e_invalida(): void
    {
        $this->assertNull(C::errorDeConfiguracion($this->config()));

        $mal = fn (array $cambios) => C::errorDeConfiguracion($this->config($cambios));
        $this->assertStringContainsString('mínima debe ser menor', $mal(['minima' => 10000]));
        $this->assertStringContainsString('de 0 a 2', $mal(['decimales' => 3]));
        $this->assertStringContainsString('más decimales', $mal(['decimales' => 0, 'minima' => 2050]));
        $this->assertStringContainsString('suman 90 %', $mal(['componentes' => [['id' => 10, 'porcentaje' => 6500], ['id' => 20, 'porcentaje' => 2500]]]));
        $this->assertStringContainsString('mayor que 0', $mal(['componentes' => [['id' => 10, 'porcentaje' => 10000], ['id' => 20, 'porcentaje' => 0]]]));
        $this->assertStringContainsString('al menos un componente', $mal(['componentes' => []]));
        $this->assertStringContainsString('cada desempeño', $mal(['rangos' => []]));
        $this->assertStringContainsString('nota mínima (20)', $mal(['rangos' => [['id_escala' => 1, 'desde' => 3000], ['id_escala' => 2, 'desde' => 7000]]]));
        $this->assertStringContainsString('misma nota', $mal(['rangos' => [['id_escala' => 1, 'desde' => 2000], ['id_escala' => 2, 'desde' => 2000]]]));
        $this->assertStringContainsString('por debajo de la nota máxima', $mal(['rangos' => [['id_escala' => 1, 'desde' => 2000], ['id_escala' => 2, 'desde' => 10000]]]));
        $this->assertStringContainsString('límites', $mal(['rangos' => [['id_escala' => 1, 'desde' => 2000], ['id_escala' => 2, 'desde' => 7005]]]));
        // 33,33 + 33,33 + 33,34 = 100 exacto (en centésimas no hay error de float).
        $this->assertNull($mal(['componentes' => [['id' => 1, 'porcentaje' => 3333], ['id' => 2, 'porcentaje' => 3333], ['id' => 3, 'porcentaje' => 3334]]]));
    }

    public function test_completa_definitiva_y_desempeno(): void
    {
        // PCP (95 + 90 + 100) / 3 = 95; Final 92; Actitudinal (98 + 96) / 2 = 97.
        // 95 × 0,65 + 92 × 0,25 + 97 × 0,10 = 61,75 + 23 + 9,7 = 94,45 → 94,5 → Alto.
        $r = C::resultado($this->config(), self::ACTIVIDADES, [1 => 9500, 2 => 9000, 3 => 10000, 4 => 9200, 5 => 9800, 6 => 9600]);

        $this->assertSame(C::COMPLETA, $r['estado']);
        $this->assertSame(9450, $r['definitiva']);
        $this->assertSame(9450, $r['acumulado']);
        $this->assertSame(self::ALTO, $r['id_escala']);
        $this->assertSame(['promedio' => 9500, 'registradas' => 3, 'total' => 3], $r['componentes'][10]);
        $this->assertSame(['promedio' => 9700, 'registradas' => 2, 'total' => 2], $r['componentes'][30]);
    }

    public function test_redondea_una_sola_vez_con_precision_completa(): void
    {
        // Un solo componente: (88,9 + 90) / 2 = 89,45 → 89,5.
        $c = $this->config(['componentes' => [['id' => 10, 'porcentaje' => 10000]]]);
        $r = C::resultado($c, [1 => 10, 2 => 10], [1 => 8890, 2 => 9000]);
        $this->assertSame(8950, $r['definitiva']);
        $this->assertSame(8950, $r['componentes'][10]['promedio']);

        // 50 % y 50 % de 88,9 y 89,0 = 88,95 exacto, justo en el límite Básico/Alto:
        // mitad arriba → 89,0 (Alto); truncar → 88,9 (Básico).
        $mitades = ['componentes' => [['id' => 10, 'porcentaje' => 5000], ['id' => 20, 'porcentaje' => 5000]]];
        $arriba = C::resultado($this->config($mitades), [1 => 10, 2 => 20], [1 => 8890, 2 => 8900]);
        $this->assertSame(8900, $arriba['definitiva']);
        $this->assertSame(self::ALTO, $arriba['id_escala']);
        $truncada = C::resultado($this->config($mitades + ['redondeo' => 'TRUNCAR']), [1 => 10, 2 => 20], [1 => 8890, 2 => 8900]);
        $this->assertSame(8890, $truncada['definitiva']);
        $this->assertSame(self::BASICO, $truncada['id_escala']);

        // 70 × 33,33 % + 70 × 33,33 % + 71 × 33,34 % = 70,3334 → 70,3 (se redondea una vez, al final).
        $tercios = ['componentes' => [['id' => 10, 'porcentaje' => 3333], ['id' => 20, 'porcentaje' => 3333], ['id' => 30, 'porcentaje' => 3334]]];
        $r5 = C::resultado($this->config($tercios), [1 => 10, 2 => 20, 3 => 30], [1 => 7000, 2 => 7000, 3 => 7100]);
        $this->assertSame(7030, $r5['definitiva']);

        // Promedio no exacto: (88 + 89 + 89) / 3 = 88,666… → 88,7 → Básico (sin pasar por float).
        $r6 = C::resultado($c, [1 => 10, 2 => 10, 3 => 10], [1 => 8800, 2 => 8900, 3 => 8900]);
        $this->assertSame(8870, $r6['definitiva']);
        $this->assertSame(self::BASICO, $r6['id_escala']);
    }

    public function test_pendientes_no_son_cero(): void
    {
        // Falta la nota 3 de PCP y toda la Actitudinal.
        $r = C::resultado($this->config(), self::ACTIVIDADES, [1 => 9000, 2 => 8000, 4 => 7000]);

        $this->assertSame(C::PARCIAL, $r['estado']);
        $this->assertNull($r['definitiva']);
        $this->assertNull($r['id_escala']);
        // Acumulado: PCP (90 + 80) / 2 = 85 × 0,65 = 55,25; Final 70 × 0,25 = 17,5 → 72,75 → 72,8.
        $this->assertSame(7280, $r['acumulado']);
        $this->assertSame(['promedio' => 8500, 'registradas' => 2, 'total' => 3], $r['componentes'][10]);
        $this->assertSame(['promedio' => null, 'registradas' => 0, 'total' => 2], $r['componentes'][30]);
    }

    public function test_sin_notas(): void
    {
        $r = C::resultado($this->config(), self::ACTIVIDADES, []);
        $this->assertSame(C::SIN_NOTAS, $r['estado']);
        $this->assertNull($r['acumulado']);
        $this->assertNull($r['definitiva']);

        $vacia = C::resultado($this->config(), [], []);
        $this->assertSame(C::SIN_NOTAS, $vacia['estado']);
    }

    public function test_componente_sin_actividades_no_completa(): void
    {
        // La Actitudinal no tiene columnas: aunque todas las demás tengan nota, no hay definitiva.
        $r = C::resultado($this->config(), [1 => 10, 4 => 20], [1 => 9000, 4 => 9000]);
        $this->assertSame(C::PARCIAL, $r['estado']);
        $this->assertNull($r['definitiva']);
    }

    public function test_notas_de_actividades_ajenas_se_ignoran(): void
    {
        // La actividad 99 no es de esta planilla (o está inactiva): no cuenta.
        $notas = [1 => 9500, 2 => 9000, 3 => 10000, 4 => 9200, 5 => 9800, 6 => 9600, 99 => 2000];
        $this->assertSame(9450, C::resultado($this->config(), self::ACTIVIDADES, $notas)['definitiva']);
    }

    public function test_extremos_de_la_escala(): void
    {
        $todas = fn (int $v) => array_fill_keys(array_keys(self::ACTIVIDADES), $v);
        $min = C::resultado($this->config(), self::ACTIVIDADES, $todas(2000));
        $this->assertSame(2000, $min['definitiva']);
        $this->assertSame(self::BAJO, $min['id_escala']);
        $max = C::resultado($this->config(), self::ACTIVIDADES, $todas(10000));
        $this->assertSame(10000, $max['definitiva']);
        $this->assertSame(self::SUPERIOR, $max['id_escala']);
    }

    public function test_limites_con_dos_decimales_y_vecinos(): void
    {
        // Justo debajo y en cada límite (69,99 / 70; 88,99 / 89; 94,99 / 95; 99,99 / 100).
        $c = $this->config(['decimales' => 2]);
        $casos = [6999 => self::BAJO, 7000 => self::BASICO, 7001 => self::BASICO, 8899 => self::BASICO, 8900 => self::ALTO,
            8901 => self::ALTO, 9499 => self::ALTO, 9500 => self::SUPERIOR, 9999 => self::SUPERIOR, 10000 => self::SUPERIOR];
        foreach ($casos as $valor => $esperado) {
            $this->assertSame($esperado, C::desempeno($c, $valor), "nota {$valor}");
        }
        // Un solo componente al 100 %: la definitiva es la nota misma, en cada límite.
        $uno = $this->config(['decimales' => 2, 'componentes' => [['id' => 10, 'porcentaje' => 10000]]]);
        foreach ([6990 => self::BAJO, 7000 => self::BASICO, 8890 => self::BASICO, 8895 => self::BASICO, 8900 => self::ALTO, 9490 => self::ALTO, 9500 => self::SUPERIOR] as $nota => $esperado) {
            $r = C::resultado($uno, [1 => 10], [1 => $nota]);
            $this->assertSame($nota, $r['definitiva']);
            $this->assertSame($esperado, $r['id_escala'], "definitiva {$nota}");
        }
    }

    public function test_truncar_en_el_limite(): void
    {
        // 94,99 truncado a un decimal = 94,9 (Alto); con mitad arriba = 95,0 (Superior).
        $c = ['componentes' => [['id' => 10, 'porcentaje' => 10000]]];
        $notas = [1 => 9499, 2 => 9499];
        $this->assertSame(self::ALTO, C::resultado($this->config($c + ['redondeo' => 'TRUNCAR']), [1 => 10, 2 => 10], $notas)['id_escala']);
        $this->assertSame(self::SUPERIOR, C::resultado($this->config($c), [1 => 10, 2 => 10], $notas)['id_escala']);
    }

    public function test_float_con_error_binario_se_lee_exacto(): void
    {
        // 0,1 + 0,2 = 0,30000000000000004 en float; 88,95 no existe exacto en binario.
        $this->assertSame(30, C::aCentesimas(0.1 + 0.2));
        $this->assertSame(8895, C::aCentesimas(88.95));
        $this->assertSame(9490, C::aCentesimas(94.9));
    }

    public function test_peor_caso_de_tamano_sin_desbordar(): void
    {
        // Máxima de decimal(6,2) y 10 componentes con 11 a 20 notas (mcm grande): sigue exacto y entero.
        $componentes = [];
        $act = [];
        $notas = [];
        $id = 1;
        foreach (range(11, 20) as $i => $n) {
            $componentes[] = ['id' => $i + 1, 'porcentaje' => 1000];
            for ($k = 0; $k < $n; $k++, $id++) {
                $act[$id] = $i + 1;
                $notas[$id] = 999999;
            }
        }
        $config = ['minima' => 0, 'maxima' => 999999, 'decimales' => 2, 'redondeo' => 'MITAD_ARRIBA', 'componentes' => $componentes, 'rangos' => [['id_escala' => 1, 'desde' => 0]]];
        $r = C::resultado($config, $act, $notas);
        $this->assertSame(999999, $r['definitiva']);
        $this->assertIsInt($r['acumulado']);
        $this->assertSame(1, $r['id_escala']);
    }

    public function test_parcial_no_tiene_desempeno_aunque_el_acumulado_caiga_en_un_rango(): void
    {
        // Todo PCP y Final con 100, sin Actitudinal: acumulado 90 (Alto), pero sin definitiva ni desempeño.
        $r = C::resultado($this->config(), self::ACTIVIDADES, [1 => 10000, 2 => 10000, 3 => 10000, 4 => 10000]);
        $this->assertSame(C::PARCIAL, $r['estado']);
        $this->assertSame(9000, $r['acumulado']);
        $this->assertNull($r['definitiva']);
        $this->assertNull($r['id_escala']);
    }

    public function test_muchas_notas_sin_desbordar(): void
    {
        // 20 notas por componente con cantidades distintas (mcm grande): sigue exacto.
        $act = [];
        $notas = [];
        $id = 1;
        foreach ([10 => 19, 20 => 17, 30 => 13] as $comp => $n) {
            for ($i = 0; $i < $n; $i++, $id++) {
                $act[$id] = $comp;
                $notas[$id] = 9999;
            }
        }
        $r = C::resultado($this->config(['decimales' => 2]), $act, $notas);
        $this->assertSame(9999, $r['definitiva']);
    }
}
