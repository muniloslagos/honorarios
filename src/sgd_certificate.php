<?php
declare(strict_types=1);

require_once __DIR__ . '/sgd.php';

function sgdStorageAvailable(PDO $pdo): bool
{
    static $available = null;
    if (is_bool($available)) return $available;
    try {
        $pdo->query('SELECT 1 FROM certificate_sgd_submissions LIMIT 1');
        $available = true;
    } catch (PDOException $e) {
        $available = false;
    }
    return $available;
}

function sgdRequireStorage(PDO $pdo): void
{
    if (!sgdStorageAvailable($pdo)) {
        throw new RuntimeException('La integración SGD aún no está instalada en la base de datos. Ejecuta database/sql/migration_015_sgd_certificates.sql.');
    }
}

function sgdCertificate(PDO $pdo, int $reportId, int $honorarioUserId): array
{
    $stmt = $pdo->prepare("SELECT r.id AS report_id, r.status, f.id AS certificate_file_id,
                                 f.original_name, f.stored_path, f.size_bytes
                          FROM monthly_reports r
                          INNER JOIN monthly_report_files f
                            ON f.id = (SELECT cf.id FROM monthly_report_files cf
                                       WHERE cf.report_id = r.id AND cf.file_type = 'CERTIFICADO'
                                       ORDER BY cf.id DESC LIMIT 1)
                          WHERE r.id = :report AND r.honorario_user_id = :user
                            AND (r.status IN ('APROBADO', 'APROBADO_PAGO') OR r.director_signed_at IS NOT NULL)
                          LIMIT 1");
    $stmt->execute(['report' => $reportId, 'user' => $honorarioUserId]);
    $certificate = $stmt->fetch();
    if ($certificate === false) {
        throw new RuntimeException('El certificado definitivo no está disponible para este informe.');
    }
    return $certificate;
}

// El registro de integración conserva el ID del archivo asociado, sea certificado o informe.
function sgdManualReport(PDO $pdo, int $reportId, int $honorarioUserId): array
{
    $stmt = $pdo->prepare("SELECT r.id AS report_id,r.status,r.honorario_user_id,r.boleta_number,r.boleta_date,r.boleta_amount,
        f.id AS certificate_file_id,f.original_name,f.stored_path,f.size_bytes,
        (SELECT COUNT(DISTINCT x.file_type) FROM monthly_report_files x WHERE x.report_id=r.id AND x.file_type IN ('BOLETA','DECRETO','CONVENIO_FIRMADO')) AS attachments
        FROM monthly_reports r INNER JOIN monthly_report_files f ON f.id=(SELECT MAX(x.id) FROM monthly_report_files x WHERE x.report_id=r.id AND x.file_type='RESPALDO')
        WHERE r.id=:report AND r.honorario_user_id=:user AND r.source_type='MANUAL'
          AND r.status IN ('BORRADOR','RECHAZADO','ENVIADO','SGD_PENDIENTE','ENVIADO_SGD') LIMIT 1");
    $stmt->execute(['report'=>$reportId,'user'=>$honorarioUserId]);
    $report = $stmt->fetch();
    if (!$report) throw new RuntimeException('El informe manual no está disponible para enviar al SGD.');
    if (trim((string)$report['boleta_number']) === '' || trim((string)$report['boleta_date']) === '' || (float)$report['boleta_amount'] <= 0 || (int)$report['attachments'] !== 3) {
        throw new RuntimeException('Completa los datos de la boleta y adjunta el informe firmado, decreto, convenio y boleta antes de enviarlo al SGD.');
    }
    return $report;
}

function sgdReportDocument(PDO $pdo, int $reportId, int $userId, bool $manual): array
{
    return $manual ? sgdManualReport($pdo, $reportId, $userId) : sgdCertificate($pdo, $reportId, $userId);
}

function sgdSubmissionForCertificate(PDO $pdo, int $certificateFileId): ?array
{
    sgdRequireStorage($pdo);
    $stmt = $pdo->prepare('SELECT * FROM certificate_sgd_submissions WHERE certificate_file_id = :file LIMIT 1');
    $stmt->execute(['file' => $certificateFileId]);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

function sgdAbsoluteUploadPath(string $storedPath): string
{
    $uploads = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads');
    $candidate = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $storedPath));
    if ($uploads === false || $candidate === false
        || !str_starts_with($candidate, $uploads . DIRECTORY_SEPARATOR)
        || !is_file($candidate)) {
        throw new RuntimeException('No se encontró el PDF en el almacenamiento autorizado.');
    }
    return $candidate;
}

/** Persiste una copia inmutable antes del POST para que todo reintento use exactamente los mismos bytes. */
function sgdCreateCertificateSubmission(
    PDO $pdo,
    array $certificate,
    string $mailboxId,
    string $documentTypeId,
    string $matter,
    bool $manual = false
): array {
    $existing = sgdSubmissionForCertificate($pdo, (int) $certificate['certificate_file_id']);
    if ($existing !== null) return $existing;

    $source = sgdAbsoluteUploadPath((string) $certificate['stored_path']);
    $size = filesize($source);
    if ($size === false || $size < 1 || file_get_contents($source, false, null, 0, 5) !== '%PDF-') throw new RuntimeException('El archivo no es un PDF válido.');
    if ($size > 20 * 1024 * 1024) throw new RuntimeException('El PDF supera el máximo de 20 MiB permitido por el SGD.');

    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT status FROM monthly_reports WHERE id = :id FOR UPDATE');
        $lock->execute(['id' => (int) $certificate['report_id']]);
        $lockedStatus = $lock->fetchColumn();
        $existing = sgdSubmissionForCertificate($pdo, (int) $certificate['certificate_file_id']);
        if ($existing !== null) {
            $pdo->commit();
            return $existing;
        }
        if ($manual) {
            $current = sgdManualReport($pdo, (int)$certificate['report_id'], (int)$certificate['honorario_user_id']);
            if ((int)$current['certificate_file_id'] !== (int)$certificate['certificate_file_id']
                || !in_array($lockedStatus, ['BORRADOR','RECHAZADO','ENVIADO','SGD_PENDIENTE'], true)) {
                throw new RuntimeException('El informe cambió durante el envío. Vuelve a revisarlo.');
            }
        }
        $versionStmt = $pdo->prepare('SELECT COALESCE(MAX(version), 0) + 1 FROM certificate_sgd_submissions WHERE report_id = :report');
        $versionStmt->execute(['report' => (int) $certificate['report_id']]);
        $version = max(1, (int) $versionStmt->fetchColumn());
        $reference = sprintf($manual ? 'HON-INF-%08d-V%03d' : 'HON-CERT-%08d-V%03d', (int) $certificate['report_id'], $version);

        $relativeDir = $manual ? 'uploads/sgd/manual_reports' : 'uploads/sgd/certificates';
        $targetDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativeDir);
        if (!is_dir($targetDir) && !mkdir($targetDir, 0775, true) && !is_dir($targetDir)) {
            throw new RuntimeException('No fue posible crear el respaldo inmutable para el SGD.');
        }
        $relativePath = $relativeDir . '/' . $reference . '.pdf';
        $target = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        if (!copy($source, $target)) throw new RuntimeException('No fue posible respaldar el PDF para el SGD.');
        $hash = hash_file('sha256', $target);
        if ($hash === false) throw new RuntimeException('No fue posible verificar el PDF preparado para el SGD.');

        $insert = $pdo->prepare('INSERT INTO certificate_sgd_submissions
            (report_id, certificate_file_id, version, external_reference, mailbox_id, document_type_id,
             matter, pdf_sha256, pdf_original_name, pdf_snapshot_path)
            VALUES (:report,:file,:version,:reference,:mailbox,:type,:matter,:hash,:name,:path)');
        $insert->execute([
            'report' => (int) $certificate['report_id'], 'file' => (int) $certificate['certificate_file_id'],
            'version' => $version, 'reference' => $reference, 'mailbox' => $mailboxId,
            'type' => $documentTypeId, 'matter' => $matter !== '' ? $matter : null,
            'hash' => $hash, 'name' => (string) $certificate['original_name'], 'path' => $relativePath,
        ]);
        $id = (int) $pdo->lastInsertId();
        if ($manual) {
            // Evita duplicar la firma en Honorarios cuando el resultado del POST sea incierto.
            $pdo->prepare("UPDATE monthly_reports SET status='SGD_PENDIENTE' WHERE id=:report")->execute(['report'=>(int)$certificate['report_id']]);
            $pdo->prepare("UPDATE signature_requests SET status='ANULADO' WHERE report_id=:report AND status='PENDIENTE'")->execute(['report'=>(int)$certificate['report_id']]);
        }
        $pdo->commit();
        $stmt = $pdo->prepare('SELECT * FROM certificate_sgd_submissions WHERE id = :id');
        $stmt->execute(['id' => $id]);
        return (array) $stmt->fetch();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (isset($target) && is_file($target)) @unlink($target);
        throw $e;
    }
}

function sgdAssertSameSubmissionData(array $submission, string $mailboxId, string $documentTypeId, string $matter): void
{
    if ((string) $submission['mailbox_id'] !== $mailboxId
        || (string) $submission['document_type_id'] !== $documentTypeId
        || trim((string) ($submission['matter'] ?? '')) !== $matter) {
        throw new RuntimeException('Este documento ya tiene un intento de envío. Para conservar la idempotencia debes reintentar con el mismo buzón, tipo documental y materia.');
    }
}
