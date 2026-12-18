<?php
declare(strict_types=1);

function agreementReportPeriodIssue(int $year, int $month, string $start, string $end): string
{
    $period = sprintf('%04d-%02d', $year, $month);
    if ($start === '' || $end === '' || $start > $end
        || $period < substr($start, 0, 7) || $period > substr($end, 0, 7)) {
        return 'El mes y año del informe deben estar dentro de la vigencia del convenio.';
    }
    return '';
}

function suggestAgreementReportPeriod(string $start, string $end, array $usedPeriods): int
{
    $first = new DateTimeImmutable(substr($start, 0, 7) . '-01');
    $limit = (int) str_replace('-', '', substr($end, 0, 7));
    $used = array_fill_keys($usedPeriods, true);
    $last = $used ? max(array_keys($used)) : 0;
    if ($last > 0) {
        $next = (new DateTimeImmutable(sprintf('%04d-%02d-01', intdiv($last, 100), $last % 100)))->modify('+1 month');
        $candidate = (int) $next->format('Ym');
        if ($next >= $first && $candidate <= $limit) return $candidate;
    }
    for ($date = $first; ($candidate = (int) $date->format('Ym')) <= $limit; $date = $date->modify('+1 month')) {
        if (!isset($used[$candidate])) return $candidate;
    }
    return 0;
}

function reportPeriodDateIssue(int $year, int $month, array $dates): string
{
    if (!checkdate($month, 1, $year)) return 'El período del informe no es válido.';
    $firstDay = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
    $lastDay = $firstDay->format('Y-m-t');
    foreach ($dates as $label => $date) {
        $date = trim((string) $date);
        if ($date === '') continue;
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) return "La fecha $label no es válida.";
        if ($date > $lastDay) return "La fecha $label ({$parsed->format('d-m-Y')}) no puede ser posterior al último día del mes informado ({$firstDay->format('t-m-Y')}).";
    }
    return '';
}

function savedReportPeriodDateIssue(PDO $pdo, int $reportId, int $userId): string
{
    $stmt = $pdo->prepare('SELECT r.report_year, r.report_month, a.agreement_date, COALESCE(d.decree_date, r.decree_date) AS decree_date,
        COALESCE(a.start_date, r.agreement_start_date) AS start_date
        FROM monthly_reports r LEFT JOIN agreements a ON a.id=r.agreement_id
        LEFT JOIN decrees d ON d.id=a.decree_id WHERE r.id=? AND r.honorario_user_id=?');
    $stmt->execute([$reportId, $userId]);
    $row = $stmt->fetch();
    if (!$row) return 'Informe no encontrado.';
    return reportPeriodDateIssue((int) $row['report_year'], (int) $row['report_month'], [
        'del convenio' => $row['agreement_date'], 'del decreto' => $row['decree_date'], 'de inicio de vigencia' => $row['start_date'],
    ]);
}
