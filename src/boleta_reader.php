<?php
declare(strict_types=1);

function boletaFieldsFromText(string $text): array
{
    $text = strtr($text, ["\u{00A0}" => ' ', "\u{202F}" => ' ', "\r\n" => "\n", "\r" => "\n"]);
    if (!preg_match('/boleta\s+de\s+honorarios/iu', $text)) return [];

    $fields = [];
    if (preg_match('/\bN[ \t]*[°ºo.]+[ \t]*:?[ \t]*(\d{1,15})(?!\d)/iu', $text, $match)) {
        $fields['boleta_number'] = $match[1];
    }
    if (preg_match('~\bFecha[ \t]*:[ \t]*(\d{1,2})(?:[ \t]+de[ \t]+|[/.-])([a-z]+|\d{1,2})(?:[ \t]+de[ \t]+|[/.-])(\d{4})\b~i', $text, $match)) {
        $months = array_flip(explode(' ', 'enero febrero marzo abril mayo junio julio agosto septiembre octubre noviembre diciembre'));
        $month = ctype_digit($match[2]) ? (int) $match[2] : (isset($months[strtolower($match[2])]) ? $months[strtolower($match[2])] + 1 : 0);
        if (checkdate($month, (int) $match[1], (int) $match[3])) {
            $fields['boleta_date'] = sprintf('%04d-%02d-%02d', (int) $match[3], $month, (int) $match[1]);
        }
    }
    // Match the payable Total, not Total Honorarios or the withholding line.
    if (preg_match('/^[ \t]*Total(?:[ \t]+l[ií]quido)?[ \t]*:[ \t$]*(?:\n[ \t$]*)?(\d{1,3}(?:[., ]\d{3})+|\d+)[ \t]*(?:\.-)?[ \t]*$/imu', $text, $match)) {
        $amount = preg_replace('/\D/', '', $match[1]);
        if (strlen($amount) <= 12 && (int) $amount > 0) $fields['boleta_amount'] = (int) $amount;
    }
    return $fields;
}

function readBoletaWithPhp(string $path): array
{
    $autoload = __DIR__ . '/../dependencies/boleta/vendor/autoload.php';
    if (!is_file($autoload)) return [];
    try {
        require_once $autoload;
        $config = new \Smalot\PdfParser\Config();
        $config->setDecodeMemoryLimit(16 * 1024 * 1024);
        return boletaFieldsFromText((new \Smalot\PdfParser\Parser([], $config))->parseFile($path)->getText(1));
    } catch (Throwable $e) {
        // Password-protected or unreadable documents can still be entered manually.
        return [];
    }
}

function readBoletaWithPython(string $path): array
{
    if (!function_exists('proc_open')) return [];
    try {
        $process = @proc_open([
            envValue('BOLETA_PYTHON', 'python'), __DIR__ . '/boleta_ocr.py', $path, envValue('BOLETA_TESSERACT', 'tesseract'),
        ], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'a']], $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) return [];
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1], 8192);
        fclose($pipes[1]);
        $status = proc_close($process);
        $result = is_string($output) ? json_decode($output, true) : null;
        return $status === 0 && is_array($result)
            ? array_intersect_key($result, array_flip(['boleta_number', 'boleta_date', 'boleta_amount'])) : [];
    } catch (Throwable $e) {
        return [];
    }
}

function readBoletaFields(string $path): array
{
    $fields = readBoletaWithPython($path);
    return count($fields) < 3 ? $fields + readBoletaWithPhp($path) : $fields;
}
