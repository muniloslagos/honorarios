<?php
declare(strict_types=1);

// Queries using this predicate must name the agreements alias "a".
const AGREEMENT_WITHOUT_REPORTS = 'NOT EXISTS (
    SELECT 1 FROM monthly_reports r WHERE r.agreement_id = a.id
) AND NOT EXISTS (
    SELECT 1 FROM monthly_report_files f
    INNER JOIN monthly_reports r ON r.id = f.report_id
    WHERE f.stored_path = a.pdf_path AND r.honorario_user_id = a.honorario_user_id
)';

function lockOwnedAgreement(PDO $pdo, int $agreementId, int $userId): bool
{
    $lock = $pdo->prepare('SELECT id FROM agreements WHERE id = ? AND honorario_user_id = ? FOR UPDATE');
    $lock->execute([$agreementId, $userId]);
    return $lock->fetchColumn() !== false;
}
