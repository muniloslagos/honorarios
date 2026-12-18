<?php
declare(strict_types=1);

function reportAgreementMonthlyCount(string $start, string $end): int
{
    if (!preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])-[0-9]{2}$/D', $start)
        || !preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])-[0-9]{2}$/D', $end) || $start > $end) return 0;
    return ((int) substr($end, 0, 4) - (int) substr($start, 0, 4)) * 12
        + (int) substr($end, 5, 2) - (int) substr($start, 5, 2) + 1;
}

function reportAgreementPaymentRange(array $agreement, mixed $from, mixed $until): array
{
    $start = (string) ($agreement['start_date'] ?? '');
    $end = (string) ($agreement['end_date'] ?? '');
    $total = (int) ($agreement['installments_total'] ?? 0);
    $months = reportAgreementMonthlyCount($start, $end);
    if ($months === 0 || $total <= 0 || $total === $months) return [null, null];
    if ($total === 1) return [$start, $end];

    $startMonth = substr($start, 0, 7);
    $endMonth = substr($end, 0, 7);
    $monthPattern = '/^[0-9]{4}-(0[1-9]|1[0-2])$/D';
    if (!is_string($from) || !is_string($until) || !preg_match($monthPattern, $from) || !preg_match($monthPattern, $until)) {
        throw new RuntimeException('Indica el mes de inicio y el mes de término de las actividades.');
    }
    if ($from > $until || $from < $startMonth || $until > $endMonth) {
        throw new RuntimeException('El período de actividades debe estar en orden y dentro de la vigencia del convenio.');
    }
    return [max($start, $from . '-01'), min($end, (new DateTimeImmutable($until . '-01'))->format('Y-m-t'))];
}
