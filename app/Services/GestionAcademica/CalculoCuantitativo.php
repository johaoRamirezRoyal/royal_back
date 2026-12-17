<?php

namespace App\Services\GestionAcademica;

use App\Models\GestionAcademica\SistemaEvaluacion;

/**
 * Motor de las notas cuantitativas: lógica pura, sin base de datos. Es el único lugar que calcula
 * promedios, definitivas y el desempeño de una nota; la planilla, la vista del curso y el boletín lo
 * llaman a él (el frontend solo muestra lo que devuelve el backend).
 *
 * Todo en enteros: las notas en centésimas (88,95 → 8895) y los porcentajes en centésimas de
 * punto (65 % → 6500). Con float, 88,95 puede quedar en 88,9499… y redondear al desempeño de
 * abajo, justo en un límite. Los promedios se suman como fracciones exactas y se redondea una sola
 * vez, al final.
 *
 * Configuración que recibe (`$config`), ya en enteros (ver NotasCuantitativasService::configDe):
 *   minima, maxima: centésimas · decimales: 0..2 · redondeo: MITAD_ARRIBA | TRUNCAR
 *   componentes: [{ id, porcentaje (centésimas de punto) }] (solo los activos)
 *   rangos: [{ id_escala, desde (centésimas) }]
 */
final class CalculoCuantitativo
{
    public const COMPLETA = 'COMPLETA';
    public const PARCIAL = 'PARCIAL';
    public const SIN_NOTAS = 'SIN_NOTAS';

    /** 100 % en centésimas de punto. */
    public const CIEN = 10000;

    /** Mayor valor que cabe en decimal(6,2). */
    public const TOPE = 999999;

