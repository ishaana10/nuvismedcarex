<?php

namespace ClinicFlow\Services;

/**
 * Units and sanity checks for the vital signs a clinician types in.
 *
 * Fiji works in kilograms, centimetres and degrees Celsius, so that is the
 * default. A clinic that charts in pounds, inches and Fahrenheit can switch
 * (Administration > Clinic profile). The checks catch slips such as a
 * pulse of 900 or a temperature of 99 °C that would otherwise go straight
 * into the chart.
 */
final class VitalsUnits
{
    public const METRIC = 'metric';
    public const IMPERIAL = 'imperial';

    public static function normalize(?string $value): string
    {
        return $value === self::IMPERIAL ? self::IMPERIAL : self::METRIC;
    }

    /** This clinic's choice (metric unless it has said otherwise). */
    public static function current(): string
    {
        try {
            return self::normalize(function_exists('nxSetting') ? (string) nxSetting('vitals_units', '') : '');
        } catch (\Throwable $e) {
            return self::METRIC; // settings unreachable: the Fiji default
        }
    }

    /** Labels, example values and limits for the entry form. */
    public static function spec(string $system): array
    {
        return $system === self::IMPERIAL
            ? [
                'temp'   => ['unit' => '°F',  'placeholder' => '98.6', 'min' => 86,  'max' => 113, 'step' => '0.1'],
                'weight' => ['unit' => 'lb',  'placeholder' => '145',  'min' => 1,   'max' => 1100, 'step' => '0.1'],
                'height' => ['unit' => 'in',  'placeholder' => '66',   'min' => 8,   'max' => 102, 'step' => '0.5'],
                'sugar'  => ['unit' => 'mg/dL', 'placeholder' => '95 mg/dL'],
            ]
            : [
                'temp'   => ['unit' => '°C',  'placeholder' => '36.8', 'min' => 30,  'max' => 45,  'step' => '0.1'],
                'weight' => ['unit' => 'kg',  'placeholder' => '70',   'min' => 0.3, 'max' => 500, 'step' => '0.1'],
                'height' => ['unit' => 'cm',  'placeholder' => '165',  'min' => 20,  'max' => 260, 'step' => '0.5'],
                'sugar'  => ['unit' => 'mmol/L', 'placeholder' => '5.4 mmol/L'],
            ];
    }

    /** Body mass index from a real weight and height, or null. */
    public static function bmi(?float $weight, ?float $height, string $system): ?float
    {
        if (!$weight || !$height || $weight <= 0 || $height <= 0) {
            return null;
        }
        $bmi = $system === self::IMPERIAL
            ? 703 * $weight / ($height * $height)
            : $weight / (($height / 100) ** 2);
        return round($bmi, 1);
    }

    /**
     * The first thing wrong with these readings, in words for the clinician,
     * or null when every reading that was entered is plausible.
     *
     * @param array<string,?string> $v blood_pressure, heart_rate, temperature, weight, height, respiratory_rate, oxygen_sat, sugar
     */
    public static function problem(array $v, string $system): ?string
    {
        $spec = self::spec($system);
        $has = static fn(string $k): bool => isset($v[$k]) && trim((string) $v[$k]) !== '';
        $num = static fn(string $k): ?float => is_numeric(str_replace(',', '.', (string) ($v[$k] ?? ''))) ? (float) str_replace(',', '.', (string) $v[$k]) : null;

        if ($has('blood_pressure')) {
            if (!preg_match('~^\s*(\d{2,3})\s*/\s*(\d{2,3})\s*$~', (string) $v['blood_pressure'], $m)) {
                return 'Enter blood pressure as two numbers, for example 120/80.';
            }
            [$sys, $dia] = [(int) $m[1], (int) $m[2]];
            if ($sys < 50 || $sys > 300 || $dia < 20 || $dia > 200 || $dia >= $sys) {
                return "Blood pressure {$sys}/{$dia} does not look right. Check both numbers.";
            }
        }

        $checks = [
            ['heart_rate',       'Heart rate',       20, 300, 'beats per minute'],
            ['respiratory_rate', 'Respiratory rate',  4,  80, 'breaths per minute'],
            ['oxygen_sat',       'Oxygen saturation', 50, 100, '%'],
            ['temperature',      'Temperature',       $spec['temp']['min'],   $spec['temp']['max'],   $spec['temp']['unit']],
            ['weight',           'Weight',            $spec['weight']['min'], $spec['weight']['max'], $spec['weight']['unit']],
            ['height',           'Height',            $spec['height']['min'], $spec['height']['max'], $spec['height']['unit']],
        ];
        foreach ($checks as [$key, $label, $min, $max, $unit]) {
            if (!$has($key)) {
                continue;
            }
            $n = $num($key);
            if ($n === null) {
                return "{$label} must be a number.";
            }
            if ($n < $min || $n > $max) {
                return "{$label} of " . rtrim(rtrim(number_format($n, 1, '.', ''), '0'), '.') . " {$unit} is outside the usual range ({$min} to {$max}). Check the value and the unit.";
            }
        }

        if ($has('sugar') && !preg_match('/\d/', (string) $v['sugar'])) {
            return 'Blood sugar needs a number, for example ' . $spec['sugar']['placeholder'] . '.';
        }
        return null;
    }
}
