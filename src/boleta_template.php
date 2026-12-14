<?php
declare(strict_types=1);

function getBoletaTemplate(PDO $pdo): array
{
    try {
        $value = $pdo->query('SELECT template_json FROM boleta_ocr_settings WHERE id=1')->fetchColumn();
        return ['available' => true, 'zones' => $value ? json_decode((string) $value, true) : null];
    } catch (PDOException $e) {
        if (($e->errorInfo[0] ?? '') !== '42S02') throw $e;
        return ['available' => false, 'zones' => null];
    }
}

function validateBoletaZones(array $submitted): array
{
    $zones = [];
    foreach (['boleta_number', 'boleta_date', 'boleta_amount'] as $name) {
        $zone = [];
        foreach (['x', 'y', 'w', 'h'] as $key) {
            $value = $submitted[$name][$key] ?? null;
            if (!is_scalar($value) || !is_numeric($value) || !is_finite((float) $value) || (float) $value < 0 || (float) $value > 100) {
                throw new RuntimeException('Marca las tres zonas dentro de la primera página.');
            }
            $zone[$key] = (float) $value;
        }
        if ($zone['w'] < 1 || $zone['h'] < 1 || $zone['x'] + $zone['w'] > 100.001 || $zone['y'] + $zone['h'] > 100.001) {
            throw new RuntimeException('Cada zona debe medir al menos 1 % y quedar dentro de la página.');
        }
        $zones[$name] = $zone;
    }
    return $zones;
}