    /** "88,95" | "88.95" | 88.95 | 88 → 8895 / 8800. null si no es un número positivo con hasta 2 decimales. */
    public static function aCentesimas(string|int|float|null $valor): ?int
    {
        if ($valor === null || (is_float($valor) && ! is_finite($valor))) {
            return null;
        }
        $texto = trim((string) $valor);
        if (! preg_match('/^(\d{1,4})(?:[.,](\d{1,2}))?$/', $texto, $m)) {
            return null;
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
    }

    /** Centésimas → número para la API (8890 → 88.9). */
    public static function aNumero(?int $centesimas): ?float
    {
        return $centesimas === null ? null : $centesimas / 100;
    }

    /** Centésimas → texto para un mensaje (8890 → "88,9"). */
    public static function texto(int $centesimas): string
    {
        return str_replace('.', ',', (string) ($centesimas / 100));
    }

    /** Cuántos decimales usa una nota (8800 → 0, 8890 → 1, 8895 → 2). */
    public static function decimalesDe(int $centesimas): int
    {
        return $centesimas % 100 === 0 ? 0 : ($centesimas % 10 === 0 ? 1 : 2);
    }

    /**
     * Redondea la fracción num/den (en centésimas) a `$decimales` decimales; devuelve centésimas.
     * Solo valores positivos (las notas no son negativas).
     */
    public static function redondear(int $num, int $den, int $decimales, string $regla): int
    {
        $paso = 10 ** (2 - $decimales); // centésimas por unidad del último decimal
        $d = $den * $paso;
        $q = $regla === SistemaEvaluacion::TRUNCAR ? intdiv($num, $d) : intdiv(2 * $num + $d, 2 * $d);

        return $q * $paso;
    }

    /**
     * Desempeño (id_escala) de una nota: el rango con el mayor "desde" que no la supera. Cada
     * desempeño va de su "desde" (incluido) al del siguiente (excluido); el más alto llega hasta la
     * máxima (incluida). Fuera de [mínima, máxima]: null.
     */
    public static function desempeno(array $config, int $valor): ?int
    {
        if ($valor < $config['minima'] || $valor > $config['maxima']) {
            return null;
        }
        $id = null;
        $mejor = null;
        foreach ($config['rangos'] as $r) {
            if ($r['desde'] <= $valor && ($mejor === null || $r['desde'] > $mejor)) {
                [$mejor, $id] = [$r['desde'], $r['id_escala']];
            }
        }

        return $id;
    }

    /**
     * Los rangos ordenados con su límite superior para mostrar: el inicio del siguiente menos un paso
     * de los decimales del sistema (70 → 88,9 con un decimal); el último llega a la máxima.
     *
     * @return array<int, array{id_escala: int, desde: int, hasta: int}>
     */
    public static function rangosConHasta(array $config): array
    {
        $rangos = $config['rangos'];
        usort($rangos, fn ($a, $b) => $a['desde'] <=> $b['desde']);
        $paso = 10 ** (2 - $config['decimales']);

        return array_map(fn ($r, $i) => [
            'id_escala' => $r['id_escala'],
            'desde' => $r['desde'],
            'hasta' => isset($rangos[$i + 1]) ? $rangos[$i + 1]['desde'] - $paso : $config['maxima'],
        ], $rangos, array_keys($rangos));
    }

    /** Por qué una nota no vale en este sistema, o null si vale. */
    public static function errorDeNota(array $config, string|int|float|null $valor): ?string
    {
        $c = self::aCentesimas($valor);
        if ($c === null) {
            return 'No es una nota válida.';
        }
        if ($c < $config['minima'] || $c > $config['maxima']) {
            return 'La nota debe estar entre '.self::texto($config['minima']).' y '.self::texto($config['maxima']).'.';
        }
        if (self::decimalesDe($c) > $config['decimales']) {
            return $config['decimales'] === 0 ? 'La nota no lleva decimales.' : "La nota lleva máximo {$config['decimales']} ".($config['decimales'] === 1 ? 'decimal.' : 'decimales.');
        }

        return null;
    }

    /**
     * Por qué la configuración no es válida, o null si lo es: escala, decimales, componentes que
     * suman 100 % y rangos que empiezan en la mínima, distintos y dentro de la escala.
     */
    public static function errorDeConfiguracion(array $config): ?string
    {
        [$min, $max, $dec] = [$config['minima'], $config['maxima'], $config['decimales']];
        if ($dec < 0 || $dec > 2) {
            return 'Los decimales van de 0 a 2.';
        }
        if ($min < 0 || $max > self::TOPE || $min >= $max) {
            return 'La nota mínima debe ser menor que la máxima.';
        }
        if (self::decimalesDe($min) > $dec || self::decimalesDe($max) > $dec) {
            return 'La nota mínima y la máxima no pueden tener más decimales que los configurados.';
        }

        if (! $config['componentes']) {
            return 'Agrega al menos un componente activo.';
        }
        foreach ($config['componentes'] as $c) {
            if ($c['porcentaje'] <= 0) {
                return 'Cada componente activo debe tener un porcentaje mayor que 0.';
            }
        }
        $suma = array_sum(array_column($config['componentes'], 'porcentaje'));
        if ($suma !== self::CIEN) {
            return 'Los porcentajes de los componentes activos suman '.self::texto($suma).' %: deben sumar 100 %.';
        }

        $desdes = array_column($config['rangos'], 'desde');
        if (! $desdes) {
            return 'Define desde qué nota empieza cada desempeño.';
        }
        if (count($desdes) !== count(array_unique($desdes))) {
            return 'Dos desempeños no pueden empezar en la misma nota.';
        }
        if (min($desdes) !== $min) {
            return 'El desempeño más bajo debe empezar en la nota mínima ('.self::texto($min).').';
        }
        foreach ($desdes as $d) {
            if ($d >= $max) {
                return 'Cada desempeño debe empezar por debajo de la nota máxima ('.self::texto($max).').';
            }
            if (self::decimalesDe($d) > $dec) {
                return 'Los límites de los desempeños no pueden tener más decimales que los configurados.';
            }
        }

        return null;
    }

    /**
     * Resultado de un estudiante en una planilla.
     *
     * - Promedio de un componente: media de sus notas registradas (null sin ninguna; nunca 0).
     * - Acumulado: Σ promedio × porcentaje de los componentes que ya tienen notas.
     * - Estado: COMPLETA (cada componente tiene actividades y todas tienen nota), SIN_NOTAS (ninguna)
     *   o PARCIAL. Un componente sin actividades no deja completar la planilla.
     * - Definitiva y desempeño: solo en COMPLETA (entonces la definitiva es el acumulado).
     *
     * @param  array<int, int>  $actividades  id_actividad → id_componente (las activas)
     * @param  array<int, int>  $notas  id_actividad → centésimas (las registradas)
     * @return array{componentes: array<int, array{promedio: ?int, registradas: int, total: int}>, acumulado: ?int, definitiva: ?int, estado: string, id_escala: ?int}
     */
    public static function resultado(array $config, array $actividades, array $notas): array
    {
        $componentes = [];
        $num = 0;
        $den = 1;
        $conNotas = false;
        $completa = true;

        foreach ($config['componentes'] as $c) {
            $ids = array_keys($actividades, $c['id'], true);
            $valores = array_values(array_intersect_key($notas, array_flip($ids)));
            $k = count($valores);
            $suma = array_sum($valores);
            $componentes[$c['id']] = [
                'promedio' => $k ? self::redondear($suma, $k, $config['decimales'], $config['redondeo']) : null,
                'registradas' => $k,
                'total' => count($ids),
            ];
            $completa = $completa && $ids && $k === count($ids);
            if ($k === 0) {
                continue;
            }
            $conNotas = true;
            // Suma exacta de fracciones: (suma / k) × porcentaje / 100 %, en centésimas.
            [$a, $b] = self::reducir($suma * $c['porcentaje'], $k * self::CIEN);
            $l = intdiv($den, self::mcd($den, $b)) * $b;
            $num = $num * intdiv($l, $den) + $a * intdiv($l, $b);
            $den = $l;
        }

        $acumulado = $conNotas ? self::redondear($num, $den, $config['decimales'], $config['redondeo']) : null;
        $estado = ! $conNotas ? self::SIN_NOTAS : ($completa ? self::COMPLETA : self::PARCIAL);
        $definitiva = $estado === self::COMPLETA ? $acumulado : null;

        return [
            'componentes' => $componentes,
            'acumulado' => $acumulado,
            'definitiva' => $definitiva,
            'estado' => $estado,
            'id_escala' => $definitiva === null ? null : self::desempeno($config, $definitiva),
        ];
    }

    private static function mcd(int $a, int $b): int
    {
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return $a;
    }

    /** @return array{int, int} */
    private static function reducir(int $num, int $den): array
    {
        $g = self::mcd($num, $den);

        return [intdiv($num, $g), intdiv($den, $g)];
    }
}
