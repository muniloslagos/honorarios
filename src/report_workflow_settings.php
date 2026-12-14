<?php
declare(strict_types=1);

function reportSgdSetting(PDO $pdo): ?bool
{
    try {
        $value = $pdo->query('SELECT sgd_enabled FROM report_workflow_settings WHERE id=1')->fetchColumn();
        return $value === false || (int) $value === 1;
    } catch (PDOException $e) {
        if (($e->errorInfo[0] ?? '') === '42S02') return null;
        throw $e;
    }
}
