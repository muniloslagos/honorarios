<?php
declare(strict_types=1);

require_once __DIR__ . '/src/auth.php';
require_once __DIR__ . '/src/honorario_data.php';
require_once __DIR__ . '/src/mailer.php';
require_once __DIR__ . '/src/convenio_report_pdf.php';
require_once __DIR__ . '/src/sgd_certificate.php';
require_once __DIR__ . '/src/report_workflow_settings.php';
require_once __DIR__ . '/src/report_period_dates.php';
require_once __DIR__ . '/src/report_payment.php';
require_once __DIR__ . '/src/agreement_edit.php';

$authUser = requireRole(ROLE_HONORARIO);
$_SESSION['report_annex_csrf'] ??= bin2hex(random_bytes(32));
$_SESSION['paper_archive_csrf'] ??= bin2hex(random_bytes(32));
$dbUser = ensureHonorarioDbUser($authUser);
$pdo = db();
require_once __DIR__ . '/src/boleta_template.php';
$reportSgdEnabled = reportSgdSetting($pdo) ?? true;
$sgdStorageReady = sgdStorageAvailable($pdo);

$configuredDirectionName = '';
$configuredDirectionId = (int) ($dbUser['direction_id'] ?? 0);
if ($configuredDirectionId > 0) {
    $directionStmt = $pdo->prepare('SELECT name FROM directions WHERE id = :id AND is_active = 1 LIMIT 1');
    $directionStmt->execute(['id' => $configuredDirectionId]);
    $configuredDirectionName = trim((string) ($directionStmt->fetchColumn() ?: ''));
}

$success = '';
$error = '';
$showCreateForm = false;
$selectedCreateSource = 'CONVENIO';
$createReportRetry = [];
$createReportValue = static function (string $field, string $default = '') use (&$createReportRetry): string {
    $value = $createReportRetry[$field] ?? $default;
    return htmlspecialchars(is_scalar($value) ? (string) $value : $default, ENT_QUOTES, 'UTF-8');
};
$selectedReportId = (int) ($_GET['report_id'] ?? 0);
if (($_GET['print_report'] ?? '') === '1' && $selectedReportId > 0) {
    $dateIssue = savedReportPeriodDateIssue($pdo, $selectedReportId, (int) $dbUser['id']);
    if ($dateIssue !== '') { http_response_code(422); header('Content-Type: text/plain; charset=UTF-8'); exit($dateIssue); }
}
$wizardStep = max(1, min(4, (int) ($_GET['step'] ?? 2)));
if (($_GET['notice'] ?? '') === 'paper_archived') {
    $success = 'Informe finalizado. El informe y el certificado firmados en papel quedaron archivados.';
} elseif ((string) ($_GET['notice'] ?? '') === 'activities_saved') {
    $success = 'Actividades y antecedentes de la boleta guardados correctamente.';
} elseif ((string) ($_GET['notice'] ?? '') === 'draft_saved') {
    $success = 'Borrador guardado correctamente. Puedes continuar ahora o regresar más tarde.';
} elseif ((string) ($_GET['notice'] ?? '') === 'manual_boleta_saved') {
    $success = 'Documentos y antecedentes de la boleta guardados correctamente.';
}

function sgdJsonResponse(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function pdfEscape(string $text): string
{
    $text = str_replace("\r", ' ', $text);
    $text = str_replace("\n", ' ', $text);
    $text = preg_replace('/\s+/', ' ', $text) ?? $text;
    $text = trim($text);
    if (function_exists('iconv')) {
        $text = iconv('UTF-8', 'ISO-8859-1//TRANSLIT//IGNORE', $text) ?: $text;
    }
    $text = str_replace('\\', '\\\\', $text);
    $text = str_replace('(', '\\(', $text);
    $text = str_replace(')', '\\)', $text);
    return $text;
}

function buildSimplePdf(array $lines): string
{
    $content = "BT\n/F1 11 Tf\n50 800 Td\n14 TL\n";
    foreach ($lines as $line) {
        $content .= '(' . pdfEscape($line) . ") Tj\nT*\n";
    }
    $content .= "ET\n";

    $objects = [];
    $objects[] = "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
    $objects[] = "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n";
    $objects[] = "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>\nendobj\n";
    $objects[] = "4 0 obj\n<< /Length " . strlen($content) . " >>\nstream\n" . $content . "endstream\nendobj\n";
    $objects[] = "5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n";

    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objects as $obj) {
        $offsets[] = strlen($pdf);
        $pdf .= $obj;
    }

    $xrefOffset = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
    $pdf .= "0000000000 65535 f \n";
    for ($i = 1; $i <= count($objects); $i++) {
        $pdf .= str_pad((string) $offsets[$i], 10, '0', STR_PAD_LEFT) . " 00000 n \n";
    }
    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n";
    $pdf .= "startxref\n" . $xrefOffset . "\n%%EOF";

    return $pdf;
}

function convenioActivitiesWithText(array $activities): array
{
    return array_filter($activities, static fn (array $activity): bool => trim((string) ($activity['activity_description'] ?? '')) !== '');
}

function prepareConvenioReportPdf(PDO $pdo, int $reportId, int $honorarioUserId): array
{
    $reportStmt = $pdo->prepare("SELECT * FROM monthly_reports
                                 WHERE id = :id
                                   AND honorario_user_id = :uid
                                   AND source_type = 'CONVENIO'
                                   AND status IN ('BORRADOR', 'RECHAZADO')
                                 LIMIT 1");
    $reportStmt->execute(['id' => $reportId, 'uid' => $honorarioUserId]);
    $report = $reportStmt->fetch();
    if ($report === false) {
        throw new RuntimeException('El informe no está disponible para preparar y firmar.');
    }

    $activityStmt = $pdo->prepare('SELECT COALESCE(NULLIF(a.function_title, \'\'), af.function_text) AS function_title,
                                          a.activity_description
                                   FROM monthly_report_activities a
                                   INNER JOIN monthly_reports r ON r.id = a.report_id
                                   LEFT JOIN agreement_functions af
                                     ON af.agreement_id = r.agreement_id
                                    AND af.sort_order = a.sort_order
                                   WHERE a.report_id = :id
                                   ORDER BY a.sort_order, a.id');
    $activityStmt->execute(['id' => $reportId]);
    $activities = $activityStmt->fetchAll();
    if (!$activities) {
        throw new RuntimeException('Guarda las actividades antes de firmar el informe.');
    }

    $pdf = buildConvenioReportPdf($report, convenioActivitiesWithText($activities));
    $dir = __DIR__ . '/uploads/reports/generated';
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('No fue posible crear la carpeta de informes.');
    }
    $name = 'informe_' . $reportId . '_' . date('YmdHis') . '.pdf';
    $fullPath = $dir . '/' . $name;
    if (file_put_contents($fullPath, $pdf, LOCK_EX) === false) {
        throw new RuntimeException('No fue posible preparar el PDF.');
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM monthly_report_files WHERE report_id = :id AND file_type = 'RESPALDO'")->execute(['id' => $reportId]);
        $insertFile = $pdo->prepare("INSERT INTO monthly_report_files (report_id, file_type, original_name, stored_path, mime_type, size_bytes)
                                     VALUES (:id, 'RESPALDO', :name, :path, 'application/pdf', :size)");
        $insertFile->execute([
            'id' => $reportId,
            'name' => $name,
            'path' => 'uploads/reports/generated/' . $name,
            'size' => strlen($pdf),
        ]);
        $fileId = (int) $pdo->lastInsertId();
        $pdo->prepare("UPDATE monthly_reports
                       SET status = 'BORRADOR', director_rejection_observation = NULL, observations = NULL
                       WHERE id = :id")->execute(['id' => $reportId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (is_file($fullPath)) unlink($fullPath);
        throw $e;
    }

    return ['file_id' => $fileId, 'name' => $name];
}
function paymentCertificateSigners(PDO $pdo, int $directionId, string $assignmentType): array
{
    $stmt = $pdo->prepare("SELECT p.id,u.full_name FROM director_directions dd
        JOIN director_profiles p ON p.id=dd.director_profile_id AND p.is_active=1
        JOIN system_users u ON u.id=p.system_user_id AND u.is_active=1 AND u.role='DIRECTOR'
        WHERE dd.direction_id=? AND dd.assignment_type=? ORDER BY dd.administrative_order,u.full_name,p.id");
    $stmt->execute([$directionId, $assignmentType]);
    return $stmt->fetchAll();
}

function paperReportSigners(PDO $pdo, int $directionId): array
{
    $options = [];
    foreach (['PRINCIPAL', 'SUBROGANTE'] as $type) {
        foreach (paymentCertificateSigners($pdo, $directionId, $type) as $person) {
            $options[(int) $person['id']] ??= $person + ['assignment_type' => $type];
        }
    }
    return $options;
}

function paperReportSignerRole(array $report, bool $substitute): string
{
    $role = ($report['mailbox_type'] ?? '') === 'DEPARTAMENTO' ? 'Jefe(a)' : 'Director(a)';
    $unit = trim((string) ($report['direction_name'] ?? $report['supervision_unit'] ?? ''));
    $unit = preg_replace('/^(Dirección|Departamento)\s+(de\s+)?/iu', '', $unit) ?? $unit;
    return $role . ($unit !== '' ? ' de ' . $unit : '') . ($substitute ? ' (subrogante)' : '');
}

if (($_GET['action'] ?? '') === 'preview_payment_certificate' && $selectedReportId > 0) {
    $dateIssue = savedReportPeriodDateIssue($pdo, $selectedReportId, (int) $dbUser['id']);
    if ($dateIssue !== '') { http_response_code(422); header('Content-Type: text/plain; charset=UTF-8'); exit($dateIssue); }
    $certificateStmt = $pdo->prepare("SELECT r.*, u.full_name AS honorario_name, u.run AS honorario_run,
        COALESCE(d.decree_date, r.decree_date) AS certificate_decree_date, dir.name AS direction_name, dir.mailbox_type
        FROM monthly_reports r JOIN system_users u ON u.id=r.honorario_user_id
        LEFT JOIN agreements a ON a.id=r.agreement_id LEFT JOIN decrees d ON d.id=a.decree_id
        LEFT JOIN directions dir ON dir.id=r.direction_id
        WHERE r.id=? AND r.honorario_user_id=?");
    $certificateStmt->execute([$selectedReportId, $dbUser['id']]);
    $paymentReport = $certificateStmt->fetch();
    if (!$paymentReport) { http_response_code(404); exit('Informe no disponible.'); }
    $directorName = '';
    $directorRole = paperReportSignerRole($paymentReport, false);
    $paperSignerId = (int) ($paymentReport['paper_signer_profile_id'] ?? 0);
    if (!$reportSgdEnabled && $paperSignerId > 0) {
        $signer = paperReportSigners($pdo, (int) $paymentReport['direction_id'])[$paperSignerId] ?? null;
        if ($signer === null) { http_response_code(422); exit('El firmante guardado ya no está habilitado para la unidad de este informe. Contacta a Administración.'); }
        $directorName = (string) $signer['full_name'];
        $directorRole = paperReportSignerRole($paymentReport, $signer['assignment_type'] === 'SUBROGANTE');
    } elseif (!$reportSgdEnabled) {
        $substituteId = filter_var($_GET['certificate_substitute'] ?? '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($substituteId === false) { http_response_code(422); exit('Selección de firmante no válida.'); }
        $directors = paymentCertificateSigners($pdo, (int) ($paymentReport['direction_id'] ?: $configuredDirectionId), $substituteId ? 'SUBROGANTE' : 'PRINCIPAL');
        if ($substituteId) {
            $directors = array_values(array_filter($directors, static fn(array $person): bool => (int) $person['id'] === $substituteId));
            $directorRole .= ' (subrogante)';
        }
        if (count($directors) !== 1) {
            http_response_code(422);
            exit($substituteId ? 'El subrogante seleccionado no está habilitado para esta unidad.' : 'Selecciona un subrogante habilitado o pide a Administración que configure un único titular para esta unidad.');
        }
        $directorName = (string) $directors[0]['full_name'];
    }
    $certificatePdf = buildPaymentCertificatePreview($paymentReport, $directorName, $directorRole);
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="certificado_pago_' . $selectedReportId . '.pdf"');
    header('Cache-Control: private, no-store');
    echo $certificatePdf;
    exit;
}

if (in_array((string) ($_GET['action'] ?? ''), ['preview_pdf', 'preview_draft_pdf'], true) && $selectedReportId > 0) {
    $livePreview = $_GET['action'] === 'preview_draft_pdf';
    if ($livePreview && ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals($_SESSION['report_annex_csrf'], (string) ($_POST['csrf'] ?? '')))) {
        http_response_code(403);
        exit('No se pudo autorizar la vista previa.');
    }
    $reportPreviewStmt = $pdo->prepare('SELECT r.*, dir.name AS direction_name, dir.mailbox_type
                                        FROM monthly_reports r LEFT JOIN directions dir ON dir.id=r.direction_id
                                        WHERE r.id = :id AND r.honorario_user_id = :uid
                                        LIMIT 1');
    $reportPreviewStmt->execute(['id' => $selectedReportId, 'uid' => $dbUser['id']]);
    $previewReport = $reportPreviewStmt->fetch();

    if ($previewReport === false) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Informe no encontrado.';
        exit;
    }

    $activityPreviewStmt = $pdo->prepare('SELECT COALESCE(NULLIF(a.function_title, \'\'), af.function_text) AS function_title,
                                                a.activity_description
                                         FROM monthly_report_activities a
                                         INNER JOIN monthly_reports r ON r.id = a.report_id
                                         LEFT JOIN agreement_functions af
                                           ON af.agreement_id = r.agreement_id
                                          AND af.sort_order = a.sort_order
                                         WHERE a.report_id = :id
                                         ORDER BY a.sort_order ASC, a.id ASC');
    $activityPreviewStmt->execute(['id' => $selectedReportId]);
    $activityRows = $activityPreviewStmt->fetchAll();
    if ($livePreview) {
        $draftTexts = $_POST['activity_texts'] ?? [];
        if ($previewReport['source_type'] !== 'CONVENIO' || !in_array($previewReport['status'], ['BORRADOR', 'RECHAZADO'], true) || !is_array($draftTexts)) {
            http_response_code(422);
            exit('El informe no está disponible para previsualizar cambios.');
        }
        $draftFunctions = $pdo->prepare('SELECT function_text FROM agreement_functions WHERE agreement_id = ? ORDER BY sort_order, id');
        $draftFunctions->execute([(int) $previewReport['agreement_id']]);
        $activityRows = [];
        foreach ($draftFunctions->fetchAll(PDO::FETCH_COLUMN) as $index => $functionText) {
            $text = $draftTexts[$index] ?? '';
            if (!is_string($text)) continue;
            if (strlen($text) > 65535) {
                http_response_code(422);
                exit('Una de las actividades supera el tamaño permitido para la vista previa.');
            }
            $activityRows[] = ['function_title' => $functionText, 'activity_description' => $text];
        }
        foreach (['boleta_number', 'boleta_date'] as $key) {
            if (isset($_POST[$key]) && is_string($_POST[$key])) $previewReport[$key] = substr($_POST[$key], 0, 100);
        }
        $amountRaw = trim((string) ($_POST['boleta_amount'] ?? ''));
        $amount = normalizeBoletaAmount($amountRaw);
        if ($amount !== null || $amountRaw === '') $previewReport['boleta_amount'] = $amount;
        $previewReport['installment_number'] = (int) ($_POST['installment_number'] ?? $previewReport['installment_number']);
        header('Cache-Control: private, no-store');
    }

    $previewMonthNames = ['', 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
    $monthValue = (int) ($previewReport['report_month'] ?? 0);
    $periodLabel = ($previewMonthNames[$monthValue] ?? (string) $monthValue) . ' ' . (string) ($previewReport['report_year'] ?? '');

    $lines = [
        'Vista previa de informe mensual',
        'Periodo: ' . $periodLabel,
        'Prestador: ' . (string) ($previewReport['provider_name'] ?? ''),
        'Profesion/Oficio: ' . (string) ($previewReport['profession_experience'] ?? ''),
        'Direccion/Unidad: ' . (string) ($previewReport['supervision_unit'] ?? ''),
        'Origen: ' . ((string) ($previewReport['source_type'] ?? '') === 'CONVENIO' ? 'Convenio' : 'Manual'),
        'Programa/Actividad: ' . (string) ($previewReport['program_activity_text'] ?? ''),
        'Decreto: ' . (string) ($previewReport['decree_number_text'] ?? ''),
        'Vigencia: ' . (string) ($previewReport['agreement_start_date'] ?? '') . ' a ' . (string) ($previewReport['agreement_end_date'] ?? ''),
        'Cuota: ' . (string) ($previewReport['installment_number'] ?? ''),
        'Boleta: ' . (string) ($previewReport['boleta_number'] ?? '') . ' (' . (string) ($previewReport['boleta_date'] ?? '') . ')',
        ' ',
        'Actividades:'
    ];

    if (count($activityRows) === 0) {
        $lines[] = '- Sin actividades registradas.';
    } else {
        $idx = 1;
        foreach ($activityRows as $row) {
            $functionTitle = trim((string) ($row['function_title'] ?? ''));
            $activityText = (string) ($row['activity_description'] ?? '');
            if ($functionTitle !== '') {
                $lines[] = $idx . '. Funcion: ' . $functionTitle;
                $lines[] = '   Actividad: ' . $activityText;
            } else {
                $lines[] = $idx . '. ' . $activityText;
            }
            $idx++;
        }
    }

    $paperSignerId = (int) ($previewReport['paper_signer_profile_id'] ?? 0);
    if (!$reportSgdEnabled && $paperSignerId > 0) {
        $signer = paperReportSigners($pdo, (int) $previewReport['direction_id'])[$paperSignerId] ?? null;
        if ($signer === null) { http_response_code(422); exit('El firmante guardado ya no está habilitado para la unidad de este informe. Contacta a Administración.'); }
        $previewReport['paper_signer_name'] = (string) $signer['full_name'];
        $previewReport['paper_signer_role'] = paperReportSignerRole($previewReport, $signer['assignment_type'] === 'SUBROGANTE');
    }
    $pdfContent = (string) ($previewReport['source_type'] ?? '') === 'CONVENIO'
        ? buildConvenioReportPdf($previewReport, convenioActivitiesWithText($activityRows))
        : buildSimplePdf($lines);
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="vista_previa_informe_' . $selectedReportId . '.pdf"');
    header('Content-Length: ' . strlen($pdfContent));
    echo $pdfContent;
    exit;
}

if ((string) ($_GET['action'] ?? '') === 'view_uploaded_pdf') {
    $fileId = (int) ($_GET['file_id'] ?? 0);
    $fileStmt = $pdo->prepare('SELECT f.original_name, f.stored_path
                               FROM monthly_report_files f
                               INNER JOIN monthly_reports r ON r.id = f.report_id
                               WHERE f.id = :id
                                 AND (f.file_type = \'RESPALDO\' OR (f.file_type = \'OTRO\' AND f.stored_path LIKE \'uploads/paper_archive_extras/%\'))
                                 AND r.honorario_user_id = :uid
                               LIMIT 1');
    $fileStmt->execute(['id' => $fileId, 'uid' => $dbUser['id']]);
    $uploadedPdf = $fileStmt->fetch();

    $storedPath = $uploadedPdf !== false ? (string) $uploadedPdf['stored_path'] : '';
    $absolutePath = $storedPath !== ''
        ? __DIR__ . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $storedPath)
        : '';
    $uploadsRoot = realpath(__DIR__ . DIRECTORY_SEPARATOR . 'uploads');
    $resolvedPath = $absolutePath !== '' ? realpath($absolutePath) : false;

    if (
        $uploadedPdf === false
        || $uploadsRoot === false
        || $resolvedPath === false
        || !str_starts_with($resolvedPath, $uploadsRoot . DIRECTORY_SEPARATOR)
        || !is_file($resolvedPath)
    ) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'PDF no encontrado.';
        exit;
    }

    $downloadName = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $uploadedPdf['original_name']) ?: 'informe.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $downloadName . '"');
    header('Content-Length: ' . (string) filesize($resolvedPath));
    header('X-Content-Type-Options: nosniff');
    readfile($resolvedPath);
    exit;
}

if (($_GET['action'] ?? '') === 'view_annex_pdf' && $selectedReportId > 0) {
    $annexStmt = $pdo->prepare("SELECT f.stored_path FROM monthly_report_files f JOIN monthly_reports r ON r.id = f.report_id
        WHERE f.id = :fid AND r.id = :rid AND r.honorario_user_id = :uid AND f.file_type = 'OTRO'
        AND f.stored_path LIKE 'uploads/anexos/%'");
    $annexStmt->execute(['fid' => (int) ($_GET['file_id'] ?? 0), 'rid' => $selectedReportId, 'uid' => $dbUser['id']]);
    $path = $annexStmt->fetchColumn();
    $root = realpath(__DIR__ . '/uploads/anexos');
    $resolved = $path ? realpath(__DIR__ . '/' . $path) : false;
    if ($root === false || $resolved === false || !str_starts_with($resolved, $root . DIRECTORY_SEPARATOR) || !is_file($resolved)) {
        http_response_code(404);
        exit('Anexo no disponible.');
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="anexo.pdf"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    readfile($resolved);
    exit;
}

if ((string) ($_GET['action'] ?? '') === 'view_document_pdf' && $selectedReportId > 0) {
    $documentType = strtoupper((string) ($_GET['type'] ?? ''));
    if (!in_array($documentType, ['REPORT', 'CERTIFICATE', 'BOLETA', 'DECREE', 'AGREEMENT'], true)) {
        http_response_code(400); exit('Tipo de documento no válido.');
    }
    $documentStmt = $pdo->prepare("SELECT r.id,r.status,r.agreement_id,a.pdf_path AS agreement_path,d.pdf_path AS decree_path,
        (SELECT f.stored_path FROM monthly_report_files f WHERE f.report_id=r.id AND f.file_type='RESPALDO' ORDER BY f.id DESC LIMIT 1) AS report_path,
        (SELECT f.stored_path FROM monthly_report_files f WHERE f.report_id=r.id AND f.file_type='CERTIFICADO' ORDER BY f.id DESC LIMIT 1) AS certificate_path,
        (SELECT f.stored_path FROM monthly_report_files f WHERE f.report_id=r.id AND f.file_type='BOLETA' ORDER BY f.id DESC LIMIT 1) AS boleta_path,
        (SELECT f.stored_path FROM monthly_report_files f WHERE f.report_id=r.id AND f.file_type='CONVENIO_FIRMADO' ORDER BY f.id DESC LIMIT 1) AS manual_agreement_path,
        (SELECT f.stored_path FROM monthly_report_files f WHERE f.report_id=r.id AND f.file_type='DECRETO' ORDER BY f.id DESC LIMIT 1) AS manual_decree_path
        FROM monthly_reports r LEFT JOIN agreements a ON a.id=r.agreement_id LEFT JOIN decrees d ON d.id=a.decree_id
        WHERE r.id=:id AND r.honorario_user_id=:uid LIMIT 1");
    $documentStmt->execute(['id'=>$selectedReportId,'uid'=>$dbUser['id']]);
    $document = $documentStmt->fetch();
    $pathKey = ['REPORT'=>'report_path','CERTIFICATE'=>'certificate_path','BOLETA'=>'boleta_path'][$documentType] ?? '';
    $storedPath = '';
    if ($document !== false) {
        if ($documentType === 'AGREEMENT') $storedPath = (string) ($document['agreement_path'] ?: $document['manual_agreement_path']);
        elseif ($documentType === 'DECREE') $storedPath = (string) ($document['decree_path'] ?: $document['manual_decree_path']);
        else $storedPath = (string) ($document[$pathKey] ?? '');
    }
    $uploadsRoot = realpath(__DIR__ . '/uploads');
    $resolved = $storedPath !== '' ? realpath(__DIR__ . '/' . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $storedPath)) : false;
    if ($document === false || $uploadsRoot === false || $resolved === false || !str_starts_with($resolved, $uploadsRoot . DIRECTORY_SEPARATOR) || !is_file($resolved)) {
        http_response_code(404); header('Content-Type: text/plain; charset=UTF-8'); echo 'Documento no disponible.'; exit;
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . strtolower($documentType) . '_' . $selectedReportId . '.pdf"');
    header('Content-Length: ' . filesize($resolved));
    header('X-Content-Type-Options: nosniff');
    readfile($resolved); exit;
}

if ((string) ($_GET['action'] ?? '') === 'sgd_catalog') {
    try {
        if (!$reportSgdEnabled) sgdJsonResponse(['ok' => false, 'message' => 'El envío a SGD está desactivado.'], 403);
        if (!sgdIsConfigured()) throw new RuntimeException('La integración con el SGD no está configurada en este servidor.');
        $reportId = (int) ($_GET['report_id'] ?? 0);
        $certificate = sgdReportDocument($pdo, $reportId, (int) $dbUser['id'], ($_GET['kind'] ?? '') === 'manual');
        $submission = sgdSubmissionForCertificate($pdo, (int) $certificate['certificate_file_id']);
        sgdJsonResponse([
            'ok' => true,
            'destinos' => sgdCatalog(),
            'envio' => $submission === null ? null : [
                'id_buzon' => (string) $submission['mailbox_id'],
                'id_tipo_documento' => (string) $submission['document_type_id'],
                'materia' => (string) ($submission['matter'] ?? ''),
                'id_documento' => (string) ($submission['sgd_document_id'] ?? ''),
                'referencia_externa' => (string) $submission['external_reference'],
            ],
        ]);
    } catch (SgdApiException $e) {
        sgdJsonResponse(['ok' => false, 'message' => $e->getMessage()], $e->httpStatus >= 400 ? $e->httpStatus : 502);
    } catch (Throwable $e) {
        sgdJsonResponse(['ok' => false, 'message' => $e->getMessage()], 400);
    }
}

if ((string) ($_GET['action'] ?? '') === 'sgd_status') {
    try {
        $reportId = (int) ($_GET['report_id'] ?? 0);
        $certificate = sgdReportDocument($pdo, $reportId, (int) $dbUser['id'], ($_GET['kind'] ?? '') === 'manual');
        $submission = sgdSubmissionForCertificate($pdo, (int) $certificate['certificate_file_id']);
        if ($submission === null || trim((string) ($submission['sgd_document_id'] ?? '')) === '') {
            throw new RuntimeException('El documento todavía no tiene un envío confirmado por el SGD.');
        }
        $statusResult = sgdDocumentStatus((string) $submission['sgd_document_id']);
        $mailboxesJson = json_encode($statusResult['bandejas'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $update = $pdo->prepare('UPDATE certificate_sgd_submissions
                                 SET current_stage=:stage, mailboxes_json=:mailboxes,
                                     last_status_checked_at=NOW(), last_http_status=:http, last_error=NULL
                                 WHERE id=:id');
        $update->execute([
            'stage' => $statusResult['etapa'], 'mailboxes' => $mailboxesJson,
            'http' => $statusResult['http_status'], 'id' => (int) $submission['id'],
        ]);
        sgdJsonResponse([
            'ok' => true, 'id_documento' => (string) $submission['sgd_document_id'],
            'etapa' => $statusResult['etapa'], 'bandejas' => $statusResult['bandejas'],
        ]);
    } catch (SgdApiException $e) {
        sgdJsonResponse(['ok' => false, 'message' => $e->getMessage()], $e->httpStatus >= 400 ? $e->httpStatus : 502);
    } catch (Throwable $e) {
        sgdJsonResponse(['ok' => false, 'message' => $e->getMessage()], 400);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array((string) ($_POST['action'] ?? ''), ['send_certificate_sgd','send_manual_to_director'], true)) {
    $submission = null;
    try {
        if (!$reportSgdEnabled) sgdJsonResponse(['ok' => false, 'message' => 'El envío a SGD está desactivado.'], 403);
        $manual = $_POST['action'] === 'send_manual_to_director';
        if (!sgdIsConfigured()) throw new RuntimeException('La integración con el SGD no está configurada en este servidor.');
        $reportId = (int) ($_POST['report_id'] ?? 0);
        $dateIssue = savedReportPeriodDateIssue($pdo, $reportId, (int) $dbUser['id']);
        if ($dateIssue !== '') sgdJsonResponse(['ok' => false, 'message' => $dateIssue], 422);
        $mailboxId = trim((string) ($_POST['id_buzon'] ?? ''));
        $documentTypeId = trim((string) ($_POST['id_tipo_documento'] ?? ''));
        $matter = trim((string) ($_POST['materia'] ?? ''));
        if ($mailboxId === '' || $documentTypeId === '') throw new RuntimeException('Selecciona un buzón y un tipo de documento.');
        $matterLength = function_exists('mb_strlen') ? mb_strlen($matter, 'UTF-8') : strlen($matter);
        if ($matterLength > 255) throw new RuntimeException('La materia no puede superar 255 caracteres.');

        $certificate = sgdReportDocument($pdo, $reportId, (int) $dbUser['id'], $manual);
        if (str_starts_with((string) $certificate['stored_path'], 'uploads/paper_archive/')) {
            sgdJsonResponse(['ok' => false, 'message' => 'El expediente ya está archivado con firma en papel.'], 409);
        }
        $catalog = sgdCatalog();
        if (!sgdDestinationIsAuthorized($catalog, $mailboxId, $documentTypeId)) {
            throw new SgdApiException('El buzón y tipo documental seleccionados no forman una combinación autorizada por el SGD.', 403);
        }
        $submission = sgdSubmissionForCertificate($pdo, (int) $certificate['certificate_file_id']);
        if ($submission === null) $submission = sgdCreateCertificateSubmission($pdo, $certificate, $mailboxId, $documentTypeId, $matter, $manual);
        sgdAssertSameSubmissionData($submission, $mailboxId, $documentTypeId, $matter);

        if (trim((string) ($submission['sgd_document_id'] ?? '')) !== '') {
            sgdJsonResponse(['ok' => true, 'message' => 'El documento ya estaba ingresado en el SGD.',
                'id_documento' => (string) $submission['sgd_document_id'], 'reintento' => true]);
        }

        $pdo->prepare('UPDATE certificate_sgd_submissions SET last_attempt_at=NOW(), last_error=NULL WHERE id=:id')
            ->execute(['id' => (int) $submission['id']]);
        $snapshot = sgdAbsoluteUploadPath((string) $submission['pdf_snapshot_path']);
        if (hash_file('sha256', $snapshot) !== (string)$submission['pdf_sha256']) throw new RuntimeException('La copia original del PDF ya no coincide con el envío registrado.');
        $result = sgdSendPdf($snapshot, (string) $submission['external_reference'], $mailboxId, $documentTypeId, $matter);
        $pdo->beginTransaction();
        $update = $pdo->prepare('UPDATE certificate_sgd_submissions
                                 SET sgd_document_id=:document, sent_at=COALESCE(sent_at,NOW()),
                                     last_http_status=:http, last_error=NULL WHERE id=:id');
        $update->execute(['document' => $result['id_documento'], 'http' => $result['http_status'], 'id' => (int) $submission['id']]);
        if ($manual) {
            $pdo->prepare("UPDATE monthly_reports SET status='ENVIADO_SGD',submitted_at=NOW(),director_rejection_observation=NULL,director_rejected_at=NULL,observations=NULL WHERE id=:report AND status='SGD_PENDIENTE'")->execute(['report'=>$reportId]);
        }
        $pdo->commit();
        sgdJsonResponse(['ok' => true, 'message' => 'Por recibir en SGD · Firma solicitada',
            'id_documento' => $result['id_documento'], 'reintento' => $result['http_status'] === 200]);
    } catch (SgdApiException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (is_array($submission) && isset($submission['id'])) {
            $pdo->prepare('UPDATE certificate_sgd_submissions SET last_http_status=:http,last_error=:error WHERE id=:id')
                ->execute(['http' => $e->httpStatus ?: null, 'error' => $e->getMessage(), 'id' => (int) $submission['id']]);
        }
        sgdJsonResponse(['ok' => false, 'message' => $e->getMessage(), 'resultado_desconocido' => $e->outcomeUnknown],
            $e->httpStatus >= 400 ? $e->httpStatus : 502);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (is_array($submission) && isset($submission['id'])) {
            $pdo->prepare('UPDATE certificate_sgd_submissions SET last_error=:error WHERE id=:id')
                ->execute(['error' => $e->getMessage(), 'id' => (int) $submission['id']]);
        }
        sgdJsonResponse(['ok' => false, 'message' => $e->getMessage()], 400);
    }
}
$agreementsStmt = $pdo->prepare("SELECT a.id, a.agreement_number, a.start_date, a.end_date, a.program_item, a.installments_total,
                                        a.profession_experience, a.supervision_unit, d.id AS linked_decree_id, d.decree_number, a.pdf_path, d.pdf_path AS decree_pdf_path,
                                        (SELECT COALESCE(MAX(r.installment_number), 0) + 1
                                         FROM monthly_reports r
                                         WHERE r.agreement_id = a.id
                                           AND r.honorario_user_id = a.honorario_user_id
                                           AND r.installment_number IS NOT NULL) AS next_installment
                                 FROM agreements a
                                 LEFT JOIN decrees d ON d.id = a.decree_id AND d.honorario_user_id = a.honorario_user_id
                                 WHERE a.honorario_user_id = :uid
                                 ORDER BY a.start_date DESC");
$agreementsStmt->execute(['uid' => $dbUser['id']]);
$agreements = $agreementsStmt->fetchAll();
$today = date('Y-m-d');
$reportableAgreements = array_values(array_filter($agreements, static function (array $agreement) use ($today): bool {
    $startDate = (string) ($agreement['start_date'] ?? '');
    $endDate = (string) ($agreement['end_date'] ?? '');

    return $startDate !== '' && $endDate !== '' && $startDate <= $today && $endDate >= $startDate;
}));
$createPaperSigners = !$reportSgdEnabled && $configuredDirectionName !== '' && $reportableAgreements
    ? paperReportSigners($pdo, $configuredDirectionId) : [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $action = (string) ($_POST['action'] ?? 'create_report');

        if ($action === 'archive_paper_signed') {
            $selectedReportId = (int) ($_POST['report_id'] ?? 0);
            $wizardStep = 4;
            if (!hash_equals($_SESSION['paper_archive_csrf'], (string) ($_POST['csrf'] ?? ''))) throw new RuntimeException('La sesión del formulario venció.');
            if ($reportSgdEnabled) throw new RuntimeException('El archivo de firmas en papel solo está disponible con SGD desactivado.');
            $uid = (int) $dbUser['id'];
            $newFiles = [];
            $pdo->beginTransaction();
            try {
                $lock = $pdo->prepare("SELECT r.*, EXISTS(SELECT 1 FROM signature_requests s WHERE s.report_id=r.id AND s.status IN ('PENDIENTE','FIRMADO')) AS signature_active
                    FROM monthly_reports r WHERE r.id=? AND r.honorario_user_id=? FOR UPDATE");
                $lock->execute([$selectedReportId, $uid]);
                $row = $lock->fetch();
                if (!$row || $row['status'] !== 'BORRADOR' || $row['signature_active'] || !empty($row['submitted_at'])) {
                    throw new RuntimeException('El informe no está disponible para archivar firmas en papel.');
                }
                $dateIssue = savedReportPeriodDateIssue($pdo, $selectedReportId, $uid);
                if ($dateIssue !== '') throw new RuntimeException($dateIssue);
                $files = $pdo->prepare("SELECT file_type FROM monthly_report_files WHERE report_id=? AND file_type IN ('BOLETA','RESPALDO','DECRETO','CONVENIO_FIRMADO')");
                $files->execute([$selectedReportId]);
                $types = $files->fetchAll(PDO::FETCH_COLUMN);
                if (!in_array('BOLETA', $types, true) || !$row['boleta_number'] || !$row['boleta_date'] || (float) $row['boleta_amount'] <= 0) {
                    throw new RuntimeException('Completa los antecedentes y adjunta la boleta antes de finalizar.');
                }
                if ($row['source_type'] === 'MANUAL' && array_diff(['RESPALDO','DECRETO','CONVENIO_FIRMADO'], $types)) {
                    throw new RuntimeException('Completa los respaldos del informe manual antes de finalizar.');
                }
                if ($row['source_type'] === 'CONVENIO') {
                    $activities = $pdo->prepare('SELECT 1 FROM monthly_report_activities WHERE report_id=? LIMIT 1');
                    $activities->execute([$selectedReportId]);
                    if (!$activities->fetchColumn()) throw new RuntimeException('Guarda primero la etapa de actividades.');
                }
                if ($row['source_type'] === 'MANUAL') {
                    $pdo->prepare("INSERT IGNORE INTO monthly_report_file_history (report_id,source_file_id,stage,original_name,stored_path,mime_type,size_bytes)
                        SELECT report_id,id,'ORIGINAL',original_name,stored_path,mime_type,size_bytes FROM monthly_report_files
                        WHERE report_id=? AND file_type='RESPALDO' ORDER BY id DESC LIMIT 1")->execute([$selectedReportId]);
                }
                $insert = $pdo->prepare("INSERT INTO monthly_report_files (report_id,file_type,original_name,stored_path,mime_type,size_bytes) VALUES (?,?,?,?,'application/pdf',?)");
                $pdo->prepare("UPDATE monthly_report_files SET file_type='HISTORICO' WHERE report_id=? AND file_type IN ('RESPALDO','CERTIFICADO')")->execute([$selectedReportId]);
                foreach (['paper_signed_package' => ['RESPALDO', 'informe y certificado firmados', 'paper_archive'], 'paper_signed_other' => ['OTRO', 'otros documentos firmados', 'paper_archive_extras']] as $key => [$type, $label, $folder]) {
                    $file = $_FILES[$key] ?? [];
                    if ($type === 'OTRO' && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
                    $tmp = (string) ($file['tmp_name'] ?? '');
                    $size = (int) ($file['size'] ?? 0);
                    if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($tmp) || $size > 20 * 1024 * 1024 || file_get_contents($tmp, false, null, 0, 5) !== '%PDF-') {
                        throw new RuntimeException('Adjunta un PDF válido para: ' . $label . ' (máximo 20 MB).');
                    }
                    $stored = uploadPdf($file, $folder . '/' . bin2hex(random_bytes(16)));
                    $newFiles[] = $stored['stored_path'];
                    $insert->execute([$selectedReportId, $type, $stored['original_name'], $stored['stored_path'], $size]);
                    if ($type === 'RESPALDO') $archivedReportId = (int) $pdo->lastInsertId();
                }
                $pdo->prepare("UPDATE monthly_reports SET status='APROBADO', submitted_at=NOW(), director_rejection_observation=NULL, director_rejected_at=NULL, observations=NULL WHERE id=?")->execute([$selectedReportId]);
                $pdo->prepare("INSERT INTO audit_log (actor_user_id,target_type,target_id,action,detail) VALUES (?,'monthly_report',?,'ARCHIVO_FIRMA_PAPEL',?)")
                    ->execute([$uid, $selectedReportId, 'Informe firmado archivado: archivo ' . $archivedReportId]);
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                foreach ($newFiles as $path) @unlink(__DIR__ . '/' . $path);
                throw $exception;
            }
            redirectTo('informe_mensual.php?notice=paper_archived');
        } elseif ($action === 'create_report') {
            $month = (int) ($_POST['report_month'] ?? 0);
            $year = (int) ($_POST['report_year'] ?? 0);
            $provider = trim((string) ($dbUser['full_name'] ?? ''));
            $profession = trim((string) ($dbUser['profession_experience'] ?? ''));
            $supervisionUnit = $configuredDirectionName;
            $activityFrom = $activityUntil = $paperSignerId = null;
            $saveProfileRecords = isset($_POST['save_profile_records']);

            $sourceType = 'CONVENIO';
            if ($sourceType !== 'MANUAL' && $sourceType !== 'CONVENIO') {
                $sourceType = 'CONVENIO';
            }
            $selectedCreateSource = $sourceType;

            $agreementIdRaw = trim((string) ($_POST['agreement_id'] ?? ''));
            $agreementId = $agreementIdRaw !== '' ? (int) $agreementIdRaw : null;

            $programText = trim((string) ($_POST['program_activity_text'] ?? ''));
            $decreeText = trim((string) ($_POST['decree_number_text'] ?? ''));
            $decreeDate = trim((string) ($_POST['decree_date_manual'] ?? ''));
            $startDate = trim((string) ($_POST['agreement_start_date'] ?? ''));
            $endDate = trim((string) ($_POST['agreement_end_date'] ?? ''));
            $installmentRaw = trim((string) ($_POST['installment_number'] ?? ''));
            if ($installmentRaw !== '' && !preg_match('/^[0-9]{1,10}$/D', $installmentRaw)) {
                throw new RuntimeException('Ingresa un número entero positivo para la cuota.');
            }
            $installment = $installmentRaw !== '' ? (int) $installmentRaw : null;
            $installmentsTotalRaw = trim((string) ($_POST['installments_total_manual'] ?? ''));
            $installmentsTotalManual = $installmentsTotalRaw !== '' ? (int) $installmentsTotalRaw : null;
            $agreementNumberManual = trim((string) ($_POST['agreement_number_manual'] ?? ''));
            $agreementDateManual = trim((string) ($_POST['agreement_date_manual'] ?? ''));
            $boletaNumber = trim((string) ($_POST['boleta_number'] ?? ''));
            $boletaDate = trim((string) ($_POST['boleta_date'] ?? ''));
            $boletaAmount = normalizeBoletaAmount((string) ($_POST['boleta_amount'] ?? ''));

            if ($month < 1 || $month > 12 || $year < 2020 || $year > 2100) {
                throw new RuntimeException('Mes o anio invalido.');
            }
            if ($supervisionUnit === '') {
                throw new RuntimeException('El administrador debe asignarte una dirección antes de crear el informe.');
            }
            if ($sourceType === 'MANUAL' && $saveProfileRecords) {
                if ($agreementNumberManual === '' || $agreementDateManual === '' || $decreeText === '' || $decreeDate === '') {
                    throw new RuntimeException('Para guardar convenio y decreto en el perfil debes completar numero y fecha de convenio, y numero y fecha de decreto.');
                }
                if ($installmentsTotalManual === null || $installmentsTotalManual < 1) {
                    throw new RuntimeException('Para guardar el convenio en el perfil debes informar el total de cuotas.');
                }
            }

            $agreementRow = null;

            $pdo->beginTransaction();
            if ($sourceType === 'CONVENIO') {
                if ($agreementId === null) {
                    throw new RuntimeException('Debes seleccionar convenio para este tipo de informe.');
                }
                if (!lockOwnedAgreement($pdo, $agreementId, (int) $dbUser['id'])) {
                    throw new RuntimeException('No se encontró el convenio seleccionado.');
                }

                $agreementFetch = $pdo->prepare('SELECT a.id, a.agreement_number, a.agreement_date, a.start_date, a.end_date, a.installments_total, a.program_item, a.profession_experience, a.supervision_unit, d.id AS linked_decree_id, d.decree_number, d.decree_date
                                                 FROM agreements a
                                                 LEFT JOIN decrees d ON d.id = a.decree_id AND d.honorario_user_id = a.honorario_user_id
                                                 WHERE a.id = :id AND a.honorario_user_id = :uid LIMIT 1');
                $agreementFetch->execute(['id' => $agreementId, 'uid' => $dbUser['id']]);
                $agreementRow = $agreementFetch->fetch();

                if ($agreementRow === false) {
                    throw new RuntimeException('No se encontro el convenio seleccionado.');
                }
                if (empty($agreementRow['linked_decree_id'])) {
                    throw new RuntimeException('El convenio no tiene decreto aprobatorio vinculado. Revísalo en Mis convenios antes de crear un informe.');
                }
                $agreementStartDate = (string) ($agreementRow['start_date'] ?? '');
                $agreementEndDate = (string) ($agreementRow['end_date'] ?? '');
                if ($agreementStartDate > date('Y-m-d')) {
                    throw new RuntimeException('La vigencia del convenio aún no comienza.');
                }
                $periodIssue = agreementReportPeriodIssue($year, $month, $agreementStartDate, $agreementEndDate);
                if ($periodIssue !== '') throw new RuntimeException($periodIssue);

                $profession = trim((string) ($agreementRow['profession_experience'] ?? '')) ?: $profession;
                $supervisionUnit = $configuredDirectionName;
                $programText = trim((string) ($agreementRow['program_item'] ?? ''));
                $decreeText = trim((string) ($agreementRow['decree_number'] ?? ''));
                $decreeDate = trim((string) ($agreementRow['decree_date'] ?? ''));
                $startDate = $agreementStartDate;
                $endDate = $agreementEndDate;
                $boletaNumber = $boletaDate = '';
                $boletaAmount = null;
                [$activityFrom, $activityUntil] = reportAgreementPaymentRange($agreementRow,
                    $_POST['activity_from_month'] ?? null, $_POST['activity_until_month'] ?? null);
                if (!$reportSgdEnabled) {
                    $candidate = filter_var($_POST['paper_signer_profile_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    if ($candidate === false || !isset($createPaperSigners[$candidate])) {
                        throw new RuntimeException('Selecciona un titular o subrogante habilitado de tu unidad. Si no hay opciones, contacta a Administración.');
                    }
                    $paperSignerId = $candidate;
                }

                $maxInstallments = isset($agreementRow['installments_total']) ? (int) $agreementRow['installments_total'] : null;
                if ($installment === null || $installment < 1) {
                    throw new RuntimeException('Debes seleccionar el número de cuota del informe.');
                }
                if ($maxInstallments !== null && $maxInstallments > 0) {
                    if ($installment === null || $installment < 1 || $installment > $maxInstallments) {
                        throw new RuntimeException('Debes seleccionar una cuota valida para el convenio.');
                    }
                }

                $check = $pdo->prepare('SELECT id FROM monthly_reports WHERE honorario_user_id = :uid AND report_month = :m AND report_year = :y AND source_type = :st AND agreement_id = :aid LIMIT 1');
                $check->execute([
                    'uid' => $dbUser['id'],
                    'm' => $month,
                    'y' => $year,
                    'st' => 'CONVENIO',
                    'aid' => $agreementId,
                ]);
                if ($check->fetch() !== false) {
                    throw new RuntimeException('Ya existe un informe para ese convenio en el mes/anio indicado.');
                }
            }

            if ($provider === '' || $profession === '' || $programText === '' || $startDate === '' || $endDate === '') {
                throw new RuntimeException('Faltan datos en tu perfil o en el convenio. Revísalos antes de crear el informe.');
            }
            $dateIssue = reportPeriodDateIssue($year, $month, [
                'del convenio' => $sourceType === 'CONVENIO' ? ($agreementRow['agreement_date'] ?? '') : $agreementDateManual,
                'del decreto' => $decreeDate,
                'de inicio de vigencia' => $startDate,
            ]);
            if ($dateIssue !== '') throw new RuntimeException($dateIssue);

            try {
                $pdo->query('SELECT activity_period_start, activity_period_end, paper_signer_profile_id FROM monthly_reports LIMIT 0');
            } catch (PDOException $e) {
                if ($e->getCode() !== '42S22') throw $e;
                throw new RuntimeException('Falta instalar la actualización 022 en la base de datos. Contacta a Administración.');
            }
            $insert = $pdo->prepare('INSERT INTO monthly_reports (
                honorario_user_id,
                report_month,
                report_year,
                provider_name,
                profession_experience,
                supervision_unit,
                direction_id,
                source_type,
                agreement_id,
                program_activity_text,
                decree_number_text,
                decree_date,
                agreement_start_date,
                agreement_end_date,
                installment_number,
                activity_period_start,
                activity_period_end,
                paper_signer_profile_id,
                boleta_number,
                boleta_date,
                boleta_amount,
                status
            ) VALUES (
                :uid,
                :m,
                :y,
                :provider,
                :profession,
                :supervision_unit,
                :direction_id,
                :source_type,
                :agreement_id,
                :program_text,
                :decree_text,
                :decree_date,
                :start_date,
                :end_date,
                :installment,
                :activity_from,
                :activity_until,
                :paper_signer,
                :boleta_number,
                :boleta_date,
                :boleta_amount,
                :status
            )');

            try {
                $insert->execute([
                'uid' => $dbUser['id'],
                'm' => $month,
                'y' => $year,
                'provider' => $provider,
                'profession' => $profession,
                'supervision_unit' => $supervisionUnit !== '' ? $supervisionUnit : null,
                'direction_id' => isset($dbUser['direction_id']) ? (int) $dbUser['direction_id'] : null,
                'source_type' => $sourceType,
                'agreement_id' => $sourceType === 'CONVENIO' ? $agreementId : null,
                'program_text' => $programText,
                'decree_text' => $decreeText !== '' ? $decreeText : null,
                'decree_date' => $decreeDate !== '' ? $decreeDate : null,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'installment' => $installment,
                'activity_from' => $activityFrom,
                'activity_until' => $activityUntil,
                'paper_signer' => $paperSignerId,
                'boleta_number' => $boletaNumber !== '' ? $boletaNumber : null,
                'boleta_date' => $boletaDate !== '' ? $boletaDate : null,
                'boleta_amount' => $boletaAmount,
                'status' => 'BORRADOR',
                ]);

                $selectedReportId = (int) $pdo->lastInsertId();

                if ($sourceType === 'MANUAL' && isset($_POST['legacy_manual_upload'])) {
                    $reportPdf = uploadPdf($_FILES['report_pdf_manual'] ?? [], 'reports');
                    if ($reportPdf === null) {
                        throw new RuntimeException('Debes cargar el PDF del informe para la modalidad manual.');
                    }

                    $agreementPdf = uploadPdf($_FILES['agreement_pdf_manual'] ?? [], 'agreements/' . $dbUser['run']);
                    $decreePdf = uploadPdf($_FILES['decree_pdf_manual'] ?? [], 'decrees/' . $dbUser['run']);
                    $boletaPdf = uploadPdf($_FILES['boleta_pdf_manual'] ?? [], 'reports');

                    if ($saveProfileRecords && $agreementPdf === null) {
                        throw new RuntimeException('Debes cargar el PDF del convenio si deseas guardarlo en el perfil.');
                    }
                    if ($saveProfileRecords && $decreePdf === null) {
                        throw new RuntimeException('Debes cargar el PDF del decreto si deseas guardarlo en el perfil.');
                    }

                    $sizeBytes = isset($_FILES['report_pdf_manual']['size']) ? (int) $_FILES['report_pdf_manual']['size'] : null;
                    $mimeType = isset($_FILES['report_pdf_manual']['type']) ? (string) $_FILES['report_pdf_manual']['type'] : null;
                    $insertFile = $pdo->prepare('INSERT INTO monthly_report_files (report_id, file_type, original_name, stored_path, mime_type, size_bytes) VALUES (:rid, :type, :oname, :spath, :mime, :size)');
                    $insertFile->execute([
                        'rid' => $selectedReportId,
                        'type' => 'RESPALDO',
                        'oname' => (string) $reportPdf['original_name'],
                        'spath' => (string) $reportPdf['stored_path'],
                        'mime' => $mimeType,
                        'size' => $sizeBytes,
                    ]);

                    if ($agreementPdf !== null) {
                        $sizeBytes = isset($_FILES['agreement_pdf_manual']['size']) ? (int) $_FILES['agreement_pdf_manual']['size'] : null;
                        $mimeType = isset($_FILES['agreement_pdf_manual']['type']) ? (string) $_FILES['agreement_pdf_manual']['type'] : null;
                        $insertFile->execute([
                            'rid' => $selectedReportId,
                            'type' => 'CONVENIO_FIRMADO',
                            'oname' => (string) $agreementPdf['original_name'],
                            'spath' => (string) $agreementPdf['stored_path'],
                            'mime' => $mimeType,
                            'size' => $sizeBytes,
                        ]);
                    }

                    if ($decreePdf !== null) {
                        $sizeBytes = isset($_FILES['decree_pdf_manual']['size']) ? (int) $_FILES['decree_pdf_manual']['size'] : null;
                        $mimeType = isset($_FILES['decree_pdf_manual']['type']) ? (string) $_FILES['decree_pdf_manual']['type'] : null;
                        $insertFile->execute([
                            'rid' => $selectedReportId,
                            'type' => 'DECRETO',
                            'oname' => (string) $decreePdf['original_name'],
                            'spath' => (string) $decreePdf['stored_path'],
                            'mime' => $mimeType,
                            'size' => $sizeBytes,
                        ]);
                    }

                    if ($boletaPdf !== null) {
                        $sizeBytes = isset($_FILES['boleta_pdf_manual']['size']) ? (int) $_FILES['boleta_pdf_manual']['size'] : null;
                        $mimeType = isset($_FILES['boleta_pdf_manual']['type']) ? (string) $_FILES['boleta_pdf_manual']['type'] : null;
                        $insertFile->execute([
                            'rid' => $selectedReportId,
                            'type' => 'BOLETA',
                            'oname' => (string) $boletaPdf['original_name'],
                            'spath' => (string) $boletaPdf['stored_path'],
                            'mime' => $mimeType,
                            'size' => $sizeBytes,
                        ]);
                    }

                    if ($saveProfileRecords) {
                        $decreeInsert = $pdo->prepare('INSERT INTO decrees (honorario_user_id, decree_number, decree_date, pdf_original_name, pdf_path, created_by_user_id)
                                                       VALUES (:uid,:num,:dt,:pdfn,:pdfp,:actor)
                                                       ON DUPLICATE KEY UPDATE decree_date=VALUES(decree_date), pdf_original_name=VALUES(pdf_original_name), pdf_path=VALUES(pdf_path)');
                        $decreeInsert->execute([
                            'uid' => $dbUser['id'],
                            'num' => $decreeText,
                            'dt' => $decreeDate,
                            'pdfn' => (string) $decreePdf['original_name'],
                            'pdfp' => (string) $decreePdf['stored_path'],
                            'actor' => $dbUser['id'],
                        ]);

                        $decreeFind = $pdo->prepare('SELECT id FROM decrees WHERE honorario_user_id = :uid AND decree_number = :num LIMIT 1');
                        $decreeFind->execute(['uid' => $dbUser['id'], 'num' => $decreeText]);
                        $decreeRow = $decreeFind->fetch();
                        if ($decreeRow === false) {
                            throw new RuntimeException('No fue posible registrar el decreto en el perfil.');
                        }

                        $agreementInsert = $pdo->prepare('INSERT INTO agreements (
                            honorario_user_id, agreement_number, agreement_date, start_date, end_date, installments_total,
                            program_item, profession_experience, supervision_unit, decree_id, pdf_original_name, pdf_path, status, created_by_user_id
                        ) VALUES (
                            :uid, :num, :ad, :sd, :ed, :ins, :prog, :profession, :supervision, :decree, :pdfn, :pdfp, :st, :actor
                        )
                        ON DUPLICATE KEY UPDATE id=id');
                        $agreementInsert->execute([
                            'uid' => $dbUser['id'],
                            'num' => $agreementNumberManual,
                            'ad' => $agreementDateManual,
                            'sd' => $startDate,
                            'ed' => $endDate,
                            'ins' => $installmentsTotalManual,
                            'prog' => $programText,
                            'profession' => $profession,
                            'supervision' => $supervisionUnit,
                            'decree' => (int) $decreeRow['id'],
                            'pdfn' => (string) $agreementPdf['original_name'],
                            'pdfp' => (string) $agreementPdf['stored_path'],
                            'st' => 'VIGENTE',
                            'actor' => $dbUser['id'],
                        ]);
                    }
                }

                $pdo->commit();
            } catch (Throwable $txe) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $txe;
            }

            if ($sourceType === 'CONVENIO') {
                redirectTo('informe_mensual.php?report_id=' . $selectedReportId . '&step=2#reportWizard');
            }
            redirectTo('informe_mensual.php?report_id=' . $selectedReportId . '&step=2#reportWizard');
        } elseif ($action === 'save_activities') {
            $reportId = (int) ($_POST['report_id'] ?? 0);

            $reportStmt = $pdo->prepare('SELECT r.id, r.source_type, r.status, r.agreement_id, r.report_month, r.report_year,
                                                r.provider_name, r.profession_experience, r.supervision_unit, r.program_activity_text,
                                                r.decree_number_text, r.agreement_start_date, r.agreement_end_date, r.installment_number,
                                                r.boleta_number, r.boleta_date, r.director_signed_at,
                                                EXISTS(SELECT 1 FROM monthly_report_files bf WHERE bf.report_id = r.id AND bf.file_type = \'BOLETA\') AS has_boleta_pdf,
                                                EXISTS(SELECT 1 FROM signature_requests sr WHERE sr.report_id = r.id AND sr.status = \'PENDIENTE\') AS has_pending_signature,
                                                EXISTS(SELECT 1 FROM signature_requests sr WHERE sr.report_id = r.id AND sr.status = \'FIRMADO\') AS has_employee_signature
                                         FROM monthly_reports r
                                         WHERE r.id = :id AND r.honorario_user_id = :uid
                                         LIMIT 1');
            $reportStmt->execute(['id' => $reportId, 'uid' => $dbUser['id']]);
            $reportRow = $reportStmt->fetch();

            if ($reportRow === false) {
                throw new RuntimeException('Informe no encontrado.');
            }
            if ((string) ($reportRow['status'] ?? '') === 'APROBADO' || trim((string) ($reportRow['director_signed_at'] ?? '')) !== '') {
                throw new RuntimeException('El proceso de firmas está finalizado y las actividades ya no se pueden modificar.');
            }
            if (
                (string) ($reportRow['status'] ?? '') !== 'RECHAZADO'
                && (
                    in_array((string) ($reportRow['status'] ?? ''), ['ENVIADO','SGD_PENDIENTE','ENVIADO_SGD'], true)
                    || (int) ($reportRow['has_pending_signature'] ?? 0) === 1
                    || (int) ($reportRow['has_employee_signature'] ?? 0) === 1
                )
            ) {
                throw new RuntimeException('El informe está en proceso de firma y sus actividades no se pueden modificar.');
            }
            $sourceType = (string) $reportRow['source_type'];
            $agreementId = (int) ($reportRow['agreement_id'] ?? 0);
            $saveDraftOnly = $sourceType === 'CONVENIO' && (string) ($_POST['wizard_submit'] ?? 'continue') === 'save';

            $finalProfession = trim((string) ($_POST['profession_experience'] ?? ''));
            $finalSupervision = $configuredDirectionName;
            $finalProgram = trim((string) ($_POST['program_activity_text'] ?? ''));
            $finalDecree = trim((string) ($_POST['decree_number_text'] ?? ''));
            $finalStart = trim((string) ($_POST['agreement_start_date'] ?? ''));
            $finalEnd = trim((string) ($_POST['agreement_end_date'] ?? ''));
            $finalInstallmentRaw = trim((string) ($_POST['installment_number'] ?? ''));
            $finalInstallment = $finalInstallmentRaw !== '' ? (int) $finalInstallmentRaw : null;
            $finalBoletaNumber = trim((string) ($_POST['boleta_number'] ?? ''));
            $finalBoletaDate = trim((string) ($_POST['boleta_date'] ?? ''));
            $finalBoletaAmount = normalizeBoletaAmount((string) ($_POST['boleta_amount'] ?? ''));

            if ($finalSupervision === '') {
                throw new RuntimeException('El administrador debe asignarte una dirección antes de guardar las actividades.');
            }

            if ($sourceType === 'CONVENIO' && $agreementId > 0) {
                $agreementStmt = $pdo->prepare('SELECT a.id, a.agreement_number, a.start_date, a.end_date, a.installments_total, a.program_item, a.profession_experience, a.supervision_unit, d.decree_number, d.decree_date
                                                FROM agreements a
                                                LEFT JOIN decrees d ON d.id = a.decree_id
                                                WHERE a.id = :id AND a.honorario_user_id = :uid LIMIT 1');
                $agreementStmt->execute(['id' => $agreementId, 'uid' => $dbUser['id']]);
                $agreementRow = $agreementStmt->fetch();

                if ($agreementRow === false) {
                    throw new RuntimeException('No se encontro el convenio asociado al informe.');
                }

                $finalProfession = trim((string) ($agreementRow['profession_experience'] ?? $finalProfession));
                $finalSupervision = $configuredDirectionName;
                $finalProgram = trim((string) ($agreementRow['program_item'] ?? $finalProgram));
                $finalDecree = trim((string) ($agreementRow['decree_number'] ?? $finalDecree));
                $finalStart = trim((string) ($agreementRow['start_date'] ?? $finalStart));
                $finalEnd = trim((string) ($agreementRow['end_date'] ?? $finalEnd));
                $maxInstallments = isset($agreementRow['installments_total']) ? (int) $agreementRow['installments_total'] : null;
                if ($finalInstallment === null || $finalInstallment < 1) {
                    throw new RuntimeException('Debes indicar una cuota válida para el convenio.');
                }
                if ($maxInstallments !== null && $maxInstallments > 0) {
                    if ($finalInstallment === null || $finalInstallment < 1 || $finalInstallment > $maxInstallments) {
                        throw new RuntimeException('Debes indicar una cuota valida para el convenio.');
                    }
                }
                if (!$saveDraftOnly) {
                    $missingStepTwoData = [];
                    if ($finalBoletaNumber === '') $missingStepTwoData[] = 'número de boleta';
                    if ($finalBoletaDate === '') $missingStepTwoData[] = 'fecha de boleta';
                    if ($finalBoletaAmount === null || $finalBoletaAmount <= 0) $missingStepTwoData[] = 'valor total de la boleta';
                    if ($missingStepTwoData !== []) {
                        throw new RuntimeException('Completa los antecedentes de la boleta: ' . implode(', ', $missingStepTwoData) . '.');
                    }
                }
            } elseif ($sourceType === 'MANUAL') {
                if ($finalProfession === '' || $finalProgram === '' || $finalSupervision === '' || $finalDecree === '' || $finalStart === '' || $finalEnd === '') {
                    throw new RuntimeException('Completa los datos manuales del informe antes de guardar las actividades.');
                }
            }

            $boletaPdf = uploadPdf($_FILES['boleta_pdf'] ?? [], 'reports/boletas');
            $newBoletaAbsolutePath = $boletaPdf !== null
                ? __DIR__ . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string) $boletaPdf['stored_path'])
                : '';
            if ($sourceType === 'CONVENIO' && !$saveDraftOnly && $boletaPdf === null && (int) ($reportRow['has_boleta_pdf'] ?? 0) !== 1) {
                throw new RuntimeException('Debes adjuntar el archivo PDF de la boleta para continuar.');
            }
            $previousBoletaPaths = [];
            $newAnnexPaths = [];
            $removedAnnexPaths = [];
            $pdo->beginTransaction();
            try {
                $updateReport = $pdo->prepare('UPDATE monthly_reports SET
                profession_experience = :profession,
                supervision_unit = :supervision,
                program_activity_text = :program_text,
                decree_number_text = :decree_text,
                agreement_start_date = :start_date,
                agreement_end_date = :end_date,
                installment_number = :installment,
                boleta_number = :boleta_number,
                boleta_date = :boleta_date,
                boleta_amount = :boleta_amount
                WHERE id = :id AND honorario_user_id = :uid');
            $updateReport->execute([
                'profession' => $sourceType === 'CONVENIO' ? ($finalProfession !== '' ? $finalProfession : null) : $finalProfession,
                'supervision' => $sourceType === 'CONVENIO' ? ($finalSupervision !== '' ? $finalSupervision : null) : $finalSupervision,
                'program_text' => $sourceType === 'CONVENIO' ? ($finalProgram !== '' ? $finalProgram : null) : $finalProgram,
                'decree_text' => $sourceType === 'CONVENIO' ? ($finalDecree !== '' ? $finalDecree : null) : $finalDecree,
                'start_date' => $sourceType === 'CONVENIO' ? ($finalStart !== '' ? $finalStart : null) : $finalStart,
                'end_date' => $sourceType === 'CONVENIO' ? ($finalEnd !== '' ? $finalEnd : null) : $finalEnd,
                'installment' => $finalInstallment,
                'boleta_number' => $finalBoletaNumber !== '' ? $finalBoletaNumber : null,
                'boleta_date' => $finalBoletaDate !== '' ? $finalBoletaDate : null,
                'boleta_amount' => $finalBoletaAmount,
                'id' => $reportId,
                'uid' => $dbUser['id'],
            ]);
                if ($boletaPdf !== null) {
                    $previousBoletaStmt = $pdo->prepare("SELECT stored_path FROM monthly_report_files WHERE report_id = :rid AND file_type = 'BOLETA'");
                    $previousBoletaStmt->execute(['rid' => $reportId]);
                    $previousBoletaPaths = $previousBoletaStmt->fetchAll(PDO::FETCH_COLUMN);

                    $pdo->prepare("DELETE FROM monthly_report_files WHERE report_id = :rid AND file_type = 'BOLETA'")->execute(['rid' => $reportId]);
                    $insertBoletaFile = $pdo->prepare("INSERT INTO monthly_report_files (report_id, file_type, original_name, stored_path, mime_type, size_bytes)
                                                       VALUES (:rid, 'BOLETA', :name, :path, 'application/pdf', :size)");
                    $insertBoletaFile->execute([
                        'rid' => $reportId,
                        'name' => (string) $boletaPdf['original_name'],
                        'path' => (string) $boletaPdf['stored_path'],
                        'size' => isset($_FILES['boleta_pdf']['size']) ? (int) $_FILES['boleta_pdf']['size'] : null,
                    ]);
                }

                $pdo->prepare('DELETE FROM monthly_report_activities WHERE report_id = :rid')->execute(['rid' => $reportId]);

                if ($sourceType === 'CONVENIO' && $agreementId > 0) {
                    $removeAnnexIds = $_POST['remove_annex_ids'] ?? [];
                    if (is_array($removeAnnexIds) && $removeAnnexIds !== []) {
                        if (!hash_equals($_SESSION['report_annex_csrf'], (string) ($_POST['annex_csrf'] ?? ''))) {
                            throw new RuntimeException('La sesión del formulario venció. Vuelve a abrir el informe.');
                        }
                        $annexFilter = " WHERE report_id = :rid AND id = :fid AND file_type = 'OTRO' AND stored_path LIKE 'uploads/anexos/%'";
                        $findAnnex = $pdo->prepare('SELECT stored_path FROM monthly_report_files' . $annexFilter . ' FOR UPDATE');
                        $removeAnnex = $pdo->prepare('DELETE FROM monthly_report_files' . $annexFilter);
                        foreach ($removeAnnexIds as $annexId) {
                            $params = ['rid' => $reportId, 'fid' => (int) $annexId];
                            $findAnnex->execute($params);
                            $storedAnnexPath = $findAnnex->fetchColumn();
                            $findAnnex->closeCursor();
                            if ($storedAnnexPath !== false) {
                                $removeAnnex->execute($params);
                                $removedAnnexPaths[] = $storedAnnexPath;
                            }
                        }
                    }
                    $annexUploads = $_FILES['report_annexes'] ?? [];
                    $insertAnnex = $pdo->prepare("INSERT INTO monthly_report_files (report_id, file_type, original_name, stored_path, mime_type, size_bytes)
                        VALUES (:rid, 'OTRO', :name, :path, 'application/pdf', :size)");
                    foreach (($annexUploads['error'] ?? []) as $i => $uploadError) {
                        if ($uploadError === UPLOAD_ERR_NO_FILE) continue;
                        $annexTmp = $annexUploads['tmp_name'][$i] ?? '';
                        $annexSize = (int) ($annexUploads['size'][$i] ?? 0);
                        if ($uploadError !== UPLOAD_ERR_OK || !is_uploaded_file($annexTmp) || $annexSize > 20 * 1024 * 1024
                            || file_get_contents($annexTmp, false, null, 0, 5) !== '%PDF-') {
                            throw new RuntimeException('Cada anexo debe ser un PDF de hasta 20 MB.');
                        }
                        $annex = uploadPdf(['error' => $uploadError, 'tmp_name' => $annexTmp, 'name' => $annexUploads['name'][$i]],
                            'anexos/' . bin2hex(random_bytes(16)));
                        $newAnnexPaths[] = $annex['stored_path'];
                        $insertAnnex->execute(['rid' => $reportId, 'name' => $annex['original_name'], 'path' => $annex['stored_path'], 'size' => $annexSize]);
                    }
                    $functionStmt = $pdo->prepare('SELECT id, function_text FROM agreement_functions WHERE agreement_id = :aid ORDER BY sort_order ASC, id ASC');
                    $functionStmt->execute(['aid' => $agreementId]);
                    $functions = $functionStmt->fetchAll();

                    if (count($functions) === 0) {
                        throw new RuntimeException('El convenio seleccionado no tiene funciones para cargar actividades.');
                    }

                    $activityTexts = $_POST['activity_texts'] ?? [];
                    if (!is_array($activityTexts)) {
                        throw new RuntimeException('Formato de actividades invalido.');
                    }

                    $insertActivity = $pdo->prepare('INSERT INTO monthly_report_activities (report_id, function_title, activity_description, sort_order) VALUES (:rid, :function_title, :desc, :ord)');
                    $inserted = 0;
                    foreach ($functions as $index => $fn) {
                        $text = isset($activityTexts[$index]) ? trim((string) $activityTexts[$index]) : '';

                        $insertActivity->execute([
                            'rid' => $reportId,
                            'function_title' => (string) ($fn['function_text'] ?? ''),
                            'desc' => $text,
                            'ord' => $index + 1,
                        ]);
                        $inserted++;
                    }

                    if ($inserted === 0) {
                        throw new RuntimeException('No se ingresaron actividades validas.');
                    }
                } else {
                    $manualFunctionTitles = $_POST['manual_function_titles'] ?? [];
                    $manualActivityTexts = $_POST['manual_activity_texts'] ?? [];
                    if (!is_array($manualFunctionTitles) || !is_array($manualActivityTexts)) {
                        throw new RuntimeException('Formato de funciones/actividades manuales invalido.');
                    }

                    $len = max(count($manualFunctionTitles), count($manualActivityTexts));
                    $insertActivity = $pdo->prepare('INSERT INTO monthly_report_activities (report_id, function_title, activity_description, sort_order) VALUES (:rid, :function_title, :desc, :ord)');
                    $inserted = 0;
                    for ($i = 0; $i < $len; $i++) {
                        $functionTitle = trim((string) ($manualFunctionTitles[$i] ?? ''));
                        $activityText = trim((string) ($manualActivityTexts[$i] ?? ''));

                        if ($functionTitle === '' && $activityText === '') {
                            continue;
                        }
                        if ($functionTitle === '' || $activityText === '') {
                            throw new RuntimeException('Cada fila manual debe incluir funcion y actividad.');
                        }

                        $inserted++;
                        $insertActivity->execute([
                            'rid' => $reportId,
                            'function_title' => $functionTitle,
                            'desc' => $activityText,
                            'ord' => $inserted,
                        ]);
                    }

                    if ($inserted === 0) {
                        throw new RuntimeException('Debes ingresar al menos una funcion con su actividad en el informe manual.');
                    }
                }

                $pdo->commit();
            } catch (Throwable $txe) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($newBoletaAbsolutePath !== '' && is_file($newBoletaAbsolutePath)) {
                    @unlink($newBoletaAbsolutePath);
                }
                foreach ($newAnnexPaths as $annexPath) {
                    @unlink(__DIR__ . '/' . $annexPath);
                }
                throw $txe;
            }

            $annexRoot = realpath(__DIR__ . '/uploads/anexos');
            foreach ($removedAnnexPaths as $storedAnnexPath) {
                $resolvedAnnex = realpath(__DIR__ . '/' . $storedAnnexPath);
                if ($annexRoot !== false && $resolvedAnnex !== false && str_starts_with($resolvedAnnex, $annexRoot . DIRECTORY_SEPARATOR) && is_file($resolvedAnnex)) {
                    @unlink($resolvedAnnex);
                }
            }
            if ($boletaPdf !== null) {
                $uploadsRoot = realpath(__DIR__ . DIRECTORY_SEPARATOR . 'uploads');
                foreach ($previousBoletaPaths as $previousBoletaPath) {
                    $previousAbsolutePath = __DIR__ . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string) $previousBoletaPath);
                    $resolvedPreviousPath = realpath($previousAbsolutePath);
                    if (
                        $uploadsRoot !== false
                        && $resolvedPreviousPath !== false
                        && str_starts_with($resolvedPreviousPath, $uploadsRoot . DIRECTORY_SEPARATOR)
                        && is_file($resolvedPreviousPath)
                    ) {
                        @unlink($resolvedPreviousPath);
                    }
                }
            }
            $selectedReportId = $reportId;
            if ($saveDraftOnly) {
                redirectTo('informe_mensual.php?report_id=' . $selectedReportId . '&step=2&notice=draft_saved#reportWizard');
            }
            redirectTo('informe_mensual.php?report_id=' . $selectedReportId . '&step=3&notice=activities_saved#reportWizard');
        } elseif ($action === 'generate_convenio_pdf') {
            $reportId = (int) ($_POST['report_id'] ?? 0);
            prepareConvenioReportPdf($pdo, $reportId, (int) $dbUser['id']);
            $selectedReportId = $reportId;
            $success = 'PDF preparado. Ahora puedes revisarlo y enviarlo a firma.';
        } elseif ($action === 'reopen_rejected') {
            $reportId = (int) ($_POST['report_id'] ?? 0);
            $reportStmt = $pdo->prepare("SELECT source_type,finance_rejected_at FROM monthly_reports WHERE id=:id AND honorario_user_id=:uid AND status='RECHAZADO' LIMIT 1");
            $reportStmt->execute(['id'=>$reportId,'uid'=>$dbUser['id']]);
            $rejected = $reportStmt->fetch();
            if ($rejected === false) throw new RuntimeException('El informe no está disponible para corrección.');
            $source = (string) $rejected['source_type'];
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE signature_requests SET status='ANULADO' WHERE report_id=:id AND status='PENDIENTE'")->execute(['id'=>$reportId]);
            if (trim((string) ($rejected['finance_rejected_at'] ?? '')) === '') {
                $activeFileStmt = $pdo->prepare("SELECT * FROM monthly_report_files WHERE report_id=:id AND file_type='RESPALDO' ORDER BY id DESC LIMIT 1 FOR UPDATE");
                $activeFileStmt->execute(['id'=>$reportId]);
                $activeFile = $activeFileStmt->fetch();
                if ($activeFile !== false) {
                    $pdo->prepare("INSERT IGNORE INTO monthly_report_file_history (report_id,source_file_id,stage,original_name,stored_path,mime_type,size_bytes)
                                   VALUES (:report,:file,'FIRMADO_FUNCIONARIO',:name,:path,:mime,:size)")
                        ->execute(['report'=>$reportId,'file'=>$activeFile['id'],'name'=>$activeFile['original_name'],'path'=>$activeFile['stored_path'],'mime'=>$activeFile['mime_type'],'size'=>$activeFile['size_bytes']]);
                    $pdo->prepare("UPDATE monthly_report_files SET file_type='HISTORICO' WHERE id=:id")->execute(['id'=>$activeFile['id']]);
                }
                if ($source === 'MANUAL') {
                    $originalStmt = $pdo->prepare("SELECT original_name,stored_path,mime_type,size_bytes FROM monthly_report_file_history WHERE report_id=:id AND stage='ORIGINAL' ORDER BY id DESC LIMIT 1");
                    $originalStmt->execute(['id'=>$reportId]);
                    $original = $originalStmt->fetch();
                    if ($original !== false && is_file(__DIR__ . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string) $original['stored_path']))) {
                        $pdo->prepare("INSERT INTO monthly_report_files (report_id,file_type,original_name,stored_path,mime_type,size_bytes) VALUES (:report,'RESPALDO',:name,:path,:mime,:size)")
                            ->execute(['report'=>$reportId,'name'=>$original['original_name'],'path'=>$original['stored_path'],'mime'=>$original['mime_type'],'size'=>$original['size_bytes']]);
                    }
                }
            }
            $pdo->prepare("UPDATE monthly_reports SET status='BORRADOR' WHERE id=:id")->execute(['id'=>$reportId]);
            $pdo->commit();
            $success = $source === 'MANUAL' ? 'Informe abierto para corrección. Puedes conservar el PDF original o eliminarlo y adjuntar uno corregido.' : 'Informe abierto para corrección. Corrige las actividades y prepara nuevamente el PDF.';
        } elseif ($action === 'save_manual_boleta') {
            $reportId = (int) ($_POST['report_id'] ?? 0);
            $selectedReportId = $reportId;
            $wizardStep = 2;
            $saveManualDraftOnly = (string) ($_POST['wizard_submit'] ?? 'save') === 'save';
            $number = trim((string) ($_POST['boleta_number'] ?? ''));
            $date = trim((string) ($_POST['boleta_date'] ?? ''));
            $amountRaw = trim((string) ($_POST['boleta_amount'] ?? ''));
            $normalizedAmount = normalizeBoletaAmount($amountRaw);
            $amount = $normalizedAmount !== null ? (float) $normalizedAmount : null;
            $saveManualProfileRecords = isset($_POST['save_profile_records']);
            $manualAgreementNumber = trim((string) ($_POST['agreement_number_manual'] ?? ''));
            $manualAgreementDate = trim((string) ($_POST['agreement_date_manual'] ?? ''));
            $manualInstallmentsTotal = (int) ($_POST['installments_total_manual'] ?? 0);
            $manualDecreeDate = trim((string) ($_POST['decree_date_manual'] ?? ''));
            $manualStmt = $pdo->prepare("SELECT * FROM monthly_reports WHERE id=:id AND honorario_user_id=:uid AND source_type='MANUAL' AND status IN ('BORRADOR','RECHAZADO') LIMIT 1");
            $manualStmt->execute(['id'=>$reportId,'uid'=>$dbUser['id']]);
            $manualReport = $manualStmt->fetch();
            if ($manualReport === false) throw new RuntimeException('El informe manual ya no permite modificar sus documentos.');
            $dateIssue = reportPeriodDateIssue((int) $manualReport['report_year'], (int) $manualReport['report_month'], [
                'del convenio' => $manualAgreementDate,
                'del decreto' => $manualDecreeDate !== '' ? $manualDecreeDate : ($manualReport['decree_date'] ?? ''),
                'de inicio de vigencia' => $manualReport['agreement_start_date'],
            ]);
            if ($dateIssue !== '') throw new RuntimeException($dateIssue);
            $manualUploadErrors = [];
            $safeManualUpload = static function (array $file, string $directory, string $label) use (&$manualUploadErrors): ?array {
                try {
                    if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK
                        && file_get_contents((string) $file['tmp_name'], false, null, 0, 5) !== '%PDF-') {
                        throw new RuntimeException('El archivo no tiene un formato PDF válido.');
                    }
                    return uploadPdf($file, $directory . '/' . bin2hex(random_bytes(8)));
                } catch (Throwable $uploadError) {
                    $manualUploadErrors[] = $label . ': ' . $uploadError->getMessage();
                    return null;
                }
            };
            $reportPdf = $safeManualUpload($_FILES['report_pdf'] ?? [], 'reports/manuales', 'Informe');
            $agreementPdf = $safeManualUpload($_FILES['agreement_pdf'] ?? [], 'agreements/' . $dbUser['run'], 'Convenio');
            $decreePdf = $safeManualUpload($_FILES['decree_pdf'] ?? [], 'decrees/' . $dbUser['run'], 'Decreto');
            $boletaPdf = $safeManualUpload($_FILES['boleta_pdf'] ?? [], 'reports/boletas', 'Boleta');
            $existingManualFilesStmt = $pdo->prepare("SELECT file_type, COUNT(*) AS total FROM monthly_report_files
                                                       WHERE report_id=:id AND file_type IN ('RESPALDO','CONVENIO_FIRMADO','DECRETO','BOLETA')
                                                       GROUP BY file_type");
            $existingManualFilesStmt->execute(['id' => $reportId]);
            $existingManualFileTypes = [];
            foreach ($existingManualFilesStmt->fetchAll() as $existingManualFile) {
                $existingManualFileTypes[(string) $existingManualFile['file_type']] = (int) $existingManualFile['total'] > 0;
            }
            $manualPostSaveError = $manualUploadErrors !== []
                ? 'Se guardaron los campos y archivos válidos. Revisa estos archivos: ' . implode(' ', $manualUploadErrors)
                : '';
            if (strlen($number) > 80) {
                $manualPostSaveError .= ' El número de boleta supera el largo permitido.';
                $number = (string) ($manualReport['boleta_number'] ?? '');
            }
            if ($date !== '' && (DateTimeImmutable::createFromFormat('!Y-m-d', $date) ?: new DateTimeImmutable('1900-01-01'))->format('Y-m-d') !== $date) {
                $manualPostSaveError .= ' La fecha de boleta no es válida.';
                $date = (string) ($manualReport['boleta_date'] ?? '');
            }
            if ($amountRaw !== '' && ($amount === null || !is_finite($amount) || $amount <= 0 || $amount > 999999999999.99)) {
                $manualPostSaveError .= ' El valor total de la boleta no es válido.';
                $amount = $manualReport['boleta_amount'] !== null ? (float) $manualReport['boleta_amount'] : null;
            }
            if (!$saveManualDraftOnly) {
                $missingManualDocuments = [];
                if ($number === '') $missingManualDocuments[] = 'número de boleta';
                if ($date === '') $missingManualDocuments[] = 'fecha de boleta';
                if ($amount === null || $amount <= 0) $missingManualDocuments[] = 'valor total de la boleta';
                if ($reportPdf === null && !($existingManualFileTypes['RESPALDO'] ?? false)) $missingManualDocuments[] = 'PDF del informe';
                if ($decreePdf === null && !($existingManualFileTypes['DECRETO'] ?? false)) $missingManualDocuments[] = 'PDF del decreto';
                if ($agreementPdf === null && !($existingManualFileTypes['CONVENIO_FIRMADO'] ?? false)) $missingManualDocuments[] = 'PDF del convenio';
                if ($boletaPdf === null && !($existingManualFileTypes['BOLETA'] ?? false)) $missingManualDocuments[] = 'PDF de la boleta';
                if ($missingManualDocuments !== []) {
                    $pendingMessage = 'El borrador conserva los datos y documentos válidos. Completa los antecedentes pendientes: ' . implode(', ', $missingManualDocuments) . '.';
                    $manualPostSaveError = trim($manualPostSaveError . ' ' . $pendingMessage);
                }
            }
            $pdo->beginTransaction();
            try {
                $lock = $pdo->prepare("SELECT status FROM monthly_reports WHERE id=:id AND honorario_user_id=:uid AND source_type='MANUAL' FOR UPDATE");
                $lock->execute(['id'=>$reportId,'uid'=>$dbUser['id']]);
                if (!in_array((string) $lock->fetchColumn(), ['BORRADOR','RECHAZADO'], true)) {
                    throw new RuntimeException('El informe ya fue enviado y no admite modificaciones.');
                }
                $pdo->prepare('UPDATE monthly_reports SET boleta_number=:number,boleta_date=:date,boleta_amount=:amount,decree_date=COALESCE(:decree_date,decree_date) WHERE id=:id AND honorario_user_id=:uid')
                    ->execute(['number'=>$number !== '' ? $number : null,'date'=>$date !== '' ? $date : null,'amount'=>$amount,'decree_date'=>$manualDecreeDate !== '' ? $manualDecreeDate : null,'id'=>$reportId,'uid'=>$dbUser['id']]);
                $manualUploads = [
                    ['file' => $reportPdf, 'type' => 'RESPALDO', 'input' => 'report_pdf'],
                    ['file' => $decreePdf, 'type' => 'DECRETO', 'input' => 'decree_pdf'],
                    ['file' => $agreementPdf, 'type' => 'CONVENIO_FIRMADO', 'input' => 'agreement_pdf'],
                    ['file' => $boletaPdf, 'type' => 'BOLETA', 'input' => 'boleta_pdf'],
                ];
                $replaceManualFile = $pdo->prepare("INSERT INTO monthly_report_files (report_id,file_type,original_name,stored_path,mime_type,size_bytes)
                                                    VALUES (:id,:type,:name,:path,'application/pdf',:size)");
                foreach ($manualUploads as $manualUpload) {
                    if ($manualUpload['file'] === null) continue;
                    $pdo->prepare('DELETE FROM monthly_report_files WHERE report_id=:id AND file_type=:type')
                        ->execute(['id' => $reportId, 'type' => $manualUpload['type']]);
                    $replaceManualFile->execute([
                        'id' => $reportId,
                        'type' => $manualUpload['type'],
                        'name' => $manualUpload['file']['original_name'],
                        'path' => $manualUpload['file']['stored_path'],
                        'size' => (int) ($_FILES[$manualUpload['input']]['size'] ?? 0),
                    ]);
                }
                $pdo->commit();
                if ($saveManualProfileRecords) {
                    $manualDecreeNumber = trim((string) ($manualReport['decree_number_text'] ?? ''));
                    if ($manualAgreementNumber === '' || $manualAgreementDate === '' || $manualInstallmentsTotal < 1 || $manualDecreeNumber === '' || $manualDecreeDate === '') {
                        $manualPostSaveError = trim($manualPostSaveError . ' Los datos y documentos válidos se guardaron. Para guardar convenio y decreto en tu perfil completa número y fecha del convenio, total de cuotas, número y fecha del decreto.');
                    }
                    if ($manualPostSaveError === '') {
                    $pdo->beginTransaction();
                    $profileFilesStmt = $pdo->prepare("SELECT file_type, original_name, stored_path FROM monthly_report_files
                                                       WHERE report_id=:id AND file_type IN ('CONVENIO_FIRMADO','DECRETO')");
                    $profileFilesStmt->execute(['id' => $reportId]);
                    $profileFiles = [];
                    foreach ($profileFilesStmt->fetchAll() as $profileFile) $profileFiles[(string) $profileFile['file_type']] = $profileFile;
                    if (!isset($profileFiles['CONVENIO_FIRMADO'], $profileFiles['DECRETO'])) {
                        $manualPostSaveError = 'Los antecedentes se guardaron como borrador. Adjunta el convenio y el decreto antes de guardarlos en tu perfil.';
                    } else {
                    $decreeInsert = $pdo->prepare('INSERT INTO decrees (honorario_user_id,decree_number,decree_date,pdf_original_name,pdf_path,created_by_user_id)
                                                   VALUES (:uid,:number,:date,:name,:path,:actor)
                                                   ON DUPLICATE KEY UPDATE decree_date=VALUES(decree_date),pdf_original_name=VALUES(pdf_original_name),pdf_path=VALUES(pdf_path)');
                    $decreeInsert->execute([
                        'uid' => $dbUser['id'], 'number' => $manualDecreeNumber, 'date' => $manualDecreeDate,
                        'name' => $profileFiles['DECRETO']['original_name'], 'path' => $profileFiles['DECRETO']['stored_path'], 'actor' => $dbUser['id'],
                    ]);
                    $decreeFind = $pdo->prepare('SELECT id FROM decrees WHERE honorario_user_id=:uid AND decree_number=:number LIMIT 1');
                    $decreeFind->execute(['uid' => $dbUser['id'], 'number' => $manualDecreeNumber]);
                    $profileDecreeId = (int) $decreeFind->fetchColumn();
                    $agreementInsert = $pdo->prepare('INSERT INTO agreements (honorario_user_id,agreement_number,agreement_date,start_date,end_date,installments_total,program_item,profession_experience,supervision_unit,decree_id,pdf_original_name,pdf_path,status,created_by_user_id)
                                                      VALUES (:uid,:number,:date,:start,:end,:installments,:program,:profession,:supervision,:decree,:name,:path,\'VIGENTE\',:actor)
                                                      ON DUPLICATE KEY UPDATE id=id');
                    $agreementInsert->execute([
                        'uid' => $dbUser['id'], 'number' => $manualAgreementNumber, 'date' => $manualAgreementDate,
                        'start' => $manualReport['agreement_start_date'], 'end' => $manualReport['agreement_end_date'],
                        'installments' => $manualInstallmentsTotal, 'program' => $manualReport['program_activity_text'],
                        'profession' => $manualReport['profession_experience'], 'supervision' => $manualReport['supervision_unit'],
                        'decree' => $profileDecreeId, 'name' => $profileFiles['CONVENIO_FIRMADO']['original_name'],
                        'path' => $profileFiles['CONVENIO_FIRMADO']['stored_path'], 'actor' => $dbUser['id'],
                    ]);
                    }
                    $pdo->commit();
                    }
                }
            } catch (Throwable $manualBoletaError) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $manualBoletaError;
            }
            if ($manualPostSaveError !== '') {
                $wizardStep = 2;
                throw new RuntimeException($manualPostSaveError);
            }
            if ($saveManualDraftOnly) {
                redirectTo('informe_mensual.php?report_id=' . $reportId . '&step=2&notice=draft_saved#reportWizard');
            }
            redirectTo('informe_mensual.php?report_id=' . $reportId . '&step=3&notice=manual_boleta_saved#reportWizard');
        } elseif ($action === 'send_signature_request') {
            $reportId = (int) ($_POST['report_id'] ?? 0);
            $selectedReportId = $reportId;
            if (!$reportSgdEnabled) throw new RuntimeException('El flujo de firma está en modo impresión. Vuelve a la revisión para abrir los PDF.');
            $dateIssue = savedReportPeriodDateIssue($pdo, $reportId, (int) $dbUser['id']);
            if ($dateIssue !== '') throw new RuntimeException($dateIssue);
            $fileId = (int) ($_POST['file_id'] ?? 0);

            $boletaRequirementStmt = $pdo->prepare("SELECT r.source_type, r.boleta_number, r.boleta_date, r.boleta_amount,
                                                           (SELECT COUNT(*) FROM monthly_report_activities ra WHERE ra.report_id = r.id) AS activities_count,
                                                           EXISTS(SELECT 1 FROM monthly_report_files bf WHERE bf.report_id = r.id AND bf.file_type = 'BOLETA') AS has_boleta_pdf,
                                                           EXISTS(SELECT 1 FROM monthly_report_files rf WHERE rf.report_id = r.id AND rf.file_type = 'RESPALDO') AS has_report_pdf,
                                                           EXISTS(SELECT 1 FROM monthly_report_files df WHERE df.report_id = r.id AND df.file_type = 'DECRETO') AS has_decree_pdf,
                                                           EXISTS(SELECT 1 FROM monthly_report_files af WHERE af.report_id = r.id AND af.file_type = 'CONVENIO_FIRMADO') AS has_agreement_pdf
                                                    FROM monthly_reports r
                                                    WHERE r.id = :id AND r.honorario_user_id = :uid
                                                    LIMIT 1");
            $boletaRequirementStmt->execute(['id' => $reportId, 'uid' => $dbUser['id']]);
            $boletaRequirement = $boletaRequirementStmt->fetch();
            if ($boletaRequirement === false) {
                throw new RuntimeException('Informe no encontrado para enviar a firma.');
            }
            if ((string) ($boletaRequirement['source_type'] ?? '') === 'MANUAL') {
                throw new RuntimeException('Los informes manuales ya vienen firmados. Utiliza la opción Enviar al director.');
            }
            if ((string) ($boletaRequirement['source_type'] ?? '') === 'CONVENIO' && (int) ($boletaRequirement['activities_count'] ?? 0) < 1) {
                throw new RuntimeException('Debes completar las actividades del informe antes de enviarlo a firma.');
            }
            $missingBoletaData = [];
            if (trim((string) ($boletaRequirement['boleta_number'] ?? '')) === '') $missingBoletaData[] = 'número de boleta';
            if (trim((string) ($boletaRequirement['boleta_date'] ?? '')) === '') $missingBoletaData[] = 'fecha de boleta';
            if ((float) ($boletaRequirement['boleta_amount'] ?? 0) <= 0) $missingBoletaData[] = 'valor total de la boleta';
            if ((int) ($boletaRequirement['has_boleta_pdf'] ?? 0) !== 1) $missingBoletaData[] = 'archivo PDF de la boleta';
            if ($missingBoletaData !== []) {
                throw new RuntimeException('Antes de firmar debes completar: ' . implode(', ', $missingBoletaData) . '. Guarda nuevamente el informe y luego intenta firmar.');
            }
            $pendingRequestStmt = $pdo->prepare("SELECT id FROM signature_requests WHERE report_id = :id AND status = 'PENDIENTE' LIMIT 1");
            $pendingRequestStmt->execute(['id' => $reportId]);
            if ($pendingRequestStmt->fetchColumn() !== false) {
                throw new RuntimeException('El informe ya fue enviado a firma del funcionario.');
            }
            if ($fileId < 1 && isset($_POST['prepare_convenio_pdf'])) {
                $preparedFile = prepareConvenioReportPdf($pdo, $reportId, (int) $dbUser['id']);
                $fileId = (int) $preparedFile['file_id'];
            }

            $pdo->prepare('UPDATE monthly_reports r INNER JOIN system_users u ON u.id=r.honorario_user_id SET r.direction_id=u.direction_id WHERE r.id=:id AND r.honorario_user_id=:uid')->execute(['id'=>$reportId,'uid'=>$dbUser['id']]);
            $signatureDataStmt = $pdo->prepare('SELECT r.id, r.report_month, r.report_year, r.provider_name, r.direction_id, u.id AS user_id, u.first_names, u.last_names, u.full_name, u.email, f.id AS file_id,
                                                       EXISTS(SELECT 1 FROM signature_requests signed_sr WHERE signed_sr.report_file_id = f.id AND signed_sr.status = \'FIRMADO\') AS is_signed
                                                FROM monthly_reports r
                                                INNER JOIN system_users u ON u.id = r.honorario_user_id
                                                INNER JOIN monthly_report_files f ON f.report_id = r.id AND f.file_type = \'RESPALDO\'
                                                WHERE r.id = :rid AND f.id = :fid AND r.honorario_user_id = :uid
                                                LIMIT 1');
            $signatureDataStmt->execute(['rid' => $reportId, 'fid' => $fileId, 'uid' => $dbUser['id']]);
            $signatureData = $signatureDataStmt->fetch();
            if ($signatureData === false) {
                throw new RuntimeException('No fue posible encontrar el informe que deseas firmar.');
            }

            if ((int) ($signatureData['direction_id'] ?? 0) < 1) {
                throw new RuntimeException('El administrador debe asignarte una dirección antes de enviar el informe.');
            }

            if ((int) ($signatureData['is_signed'] ?? 0) === 1) {
                throw new RuntimeException('Este informe ya fue firmado y no se puede volver a enviar para firma.');
            }

            $recipientEmail = trim((string) ($signatureData['email'] ?? ''));
            if ($recipientEmail === '' || filter_var($recipientEmail, FILTER_VALIDATE_EMAIL) === false) {
                throw new RuntimeException('Debes solicitar al administrador que registre un correo válido en tus datos personales.');
            }

            $rawToken = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $rawToken);
            $expiresAt = (new DateTimeImmutable('+24 hours'))->format('Y-m-d H:i:s');
            $pdo->prepare("UPDATE signature_requests SET status = 'ANULADO' WHERE report_file_id = :fid AND status = 'PENDIENTE'")->execute(['fid' => $fileId]);
            $insertRequest = $pdo->prepare('INSERT INTO signature_requests (report_id, report_file_id, honorario_user_id, recipient_email, token_hash, expires_at)
                                            VALUES (:rid, :fid, :uid, :email, :token, :expires)');
            $insertRequest->execute([
                'rid' => $reportId,
                'fid' => $fileId,
                'uid' => $dbUser['id'],
                'email' => $recipientEmail,
                'token' => $tokenHash,
                'expires' => $expiresAt,
            ]);
            $requestId = (int) $pdo->lastInsertId();

            $signUrl = appUrl('firmar.php?token=' . rawurlencode($rawToken));
            $recipientName = trim((string) ($signatureData['first_names'] ?? '') . ' ' . (string) ($signatureData['last_names'] ?? ''));
            if ($recipientName === '') $recipientName = (string) $signatureData['full_name'];
            $subject = 'Firma de informe mensual - ' . (int) $signatureData['report_month'] . '/' . (int) $signatureData['report_year'];
            $safeName = htmlspecialchars($recipientName, ENT_QUOTES, 'UTF-8');
            $safeUrl = htmlspecialchars($signUrl, ENT_QUOTES, 'UTF-8');
            $message = '<html><body style="font-family:Arial,sans-serif;color:#17324a">'
                . '<h2>Firma de informe mensual</h2>'
                . '<p>Hola ' . $safeName . ',</p>'
                . '<p>Se ha solicitado tu firma para el informe mensual. Abre el siguiente enlace desde tu teléfono o computador:</p>'
                . '<p><a href="' . $safeUrl . '" style="display:inline-block;padding:12px 18px;background:#0b7285;color:#fff;text-decoration:none;border-radius:8px">Revisar y firmar informe</a></p>'
                . '<p>Este enlace es personal, solo puede utilizarse una vez y vence en 24 horas. No lo compartas.</p>'
                . '</body></html>';
            $textMessage = "Hola {$recipientName},\n\nRevisa y firma tu informe en: {$signUrl}\n\nEl enlace vence en 24 horas y solo puede utilizarse una vez.";

            try {
                sendSmtpMail($recipientEmail, $recipientName, $subject, $message, $textMessage);
            } catch (Throwable $mailError) {
                $pdo->prepare("UPDATE signature_requests SET status = 'ANULADO' WHERE id = :id")->execute(['id' => $requestId]);
                throw new RuntimeException('No fue posible enviar el correo SMTP: ' . $mailError->getMessage());
            }

            $pdo->prepare('UPDATE signature_requests SET sent_at = NOW() WHERE id = :id')->execute(['id' => $requestId]);
            $success = 'Enlace seguro de firma enviado a ' . $recipientEmail . '.';
            $selectedReportId = 0;
        } elseif ($action === 'delete_report') {
            $reportId = (int) ($_POST['report_id'] ?? 0);
            if ($reportId < 1) {
                throw new RuntimeException('Informe no válido para eliminar.');
            }

            $storedPaths = [];
            $pdo->beginTransaction();
            try {
                $reportStmt = $pdo->prepare('SELECT r.id, r.status, r.director_signed_at, r.submitted_at,
                                                    EXISTS(SELECT 1 FROM signature_requests sr WHERE sr.report_id = r.id AND (sr.sent_at IS NOT NULL OR sr.status IN (\'PENDIENTE\', \'FIRMADO\', \'EXPIRADO\'))) AS has_signature_request
                                             FROM monthly_reports r
                                             WHERE r.id = :id AND r.honorario_user_id = :uid
                                             LIMIT 1
                                             FOR UPDATE');
                $reportStmt->execute(['id' => $reportId, 'uid' => $dbUser['id']]);
                $reportToDelete = $reportStmt->fetch();
                if ($reportToDelete === false) {
                    throw new RuntimeException('Informe no encontrado para eliminar.');
                }

                if (
                    (string) ($reportToDelete['status'] ?? '') !== 'BORRADOR'
                    || trim((string) ($reportToDelete['submitted_at'] ?? '')) !== ''
                    || (int) ($reportToDelete['has_signature_request'] ?? 0) === 1
                ) {
                    throw new RuntimeException('El informe no se puede borrar porque ya fue enviado a firma.');
                }
                $filePathsStmt = $pdo->prepare('SELECT stored_path FROM monthly_report_files WHERE report_id = :rid');
                $filePathsStmt->execute(['rid' => $reportId]);
                $storedPaths = array_merge($storedPaths, $filePathsStmt->fetchAll(PDO::FETCH_COLUMN));

                $signaturePathsStmt = $pdo->prepare('SELECT signed_signature_path
                                                     FROM signature_requests
                                                     WHERE report_id = :rid AND signed_signature_path IS NOT NULL');
                $signaturePathsStmt->execute(['rid' => $reportId]);
                $storedPaths = array_merge($storedPaths, $signaturePathsStmt->fetchAll(PDO::FETCH_COLUMN));

                $deleteReportStmt = $pdo->prepare('DELETE FROM monthly_reports WHERE id = :id AND honorario_user_id = :uid');
                $deleteReportStmt->execute(['id' => $reportId, 'uid' => $dbUser['id']]);
                if ($deleteReportStmt->rowCount() !== 1) {
                    throw new RuntimeException('No fue posible eliminar el informe.');
                }

                $pdo->commit();
            } catch (Throwable $deleteError) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $deleteError;
            }

            $uploadsRoot = realpath(__DIR__ . DIRECTORY_SEPARATOR . 'uploads');
            foreach (array_unique(array_filter(array_map('strval', $storedPaths))) as $storedPath) {
                $isStillReferenced = false;
                $referenceQueries = [
                    'SELECT 1 FROM monthly_report_files WHERE stored_path = :path LIMIT 1',
                    'SELECT 1 FROM signature_requests WHERE signed_signature_path = :path LIMIT 1',
                    'SELECT 1 FROM agreements WHERE pdf_path = :path LIMIT 1',
                    'SELECT 1 FROM decrees WHERE pdf_path = :path LIMIT 1',
                    'SELECT 1 FROM honorario_signatures WHERE stored_path = :path LIMIT 1',
                    'SELECT 1 FROM director_profiles WHERE signature_path = :path LIMIT 1',
                ];

                try {
                    foreach ($referenceQueries as $referenceQuery) {
                        $referenceStmt = $pdo->prepare($referenceQuery);
                        $referenceStmt->execute(['path' => $storedPath]);
                        if ($referenceStmt->fetchColumn() !== false) {
                            $isStillReferenced = true;
                            break;
                        }
                    }
                } catch (Throwable $cleanupReferenceError) {
                    $isStillReferenced = true;
                }

                if ($isStillReferenced || $uploadsRoot === false) {
                    continue;
                }

                $absolutePath = __DIR__ . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $storedPath);
                $resolvedPath = realpath($absolutePath);
                if (
                    $resolvedPath !== false
                    && str_starts_with($resolvedPath, $uploadsRoot . DIRECTORY_SEPARATOR)
                    && is_file($resolvedPath)
                ) {
                    @unlink($resolvedPath);
                }
            }

            $selectedReportId = 0;
            $success = 'Informe eliminado correctamente.';
        } elseif ($action === 'delete_pdf') {
            $reportId = (int) ($_POST['report_id'] ?? 0);
            $fileId = (int) ($_POST['file_id'] ?? 0);

            $fileStmt = $pdo->prepare('SELECT f.id, f.stored_path,
                                              EXISTS(SELECT 1 FROM signature_requests sr WHERE sr.report_file_id = f.id AND sr.status = \'FIRMADO\') AS is_signed
                                       FROM monthly_report_files f
                                       INNER JOIN monthly_reports r ON r.id = f.report_id
                                       WHERE f.id = :fid
                                         AND f.report_id = :rid
                                         AND f.file_type = \'RESPALDO\'
                                         AND r.honorario_user_id = :uid
                                         AND r.status IN (\'BORRADOR\', \'RECHAZADO\')
                                         AND NOT EXISTS(SELECT 1 FROM signature_requests sr WHERE sr.report_id = r.id AND sr.status = \'PENDIENTE\')
                                       LIMIT 1');
            $fileStmt->execute(['fid' => $fileId, 'rid' => $reportId, 'uid' => $dbUser['id']]);
            $pdfToDelete = $fileStmt->fetch();
            if ($pdfToDelete === false) {
                throw new RuntimeException('PDF no encontrado para eliminar.');
            }

            if ((int) ($pdfToDelete['is_signed'] ?? 0) === 1) {
                throw new RuntimeException('El informe firmado no se puede borrar.');
            }

            $storedPath = (string) $pdfToDelete['stored_path'];
            $absolutePath = __DIR__ . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $storedPath);
            $uploadsRoot = realpath(__DIR__ . DIRECTORY_SEPARATOR . 'uploads');
            $resolvedPath = realpath($absolutePath);

            $pdo->prepare('DELETE FROM monthly_report_files WHERE id = :id')->execute(['id' => $fileId]);
            $historicalReference = $pdo->prepare('SELECT 1 FROM monthly_report_file_history WHERE stored_path=:path LIMIT 1');
            $historicalReference->execute(['path'=>$storedPath]);
            if (
                $historicalReference->fetchColumn() === false
                &&
                $uploadsRoot !== false
                && $resolvedPath !== false
                && str_starts_with($resolvedPath, $uploadsRoot . DIRECTORY_SEPARATOR)
                && is_file($resolvedPath)
            ) {
                unlink($resolvedPath);
            }

            $success = 'PDF eliminado. Ahora puedes cargar uno nuevo.';
        } elseif ($action === 'upload_pdf') {
            $reportId = (int) ($_POST['report_id'] ?? 0);

            $reportStmt = $pdo->prepare('SELECT id FROM monthly_reports WHERE id = :id AND honorario_user_id = :uid AND status IN (\'BORRADOR\', \'RECHAZADO\') AND NOT EXISTS(SELECT 1 FROM signature_requests sr WHERE sr.report_id = monthly_reports.id AND sr.status = \'PENDIENTE\') LIMIT 1');
            $reportStmt->execute(['id' => $reportId, 'uid' => $dbUser['id']]);
            if ($reportStmt->fetch() === false) {
                throw new RuntimeException('Informe no encontrado para adjuntar PDF.');
            }

            $file = uploadPdf($_FILES['report_pdf'] ?? [], 'reports');
            if ($file === null) {
                throw new RuntimeException('Debes seleccionar un PDF para adjuntar.');
            }

            $sizeBytes = isset($_FILES['report_pdf']['size']) ? (int) $_FILES['report_pdf']['size'] : null;
            $mimeType = isset($_FILES['report_pdf']['type']) ? (string) $_FILES['report_pdf']['type'] : null;

            $insertFile = $pdo->prepare('INSERT INTO monthly_report_files (report_id, file_type, original_name, stored_path, mime_type, size_bytes) VALUES (:rid, :type, :oname, :spath, :mime, :size)');
            $insertFile->execute([
                'rid' => $reportId,
                'type' => 'RESPALDO',
                'oname' => (string) $file['original_name'],
                'spath' => (string) $file['stored_path'],
                'mime' => $mimeType,
                'size' => $sizeBytes,
            ]);

            $success = 'PDF del informe adjuntado correctamente.';
        } else {
            throw new RuntimeException('Accion no valida.');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e->getMessage();
        if ($action === 'create_report') {
            $showCreateForm = true;
            $selectedCreateSource = $sourceType ?? $selectedCreateSource;
            if ($selectedCreateSource === 'CONVENIO') {
                $createReportRetry = $_POST;
            }
        } elseif ($action === 'save_activities' || $action === 'save_manual_boleta') {
            $wizardStep = 2;
        } elseif ($action === 'send_signature_request') {
            $wizardStep = 4;
        }
    }
}

$reportsStmt = $pdo->prepare('SELECT r.*,
    (SELECT COUNT(*) FROM monthly_report_activities a WHERE a.report_id = r.id) AS activities_count,
    (SELECT COUNT(*) FROM signature_requests sr WHERE sr.report_id = r.id AND (sr.sent_at IS NOT NULL OR sr.status IN (\'PENDIENTE\', \'FIRMADO\', \'EXPIRADO\'))) AS signature_requests_count,
    (SELECT COUNT(*) FROM monthly_report_files bf WHERE bf.report_id = r.id AND bf.file_type = \'BOLETA\') AS boleta_file_count,
    EXISTS(SELECT 1 FROM agreements a LEFT JOIN decrees d ON d.id=a.decree_id WHERE a.id=r.agreement_id AND NULLIF(d.pdf_path, \'\') IS NOT NULL)
    OR EXISTS(SELECT 1 FROM monthly_report_files f WHERE f.report_id=r.id AND f.file_type=\'DECRETO\') AS has_decree_pdf,
    EXISTS(SELECT 1 FROM agreements a WHERE a.id=r.agreement_id AND NULLIF(a.pdf_path, \'\') IS NOT NULL)
    OR EXISTS(SELECT 1 FROM monthly_report_files f WHERE f.report_id=r.id AND f.file_type=\'CONVENIO_FIRMADO\') AS has_agreement_pdf,
    (SELECT COUNT(*) FROM monthly_report_files f WHERE f.report_id = r.id AND f.file_type = \'RESPALDO\') AS pdf_count
FROM monthly_reports r
WHERE r.honorario_user_id = :uid
ORDER BY r.report_year DESC, r.report_month DESC, r.id DESC');
$reportsStmt->execute(['uid' => $dbUser['id']]);
$reports = $reportsStmt->fetchAll();
$usedAgreementPeriods = [];
foreach ($reports as $report) {
    if ($report['source_type'] !== 'CONVENIO' || empty($report['agreement_id'])) continue;
    $usedAgreementPeriods[(int) $report['agreement_id']][] = (int) $report['report_year'] * 100 + (int) $report['report_month'];
}

$pdfFilesByReport = [];
$paperExtrasByReport = [];
$annexesByReport = [];
if (count($reports) > 0) {
    $pdfFileStmt = $pdo->prepare('SELECT f.id, f.report_id, f.original_name, f.size_bytes, f.file_type, f.stored_path,
                                         EXISTS(SELECT 1 FROM signature_requests sr WHERE sr.report_file_id = f.id AND sr.status = \'FIRMADO\') AS is_signed,
                                         EXISTS(SELECT 1 FROM signature_requests sr WHERE sr.report_file_id = f.id AND sr.status = \'PENDIENTE\') AS is_pending_signature
                                  FROM monthly_report_files f
                                  INNER JOIN monthly_reports r ON r.id = f.report_id
                                  WHERE r.honorario_user_id = :uid AND (f.file_type = \'RESPALDO\' OR (f.file_type = \'OTRO\' AND (f.stored_path LIKE \'uploads/paper_archive_extras/%\' OR f.stored_path LIKE \'uploads/anexos/%\')))
                                  ORDER BY f.id DESC');
    $pdfFileStmt->execute(['uid' => $dbUser['id']]);
    foreach ($pdfFileStmt->fetchAll() as $pdfFileRow) {
        $reportKey = (int) $pdfFileRow['report_id'];
        if ($pdfFileRow['file_type'] === 'OTRO') {
            if (str_starts_with($pdfFileRow['stored_path'], 'uploads/anexos/')) {
                $annexesByReport[$reportKey][] = $pdfFileRow;
            } else {
                $paperExtrasByReport[$reportKey] ??= $pdfFileRow;
            }
            continue;
        }
        if (!isset($pdfFilesByReport[$reportKey])) {
            $pdfFilesByReport[$reportKey] = $pdfFileRow;
        }
    }
}
$boletaFilesByReport = [];
if (count($reports) > 0) {
    $boletaFileStmt = $pdo->prepare("SELECT f.id, f.report_id, f.original_name, f.stored_path
                                     FROM monthly_report_files f
                                     INNER JOIN monthly_reports r ON r.id = f.report_id
                                     WHERE r.honorario_user_id = :uid AND f.file_type = 'BOLETA'
                                     ORDER BY f.id DESC");
    $boletaFileStmt->execute(['uid' => $dbUser['id']]);
    foreach ($boletaFileStmt->fetchAll() as $boletaFileRow) {
        $reportKey = (int) $boletaFileRow['report_id'];
        if (!isset($boletaFilesByReport[$reportKey])) {
            $boletaFilesByReport[$reportKey] = $boletaFileRow;
        }
    }
}
$certificateFilesByReport = [];
$sgdSubmissionsByReport = [];
if (count($reports) > 0) {
    $certificateFileStmt = $pdo->prepare("SELECT f.id, f.report_id, f.original_name, f.stored_path
                                          FROM monthly_report_files f
                                          INNER JOIN monthly_reports r ON r.id=f.report_id
                                          WHERE r.honorario_user_id=:uid AND f.file_type='CERTIFICADO'
                                          ORDER BY f.id DESC");
    $certificateFileStmt->execute(['uid' => $dbUser['id']]);
    foreach ($certificateFileStmt->fetchAll() as $certificateFileRow) {
        $reportKey = (int) $certificateFileRow['report_id'];
        if (!isset($certificateFilesByReport[$reportKey])) $certificateFilesByReport[$reportKey] = $certificateFileRow;
    }
    if ($sgdStorageReady) {
        $sgdSubmissionStmt = $pdo->prepare('SELECT s.* FROM certificate_sgd_submissions s
                                            INNER JOIN monthly_reports r ON r.id=s.report_id
                                            WHERE r.honorario_user_id=:uid ORDER BY s.version DESC,s.id DESC');
        $sgdSubmissionStmt->execute(['uid' => $dbUser['id']]);
        foreach ($sgdSubmissionStmt->fetchAll() as $sgdSubmissionRow) {
            $reportKey = (int) $sgdSubmissionRow['report_id'];
            $currentCertificateId = (int) ($certificateFilesByReport[$reportKey]['id'] ?? 0);
            if ($currentCertificateId > 0 && !isset($sgdSubmissionsByReport[$reportKey])
                && (int) ($sgdSubmissionRow['certificate_file_id'] ?? 0) === $currentCertificateId) {
                $sgdSubmissionsByReport[$reportKey] = $sgdSubmissionRow;
            }
        }
    }
}
$manualDocumentFilesByReport = [];
if (count($reports) > 0) {
    $manualDocumentStmt = $pdo->prepare("SELECT f.id, f.report_id, f.file_type, f.original_name, f.stored_path
                                         FROM monthly_report_files f
                                         INNER JOIN monthly_reports r ON r.id = f.report_id
                                         WHERE r.honorario_user_id = :uid
                                           AND f.file_type IN ('CONVENIO_FIRMADO', 'DECRETO')
                                         ORDER BY f.id DESC");
    $manualDocumentStmt->execute(['uid' => $dbUser['id']]);
    foreach ($manualDocumentStmt->fetchAll() as $manualDocumentRow) {
        $reportKey = (int) $manualDocumentRow['report_id'];
        $fileType = (string) $manualDocumentRow['file_type'];
        if (!isset($manualDocumentFilesByReport[$reportKey][$fileType])) {
            $manualDocumentFilesByReport[$reportKey][$fileType] = $manualDocumentRow;
        }
    }
}
$reportsById = [];
foreach ($reports as $reportRow) {
    $reportsById[(int) $reportRow['id']] = $reportRow;
}

$selectedReportCanEditActivities = false;
if ($selectedReportId > 0 && isset($reportsById[$selectedReportId])) {
    $selectedReportState = $reportsById[$selectedReportId];
    $selectedReportPdf = $pdfFilesByReport[$selectedReportId] ?? null;
    $selectedStatus = (string) ($selectedReportState['status'] ?? '');
    $selectedHasDirectorSignature = in_array($selectedStatus, ['APROBADO','APROBADO_PAGO'], true)
        || trim((string) ($selectedReportState['director_signed_at'] ?? '')) !== '';
    $selectedHasPendingSignature = $selectedReportPdf !== null
        && (int) ($selectedReportPdf['is_pending_signature'] ?? 0) === 1;
    $selectedHasEmployeeSignature = $selectedReportPdf !== null
        && (int) ($selectedReportPdf['is_signed'] ?? 0) === 1;

    $selectedReportCanEditActivities = $selectedStatus === 'RECHAZADO'
        || (
            !$selectedHasDirectorSignature
            && !$selectedHasPendingSignature
            && !$selectedHasEmployeeSignature
            && !in_array($selectedStatus, ['ENVIADO','SGD_PENDIENTE','ENVIADO_SGD'], true)
        );
}
if (in_array((string)($reportsById[$selectedReportId]['status'] ?? ''), ['SGD_PENDIENTE','ENVIADO_SGD'], true)) {
    $selectedReportId = 0;
}

$activityRows = [];
if (count($reports) > 0) {
    $reportIds = array_map(static fn (array $row): int => (int) $row['id'], $reports);
    $inReportIds = implode(',', array_fill(0, count($reportIds), '?'));
    $activityStmt = $pdo->prepare('SELECT report_id, function_title, activity_description, sort_order FROM monthly_report_activities WHERE report_id IN (' . $inReportIds . ') ORDER BY report_id ASC, sort_order ASC, id ASC');
    $activityStmt->execute($reportIds);
    foreach ($activityStmt->fetchAll() as $activityRow) {
        $reportKey = (int) $activityRow['report_id'];
        if (!isset($activityRows[$reportKey])) {
            $activityRows[$reportKey] = [];
        }
        $activityRows[$reportKey][] = [
            'function_title' => (string) ($activityRow['function_title'] ?? ''),
            'activity_description' => (string) $activityRow['activity_description'],
        ];
    }
}

$agreementMap = [];
foreach ($agreements as $a) {
    $agreementMap[(int) $a['id']] = (string) $a['agreement_number'];
}

$agreementById = [];
foreach ($agreements as $a) {
    $agreementById[(int) $a['id']] = $a;
}

$agreementFunctionsMap = [];
$agreementFunctionsStmt = $pdo->prepare('SELECT agreement_id, id, function_text FROM agreement_functions WHERE agreement_id IN (SELECT id FROM agreements WHERE honorario_user_id = :uid) ORDER BY agreement_id, sort_order, id');
$agreementFunctionsStmt->execute(['uid' => $dbUser['id']]);
foreach ($agreementFunctionsStmt->fetchAll() as $fnRow) {
    $aid = (int) $fnRow['agreement_id'];
    if (!isset($agreementFunctionsMap[$aid])) {
        $agreementFunctionsMap[$aid] = [];
    }
    $agreementFunctionsMap[$aid][] = [
        'id' => (int) $fnRow['id'],
        'text' => (string) $fnRow['function_text'],
    ];
}

$monthNames = ['', 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio',
               'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];

function statusBadge(string $s): string
{
    $map = [
        'BORRADOR'  => ['bg' => '#f1f5f9', 'color' => '#475569', 'label' => 'Borrador'],
        'ENVIADO'   => ['bg' => '#eff6ff', 'color' => '#1d4ed8', 'label' => 'Enviado'],
        'SGD_PENDIENTE' => ['bg' => '#fffbeb', 'color' => '#b45309', 'label' => 'Envío pendiente al SGD'],
        'ENVIADO_SGD' => ['bg' => '#eff6ff', 'color' => '#1d4ed8', 'label' => 'Enviado al SGD'],
        'OBSERVADO' => ['bg' => '#fffbeb', 'color' => '#b45309', 'label' => 'Observado'],
        'APROBADO'  => ['bg' => '#f0fdf4', 'color' => '#15803d', 'label' => 'Finalizado'],
        'APROBADO_PAGO' => ['bg' => '#dcfce7', 'color' => '#166534', 'label' => 'Aprobado para pago'],
        'RECHAZADO' => ['bg' => '#fef2f2', 'color' => '#b91c1c', 'label' => 'Rechazado'],
    ];
    $d = $map[$s] ?? ['bg' => '#f1f5f9', 'color' => '#475569', 'label' => htmlspecialchars($s, ENT_QUOTES, 'UTF-8')];
    return '<span style="background:' . $d['bg'] . ';color:' . $d['color'] . ';padding:3px 10px;border-radius:20px;font-size:.8rem;font-weight:600;white-space:nowrap;">' . $d['label'] . '</span>';
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Informes | Honorarios</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; }

        :root {
            --primary: #0b7285;
            --primary-hover: #086374;
            --primary-light: #e8f5f8;
            --surface: #ffffff;
            --bg: #f0f4f8;
            --border: #dde6ef;
            --text: #1e3a5f;
            --text-muted: #607d97;
            --radius: 14px;
            --radius-sm: 9px;
            --shadow: 0 1px 4px rgba(11,60,100,.06), 0 6px 20px rgba(11,60,100,.08);
        }

        body {
            font-family: "Segoe UI", system-ui, sans-serif;
            background: var(--bg);
            margin: 0;
            color: var(--text);
            min-height: 100vh;
        }

        .shell {
            min-height: 100vh;
            display: flex;
            align-items: flex-start;
        }

        .sidebar {
            width: 280px;
            min-height: 100vh;
            position: sticky;
            top: 0;
            align-self: flex-start;
            padding: 22px 18px;
            border-right: 1px solid var(--border);
            background: rgba(255,255,255,.84);
            backdrop-filter: blur(10px);
            overflow-y: auto;
        }

        .sidebar-brand {
            margin: 0 0 4px;
            font-size: 1.03rem;
            font-weight: 800;
            color: var(--primary-hover);
        }

        .sidebar-subtitle {
            margin: 0 0 16px;
            color: var(--text-muted);
            font-size: .92rem;
        }

        .sidebar-menu {
            display: grid;
            gap: 8px;
        }

        .sidebar-link {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            padding: 11px 12px;
            border-radius: 12px;
            border: 1px solid var(--border);
            background: #fff;
            color: var(--text);
            text-decoration: none;
            font-weight: 700;
            font-size: .92rem;
        }

        .sidebar-link.active {
            background: linear-gradient(120deg, #ecf8fa, #f8fbff);
            border-color: #cfe5ef;
            color: var(--primary-hover);
        }

        .sidebar-tag {
            flex-shrink: 0;
            font-size: .74rem;
            font-weight: 800;
            color: var(--text-muted);
            border: 1px solid var(--border);
            border-radius: 999px;
            padding: 2px 8px;
            white-space: nowrap;
        }

        .content-shell {
            flex: 1;
            min-width: 0;
        }

        /* ── Topbar ── */
        .topbar {
            background: var(--surface);
            border-bottom: 1px solid var(--border);
            padding: 0 24px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            height: 60px;
            position: sticky;
            top: 0;
            z-index: 100;
        }
        .topbar-brand {
            font-weight: 700;
            font-size: 1rem;
            color: var(--primary);
            display: flex;
            align-items: center;
            gap: 8px;
            text-decoration: none;
        }
        .topbar-brand svg { flex-shrink: 0; }
        .topbar-nav { display: flex; gap: 8px; align-items: center; }

        /* ── Buttons ── */
        .btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: var(--primary);
            color: #fff;
            text-decoration: none;
            padding: 9px 18px;
            border-radius: var(--radius-sm);
            border: none;
            cursor: pointer;
            font-weight: 600;
            font-size: .9rem;
            transition: background .15s, transform .1s;
            white-space: nowrap;
        }
        .btn:hover { background: var(--primary-hover); }
        .btn:active { transform: scale(.97); }
        .btn-ghost {
            background: transparent;
            color: var(--primary);
            border: 1.5px solid var(--border);
        }
        .btn-ghost:hover { background: var(--primary-light); }
        .btn-sm { padding: 6px 12px; font-size: .82rem; }
        .btn-muted { background: #e2eaf2; color: #607d97; cursor: default; }
        .btn-muted:hover { background: #e2eaf2; }

        /* ── Page layout ── */
        .page { max-width: 1100px; margin: 28px auto; padding: 0 20px 48px; }

        .page-header {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 16px;
            flex-wrap: wrap;
            margin-bottom: 24px;
        }
        .page-header-actions {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .page-title { margin: 0; font-size: 1.55rem; font-weight: 700; color: var(--text); }
        .page-subtitle { margin: 4px 0 0; color: var(--text-muted); font-size: .9rem; }

        /* ── Alerts ── */
        .alert {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            padding: 14px 18px;
            border-radius: var(--radius-sm);
            margin-bottom: 20px;
            font-size: .92rem;
            font-weight: 500;
        }
        .alert-ok { background: #f0fdf4; color: #166534; border: 1px solid #bbf7d0; }
        .alert-err { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; }

        /* ── Cards ── */
        .card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            box-shadow: var(--shadow);
            margin-bottom: 24px;
            overflow: hidden;
        }
        .create-report-card {
            display: none;
        }
        .create-report-card.is-visible {
            display: block;
        }
        .card-header {
            padding: 18px 24px 14px;
            border-bottom: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }
        .card-header h2 {
            margin: 0;
            font-size: 1.05rem;
            font-weight: 700;
            color: var(--text);
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .card-header h2 .step {
            width: 26px; height: 26px;
            background: var(--primary);
            color: #fff;
            border-radius: 50%;
            font-size: .78rem;
            font-weight: 700;
            display: grid;
            place-items: center;
            flex-shrink: 0;
        }
        .card-body { padding: 22px 24px; }
        .report-activity-card {
            border-top: 3px solid var(--primary);
        }
        .modal-bg {
            position: fixed;
            inset: 0;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 18px;
            background: rgba(10, 26, 43, .52);
            z-index: 220;
        }
        .modal-box.pdf-preview-box {
            width: min(1440px, 100%);
            height: 100%;
            max-height: none;
            display: flex;
            flex-direction: column;
        }
        .pdf-preview-frame {
            width: 100%;
            flex: 1;
            min-height: 0;
            min-width: 0;
            border: 0;
            background: #eef2f6;
        }
        .pdf-preview-body {
            display: flex;
            flex: 1;
            min-height: 0;
            overflow: hidden;
        }
        .pdf-document-nav {
            flex: 0 0 min(25%, 215px);
            min-width: 0;
            padding: 12px;
            overflow: auto;
            border-right: 1px solid var(--border);
            background: #f6fafc;
        }
        .pdf-document-nav[hidden] { display: none; }
        .pdf-document-nav-list { display: grid; gap: 6px; margin: 8px 0 12px; }
        .pdf-document-nav-list button { width: 100%; min-width: 0; white-space: normal; text-align: left; overflow-wrap: anywhere; }
        .pdf-document-nav-list button[aria-current="true"] { background: #e2f2f5; border-color: #087286; color: #075665; }
        .pdf-document-nav-controls { display: flex; justify-content: center; gap: 6px; }
        .report-label-with-help { display:flex; align-items:center; gap:6px; }
        .report-field-help { position:relative; display:inline-flex; }
        .report-field-help button { border:1px solid #b9d6e3; border-radius:50%; background:#edf7fa; color:#07586a; width:21px; height:21px; font-weight:750; cursor:help; }
        .report-field-help [role="tooltip"] { display:none; position:absolute; left:0; top:100%; z-index:10; width:min(260px,58vw); padding:10px 12px; border-radius:8px; background:#17324a; color:white; font-size:.82rem; }
        .report-field-help:hover [role="tooltip"], .report-field-help:focus-within [role="tooltip"] { display:block; }
        .pdf-document-downloads { display: grid; gap: 6px; margin-top: 16px; }
        .pdf-document-downloads:has(#downloadAllDocuments[hidden]) { display: none; }
        #downloadAllDocuments[hidden], #downloadAllDocumentsPdf[hidden] { display: none; }
        @media (max-width: 640px) {
            #pdfPreviewModal { padding: 6px; }
            .pdf-preview-body:has(.pdf-document-nav:not([hidden])) { flex-direction: column; }
            .pdf-document-nav { flex: 0 0 auto; max-height: 34%; border-right: 0; border-bottom: 1px solid var(--border); }
            .pdf-document-nav-list { display: flex; overflow-x: auto; }
            .pdf-document-nav-list button { flex: 0 0 auto; width: auto; max-width: 165px; }
        }
        .pdf-preview-footer {
            display: none;
            justify-content: flex-end;
            padding: 14px 18px;
            border-top: 1px solid var(--border);
            background: #fff;
        }
        .pdf-preview-footer.is-visible {
            display: flex;
        }
        .modal-box {
            width: min(760px, 100%);
            background: #fff;
            border-radius: 18px;
            border: 1px solid var(--border);
            box-shadow: 0 24px 60px rgba(6, 22, 38, .26);
            overflow: hidden;
        }
        .modal-head {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 12px;
            padding: 18px 20px 12px;
            border-bottom: 1px solid var(--border);
        }
        .modal-head h3 {
            margin: 0;
            font-size: 1.02rem;
            font-weight: 800;
            color: var(--text);
        }
        .modal-head p {
            margin: 6px 0 0;
            color: var(--text-muted);
            font-size: .9rem;
            line-height: 1.4;
        }
        .modal-close {
            border: 1px solid var(--border);
            background: #fff;
            color: var(--text-muted);
            width: 36px;
            height: 36px;
            border-radius: 50%;
            cursor: pointer;
            flex: 0 0 auto;
        }
        .modal-body {
            padding: 18px 20px 20px;
        }
        .choice-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px;
            margin-top: 4px;
        }
        .choice-card {
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 16px;
            background: #fff;
            text-align: left;
            cursor: pointer;
            transition: transform .12s ease, border-color .12s ease, box-shadow .12s ease;
            width: 100%;
        }
        .choice-card:hover {
            transform: translateY(-1px);
            border-color: #b8d8e4;
            box-shadow: 0 8px 22px rgba(11,60,100,.08);
        }
        .choice-card h4 {
            margin: 0 0 6px;
            font-size: 1rem;
            color: var(--text);
        }
        .choice-card p {
            margin: 0;
            color: var(--text-muted);
            font-size: .86rem;
            line-height: 1.35;
        }
        .choice-emoji {
            width: 34px;
            height: 34px;
            border-radius: 50%;
            display: inline-grid;
            place-items: center;
            background: var(--primary-light);
            color: var(--primary-hover);
            font-weight: 800;
            margin-bottom: 10px;
        }
        .modal-step[hidden] { display: none; }
        .agreement-choice-list {
            display: grid;
            gap: 10px;
            max-height: min(420px, 55vh);
            overflow-y: auto;
            padding: 2px;
        }
        .agreement-choice {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            width: 100%;
            padding: 14px 16px;
            border: 1px solid var(--border);
            border-radius: 14px;
            background: #fff;
            color: var(--text);
            text-align: left;
            cursor: pointer;
            transition: border-color .12s ease, box-shadow .12s ease, transform .12s ease;
        }
        .agreement-choice:disabled { cursor:not-allowed; background:#f5f8fa; }
        .agreement-choice:hover:not(:disabled),
        .agreement-choice:focus-visible {
            transform: translateY(-1px);
            border-color: #8fc4d3;
            box-shadow: 0 8px 22px rgba(11, 60, 100, .08);
            outline: none;
        }
        .agreement-choice strong,
        .agreement-choice small { display: block; }
        .agreement-choice small {
            margin-top: 4px;
            color: var(--text-muted);
        }
        .agreement-choice-action {
            flex: 0 0 auto;
            color: var(--primary);
            font-weight: 800;
        }
        .modal-step-actions {
            display: flex;
            justify-content: flex-start;
            margin-top: 16px;
        }
        .empty-agreements {
            padding: 22px;
            border: 1px dashed var(--border);
            border-radius: 14px;
            background: #f8fafc;
            color: var(--text-muted);
            text-align: center;
        }
        .report-wizard-progress {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 8px;
            margin-bottom: 24px;
        }
        .report-wizard-step {
            position: relative;
            display: flex;
            align-items: center;
            gap: 9px;
            min-height: 58px;
            padding: 10px 12px;
            border: 1px solid var(--border);
            border-radius: 12px;
            background: #f8fafc;
            color: var(--text-muted);
            text-decoration: none;
        }
        .report-wizard-step.is-complete {
            border-color: #b9dec9;
            background: #f0fdf4;
            color: #166534;
        }
        .report-wizard-step.is-active {
            border-color: #086374;
            background: #086374;
            color: #fff;
            box-shadow: 0 4px 12px rgba(8, 99, 116, .2);
        }
        .report-wizard-step.is-active .report-wizard-label small { color: #e3f4f7; }
        .report-wizard-step:focus-visible { outline: 2px solid #086374; outline-offset: 3px; }
        .wizard-summary.wizard-summary-context {
            gap: 0;
            padding: 4px 6px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: #f8fafc;
        }
        .wizard-summary-context .wizard-summary-item {
            padding: 8px 10px;
            border: 0;
            background: transparent;
        }
        .report-wizard-number {
            display: grid;
            place-items: center;
            flex: 0 0 auto;
            width: 28px;
            height: 28px;
            border-radius: 50%;
            background: #dbe5ec;
            color: #40576a;
            font-size: .78rem;
            font-weight: 800;
        }
        .is-complete .report-wizard-number {
            background: #15803d;
            color: #fff;
        }
        .report-wizard-step.is-active .report-wizard-number {
            background: #fff;
            color: #086374;
        }
        .report-wizard-label strong,
        .report-wizard-label small { display: block; }
        .report-wizard-label strong {
            font-size: .82rem;
            line-height: 1.2;
        }
        .report-wizard-label small {
            margin-top: 3px;
            font-size: .7rem;
            line-height: 1.2;
            color: inherit;
            opacity: .82;
        }
        .wizard-summary {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 10px;
            margin-bottom: 20px;
        }
        .wizard-summary-item {
            padding: 12px 14px;
            border: 1px solid var(--border);
            border-radius: 12px;
            background: #f8fafc;
        }
        .wizard-summary-item span,
        .wizard-summary-item strong { display: block; }
        .wizard-summary-item span {
            margin-bottom: 4px;
            color: var(--text-muted);
            font-size: .72rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: .04em;
        }
        .wizard-summary-item strong {
            color: var(--text);
            font-size: .88rem;
            line-height: 1.35;
            overflow-wrap: anywhere;
        }
        .wizard-review-grid {
            display: grid;
            grid-template-columns: minmax(0, 1.2fr) minmax(280px, .8fr);
            gap: 18px;
        }
        .wizard-review-panel {
            padding: 18px;
            border: 1px solid var(--border);
            border-radius: 14px;
            background: #fff;
        }
        .wizard-review-panel h3 { margin: 0 0 12px; font-size: 1rem; }
        .wizard-check-list { display: grid; gap: 9px; margin: 0; padding: 0; list-style: none; }
        .wizard-check-list li {
            display: flex;
            align-items: flex-start;
            gap: 9px;
            color: var(--text);
            font-size: .88rem;
        }
        .wizard-check-icon {
            display: grid;
            place-items: center;
            flex: 0 0 auto;
            width: 21px;
            height: 21px;
            border-radius: 50%;
            background: #dcfce7;
            color: #166534;
            font-size: .72rem;
            font-weight: 900;
        }
        .wizard-check-icon.is-missing { background: #fee2e2; color: #b42318; }
        .wizard-sign-panel {
            max-width: 680px;
            margin: 0 auto;
            padding: 26px;
            border: 1px solid #b8d8e4;
            border-radius: 16px;
            background: linear-gradient(145deg, #f7fcfd, #eef8fb);
            text-align: center;
        }
        .wizard-sign-panel h3 { margin: 0 0 8px; color: var(--text); }
        .wizard-sign-panel p { margin: 0 0 18px; color: var(--text-muted); line-height: 1.5; }
        .manual-create-boleta-field { display: none; }
        @media (max-width: 900px) {
            .report-wizard-progress { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .wizard-summary { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .wizard-review-grid { grid-template-columns: 1fr; }
        }
        @media (max-width: 560px) {
            .report-wizard-progress,
            .wizard-summary { grid-template-columns: 1fr; }
            .report-wizard-label small { display: none; }
            .report-wizard-step { min-height: 48px; }
        }

        /* ── Form ── */
        .field-group {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 14px;
            margin-bottom: 18px;
        }
        .field-group-2 { grid-template-columns: repeat(2, 1fr); }
        .field-group-3 { grid-template-columns: repeat(3, 1fr); }
        .field-group-4 { grid-template-columns: repeat(4, 1fr); }
        .col-span-2 { grid-column: span 2; }
        .col-span-3 { grid-column: span 3; }

        .field { display: flex; flex-direction: column; gap: 5px; }
        .field label {
            font-size: .78rem;
            font-weight: 600;
            color: var(--text-muted);
            text-transform: uppercase;
            letter-spacing: .04em;
        }
        .field input,
        .field select,
        .field textarea {
            width: 100%;
            padding: 9px 12px;
            border: 1.5px solid var(--border);
            border-radius: var(--radius-sm);
            font-size: .92rem;
            color: var(--text);
            background: #fff;
            transition: border-color .15s, box-shadow .15s;
            outline: none;
            font-family: inherit;
        }
        .field input:focus,
        .field select:focus,
        .field textarea:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(11,114,133,.12);
        }
        .field textarea { min-height: 90px; resize: vertical; }
        .field select { cursor: pointer; }

        /* ── Source type toggle ── */
        .source-toggle {
            display: flex;
            gap: 0;
            border: 1.5px solid var(--border);
            border-radius: var(--radius-sm);
            overflow: hidden;
            background: #f8fafc;
        }
        .source-toggle label {
            flex: 1;
            text-align: center;
            padding: 9px 10px;
            font-size: .85rem;
            font-weight: 600;
            cursor: pointer;
            transition: background .15s, color .15s;
            color: var(--text-muted);
            user-select: none;
        }
        .source-toggle input[type="radio"] { display: none; }
        .source-toggle input[type="radio"]:checked + label {
            background: var(--primary);
            color: #fff;
        }

        /* ── Section separator ── */
        .form-section-title {
            font-size: .75rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: .07em;
            color: var(--text-muted);
            margin: 4px 0 14px;
            padding-bottom: 8px;
            border-bottom: 1px solid var(--border);
        }

        /* ── Form footer ── */
        .form-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            margin-top: 8px;
            flex-wrap: wrap;
        }
        .form-footer-note {
            font-size: .83rem;
            color: var(--text-muted);
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .activity-field-stack {
            display: grid;
            gap: 12px;
        }

        .activity-textarea {
            min-height: 120px;
        }

        .manual-row-header {
            display: flex;
            align-items: flex-end;
            gap: 10px;
        }

        .manual-row-header .field {
            flex: 1;
        }

        .manual-row-remove {
            flex: 0 0 auto;
            width: 34px;
            height: 34px;
            border: 1px solid #f3c2c2;
            border-radius: 999px;
            background: #fff1f1;
            color: #b42318;
            font-size: 1rem;
            font-weight: 800;
            line-height: 1;
            cursor: pointer;
        }

        .manual-row-remove:hover {
            background: #ffe2e2;
            border-color: #e59a9a;
        }

        .source-panel {
            display: none;
            margin-top: 12px;
            gap: 10px;
        }

        .source-panel.is-visible {
            display: grid;
        }
        .manual-profile-option {
            grid-column: 1 / -1;
            justify-self: start;
            width: min(620px, 100%);
            margin-top: 8px;
            padding: 14px 16px;
            border: 1px solid #b8d8e4;
            border-left: 4px solid var(--primary);
            border-radius: 12px;
            background: var(--primary-light);
        }
        .manual-profile-option label {
            display: flex;
            align-items: center;
            justify-content: flex-start;
            gap: 10px;
            width: fit-content;
            color: var(--text);
            font-size: .94rem;
            font-weight: 800;
            text-transform: none;
            letter-spacing: 0;
            cursor: pointer;
        }
        .manual-profile-option input[type="checkbox"] {
            flex: 0 0 auto;
            width: 19px;
            height: 19px;
            margin: 0;
            accent-color: var(--primary);
            cursor: pointer;
        }
        .manual-profile-option .form-footer-note {
            margin: 7px 0 0 29px;
            display: block;
            line-height: 1.4;
        }

        /* ── Table ── */
        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: .9rem; }
        thead tr { background: #f8fafc; }
        th {
            padding: 11px 16px;
            text-align: left;
            font-size: .75rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: .05em;
            color: var(--text-muted);
            border-bottom: 1px solid var(--border);
            white-space: nowrap;
        }
        td {
            padding: 13px 16px;
            border-bottom: 1px solid #f0f4f8;
            color: var(--text);
            vertical-align: middle;
        }
        tbody tr:last-child td { border-bottom: none; }
        tbody tr:hover td { background: #f8fafc; }
        .td-period { font-weight: 600; white-space: nowrap; }
        .td-origin {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: .78rem;
            font-weight: 600;
            padding: 3px 9px;
            border-radius: 20px;
        }
        .origin-convenio { background: #eff6ff; color: #1d4ed8; }
        .origin-manual   { background: #f5f3ff; color: #6d28d9; }
        .td-empty {
            text-align: center;
            padding: 36px;
            color: var(--text-muted);
            font-size: .92rem;
        }
        .options-note {
            margin: 14px 0 18px;
            padding: 14px;
            border: 1px solid var(--border);
            border-radius: var(--radius-sm);
            background: #f8fafc;
            display: grid;
            gap: 8px;
        }
        .options-note p {
            margin: 0;
            font-size: .86rem;
            color: #334e68;
            line-height: 1.35;
        }
        .actions-cell {
            min-width: 360px;
        }
        .action-stack {
            display: grid;
            gap: 8px;
        }
        .report-action-buttons {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
        }
        .report-action-buttons form { margin: 0; }
        .annex-drop { border: 1px dashed var(--border); border-radius: 10px; padding: 14px; background: #f6fafc; }
        .annex-drop.is-dragging { border-color: #087286; background: #e8f6f8; }
        .annex-drop [hidden], .annex-files [hidden], #activityPaymentPeriod [hidden] { display: none !important; }
        .annex-drop button { align-self: flex-start; }
        #annexErrors { color: #a32523; white-space: pre-line; }
        #annexErrors:empty, .annex-files:empty { display: none; }
        .annex-files { list-style: none; margin: 10px 0; padding: 0; display: grid; gap: 8px; }
        .annex-file { display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; border: 1px solid var(--border); padding: 8px 10px; border-radius: 8px; }
        .annex-details { display: grid; gap: 3px; min-width: 0; overflow-wrap: anywhere; }
        .annex-buttons { display: flex; gap: 8px; flex-wrap: wrap; }
        .review-document-list { display: grid; gap: 8px; width: min(100%, 520px); padding-left: 1.75rem; margin: 12px 0; }
        .review-document-icon { width: 20px; height: 20px; color: #087286; flex: 0 0 20px; }
        .review-document-label { display: flex; align-items: center; gap: 8px; }
        .action-box {
            border: 1px solid var(--border);
            border-radius: var(--radius-sm);
            padding: 10px;
            background: #ffffff;
        }
        .action-box h4 {
            margin: 0 0 6px;
            font-size: .82rem;
            color: #334e68;
        }
        .action-box p {
            margin: 0 0 8px;
            font-size: .78rem;
            color: #627d98;
            line-height: 1.35;
        }
        .functions-list {
            display: grid;
            gap: 6px;
            margin-bottom: 8px;
            max-height: 140px;
            overflow: auto;
            padding-right: 4px;
        }
        .fn-check {
            display: flex;
            align-items: flex-start;
            gap: 6px;
            font-size: .78rem;
            color: #334e68;
        }
        .fn-check input {
            margin-top: 2px;
        }
        .upload-inline {
            display: flex;
            gap: 6px;
            align-items: center;
            flex-wrap: wrap;
        }
        .upload-inline input[type="file"] {
            max-width: 220px;
            font-size: .76rem;
        }

        .uploaded-pdf-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            flex-wrap: wrap;
        }
        .uploaded-pdf-info {
            display: flex;
            align-items: center;
            gap: 8px;
            min-width: 0;
            color: #334e68;
            font-size: .82rem;
            font-weight: 600;
        }
        .uploaded-pdf-name {
            max-width: 230px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .uploaded-pdf-actions {
            display: flex;
            align-items: center;
            gap: 6px;
            flex-wrap: wrap;
        }
        .btn-delete-pdf {
            border-color: #f3c2c2;
            background: #fff1f1;
            color: #b42318;
        }
        .btn-delete-pdf:hover { background: #ffe2e2; }
        /* ── Responsive ── */
        @media (max-width: 860px) {
            .shell { display: block; }
            .sidebar {
                width: 100%;
                min-height: auto;
                position: relative;
                border-right: 0;
                border-bottom: 1px solid var(--border);
            }
            .field-group, .field-group-3, .field-group-4 { grid-template-columns: 1fr 1fr; }
            .col-span-2, .col-span-3 { grid-column: span 2; }
        }
        @media (max-width: 540px) {
            .field-group, .field-group-2, .field-group-3, .field-group-4 { grid-template-columns: 1fr; }
            .col-span-2, .col-span-3 { grid-column: span 1; }
            .topbar-nav .btn-ghost { display: none; }
        }
    </style>
    <style><?php require __DIR__ . '/assets/honorario-navigation.css'; ?></style>
    <link rel="stylesheet" href="assets/honorario-pdf-picker.css">
    <script defer src="assets/honorario-pdf-picker.js"></script>
</head>
<body>
    <?php require __DIR__ . '/src/honorario_topbar.php'; ?>
    <div class="shell honorario-layout">
        <?php $honorarioActivePage = 'informe_mensual.php'; require __DIR__ . '/src/honorario_navigation.php'; ?>

        <div class="content-shell">

            <main class="page">

                <div class="page-header">
                    <div>
                        <h1 class="page-title">Informes</h1>
                        <p class="page-subtitle">Registra y gestiona tus informes de actividades mensuales</p>
                    </div>
                    <div class="page-header-actions">
                        <button class="btn" type="button" id="openCreateChoiceBtn" aria-controls="createChoiceModal" aria-haspopup="dialog" aria-expanded="false">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14m-7-7l7 7 7-7"/></svg>
                            Crear informe
                        </button>
                    </div>
                </div>

                <?php if ($success !== ''): ?>
                <div class="alert alert-ok">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                    <?php echo htmlspecialchars($success, ENT_QUOTES, 'UTF-8'); ?>
                </div>
                <?php endif; ?>
                <?php if ($error !== ''): ?>
                <div class="alert alert-err">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    <?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?>
                </div>
                <?php endif; ?>

        <!-- Formulario -->
        <div class="card create-report-card<?php echo $showCreateForm ? ' is-visible' : ''; ?>" id="createReportCard"<?php echo $showCreateForm ? ' style="display:block;"' : ''; ?> data-selected-source="<?php echo htmlspecialchars($selectedCreateSource, ENT_QUOTES, 'UTF-8'); ?>">
            <div class="card-header">
                <h2><span class="step">1</span> Crear nuevo informe</h2>
                <span class="create-source-pill" id="createSourcePill">Modalidad: <?php echo $selectedCreateSource === 'MANUAL' ? 'Manual con PDF' : 'Convenio almacenado'; ?></span>
            </div>
            <div class="card-body">
                <div class="report-wizard-progress" id="createWizardProgress">
                    <div class="report-wizard-step is-active">
                        <span class="report-wizard-number">1</span>
                        <span class="report-wizard-label"><strong>Datos del informe</strong><small>Periodo y convenio</small></span>
                    </div>
                    <div class="report-wizard-step">
                        <span class="report-wizard-number">2</span>
                        <span class="report-wizard-label"><strong id="createWizardStepTwoTitle">Actividades y boleta</strong><small id="createWizardStepTwoSubtitle">Funciones y respaldo</small></span>
                    </div>
                    <div class="report-wizard-step">
                        <span class="report-wizard-number">3</span>
                        <span class="report-wizard-label"><strong>Revisión</strong><small>Validación y vista previa</small></span>
                    </div>
                    <div class="report-wizard-step">
                        <span class="report-wizard-number">4</span>
                        <span class="report-wizard-label"><strong id="createWizardStepFourTitle"><?php echo $reportSgdEnabled ? 'Firmar y enviar' : 'Imprimir'; ?></strong><small id="createWizardStepFourSubtitle"><?php echo $reportSgdEnabled ? 'Envío al director' : 'Informe y certificado'; ?></small></span>
                    </div>
                </div>
                <form method="post" enctype="multipart/form-data" id="reportForm">
                    <input type="hidden" name="action" value="create_report">

                    <p class="form-section-title">Datos del periodo y prestador</p>
                    <div class="field-group field-group-4">
                        <div class="field">
                            <div class="report-label-with-help"><label for="createReportMonth">Mes</label>
                            <span class="report-field-help"><button type="button" aria-label="Ayuda sobre el período" aria-describedby="report-period-help">?</button><span id="report-period-help" role="tooltip">Sugerimos el mes siguiente al último informe si está dentro de la vigencia. Si no, sugerimos el primer mes sin informe. Puedes ajustar el mes y el año dentro de la vigencia, aunque el convenio ya haya vencido.</span></span>
                            </div><select id="createReportMonth" name="report_month" aria-describedby="report-period-help" required>
                                <?php for ($m = 1; $m <= 12; $m++): ?>
                                    <option value="<?php echo $m; ?>" <?php echo $m === (int) $createReportValue('report_month', date('n')) ? 'selected' : ''; ?>>
                                        <?php echo $monthNames[$m]; ?>
                                    </option>
                                <?php endfor; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label>Año</label>
                            <input type="number" min="2020" max="2100" name="report_year" required value="<?php echo $createReportValue('report_year', date('Y')); ?>">
                        </div>
                        <div class="field">
                            <label>Nombre del prestador</label>
                            <input name="provider_name" readonly value="<?=htmlspecialchars((string) $dbUser['full_name'], ENT_QUOTES, 'UTF-8')?>">
                        </div>
                        <div class="field">
                            <label>Profesión / Oficio / Experiencia</label>
                            <input name="profession_experience" readonly value="<?=htmlspecialchars((string) ($dbUser['profession_experience'] ?? ''), ENT_QUOTES, 'UTF-8')?>">
                        </div>
                        <div class="field">
                            <label>Dirección o unidad de supervisión</label>
                            <input name="supervision_unit" id="supervisionInput" required readonly value="<?php echo htmlspecialchars($configuredDirectionName !== '' ? $configuredDirectionName : 'Sin dirección asignada', ENT_QUOTES, 'UTF-8'); ?>"><small>Dirección asignada por el administrador.</small>
                        </div>
                    </div>

                    <p class="form-section-title">Origen del informe</p>
                    <div class="field-group field-group-4">
                        <div class="field" style="display:none">
                            <div class="source-toggle">
                                <input type="radio" name="source_type" id="srcConvenio" value="CONVENIO" <?php echo $selectedCreateSource === 'CONVENIO' ? 'checked' : ''; ?>>
                                <label for="srcConvenio">Convenio</label>
                                <input type="radio" name="source_type" id="srcManual" value="MANUAL" <?php echo $selectedCreateSource === 'MANUAL' ? 'checked' : ''; ?>>
                                <label for="srcManual">Manual</label>
                            </div>
                        </div>
                        <div class="field" id="agreementSelectWrap">
                            <label>Convenio</label>
                            <input type="hidden" name="agreement_id" id="selectedAgreementId" value="<?=$createReportValue('agreement_id')?>">
                            <select id="agreementSelect" disabled aria-label="Convenio seleccionado">
                                <option value="">— Seleccionar —</option>
                                <?php foreach ($reportableAgreements as $a): ?>
                                    <?php if (empty($a['linked_decree_id'])) continue; ?>
                                    <option
                                        value="<?php echo (int) $a['id']; ?>"
                                        <?php echo (int) $a['id'] === (int) $createReportValue('agreement_id') ? 'selected' : ''; ?>
                                        data-program="<?php echo htmlspecialchars((string) $a['program_item'], ENT_QUOTES, 'UTF-8'); ?>"
                                        data-profession="<?php echo htmlspecialchars((string) ($a['profession_experience'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                        data-supervision="<?php echo htmlspecialchars((string) ($a['supervision_unit'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                        data-decree="<?php echo htmlspecialchars((string) ($a['decree_number'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                        data-start="<?php echo htmlspecialchars((string) $a['start_date'], ENT_QUOTES, 'UTF-8'); ?>"
                                        data-end="<?php echo htmlspecialchars((string) $a['end_date'], ENT_QUOTES, 'UTF-8'); ?>"
                                        data-installments="<?php echo htmlspecialchars((string) ($a['installments_total'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                        data-monthly-count="<?=reportAgreementMonthlyCount($a['start_date'], $a['end_date'])?>"
                                        data-next-installment="<?php echo htmlspecialchars((string) ($a['next_installment'] ?? 1), ENT_QUOTES, 'UTF-8'); ?>"
                                        data-suggested-period="<?=suggestAgreementReportPeriod($a['start_date'], $a['end_date'], $usedAgreementPeriods[(int) $a['id']] ?? [])?>"
                                    >
                                        <?php echo htmlspecialchars((string) $a['agreement_number'] . ' — ' . (string) $a['program_item'], ENT_QUOTES, 'UTF-8'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label>N° decreto aprobatorio</label>
                            <input name="decree_number_text" id="decreeInput" readonly>
                        </div>
                        <div class="field">
                            <div class="report-label-with-help"><label for="installmentInput">N.º de cuota</label>
                            <span class="report-field-help"><button type="button" aria-label="Ayuda sobre la cuota" aria-describedby="report-installment-help">?</button><span id="report-installment-help" role="tooltip">Sugerimos la cuota siguiente a la mayor registrada para este convenio. Por ejemplo, si la última fue la 5, sugerimos la 6. Puedes cambiarla por un número entero válido para tu convenio.</span></span>
                            </div><input type="number" min="1" step="1" inputmode="numeric" name="installment_number" id="installmentInput" aria-describedby="report-installment-help" placeholder="Ej.: 3" value="<?php echo $createReportValue('installment_number'); ?>">
                        </div>
                        <div class="field manual-create-boleta-field" style="display:none;">
                            <label>N° boleta</label>
                            <input name="boleta_number" id="boletaNumberInput" placeholder="Ej: BOL-2026-041">
                        </div>
                        <div class="field manual-create-boleta-field" style="display:none;">
                            <label>Fecha de boleta</label>
                            <input type="date" name="boleta_date" id="boletaDateInput">
                        </div>
                        <div class="field manual-create-boleta-field" style="display:none;">
                            <label>Total Honorarios (monto bruto)</label>
                            <input type="number" min="0" step="1" name="boleta_amount" id="boletaAmountInput" placeholder="Ej: 805125">
                            <small>Usa la fila «Total Honorarios», antes de descontar la retención.</small>
                        </div>
                    </div>

                    <div class="source-panel" id="manualPdfPanel" style="display:none;">
                            <div class="field">
                                <label>PDF del informe</label>
                                <input type="file" name="report_pdf_manual" id="reportPdfManual" accept="application/pdf">
                            </div>
                            <div class="field">
                                <label>PDF del convenio</label>
                                <input type="file" name="agreement_pdf_manual" id="agreementPdfManual" accept="application/pdf">
                            </div>
                            <div class="field">
                                <label>PDF del decreto</label>
                                <input type="file" name="decree_pdf_manual" id="decreePdfManual" accept="application/pdf">
                            </div>
                            <div class="field" style="display:none;">
                                <label>PDF de la boleta</label>
                                <input type="file" name="boleta_pdf_manual" id="boletaPdfManual" accept="application/pdf">
                            </div>
                            <div class="manual-profile-option">
                                <label>
                                    <input type="checkbox" name="save_profile_records" id="saveProfileRecords">
                                    Guardar convenio y decreto en mi perfil
                                </label>
                                <p class="form-footer-note">
                                    Si marcas esta opción, el convenio y decreto se almacenarán para reutilizarlos en futuros informes.
                                </p>
                            </div>
                            <div id="manualProfileFields" class="source-panel" style="margin-top:6px; display:none;">
                                <div class="field-group field-group-3">
                                    <div class="field">
                                        <label>N° convenio</label>
                                        <input name="agreement_number_manual" id="agreementNumberManual" placeholder="Ej: CONV-2026-014">
                                    </div>
                                    <div class="field">
                                        <label>Fecha convenio</label>
                                        <input type="date" name="agreement_date_manual" id="agreementDateManual">
                                    </div>
                                    <div class="field">
                                        <label>Total de cuotas</label>
                                        <input type="number" min="1" name="installments_total_manual" id="installmentsTotalManual" placeholder="Ej: 12">
                                    </div>
                                </div>
                                <div class="field-group field-group-2">
                                    <div class="field">
                                        <label>Fecha decreto</label>
                                        <input type="date" name="decree_date_manual" id="decreeDateManual">
                                    </div>
                                    <div class="field">
                                        <label>Referencia para guardar en perfil</label>
                                        <input value="Usa el N° de decreto indicado arriba" readonly>
                                    </div>
                                </div>
                            </div>
                        <p class="form-footer-note" style="margin:0;">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                                En la modalidad manual, puedes adjuntar el informe, convenio, decreto y boleta desde este mismo formulario.
                        </p>
                    </div>

                    <p class="form-section-title">Detalles del convenio</p>
                    <div class="field-group field-group-4">
                        <div class="field col-span-2">
                            <label>Programa, convenio y/o actividad</label>
                            <textarea name="program_activity_text" id="programInput" readonly></textarea>
                        </div>
                        <div class="field">
                            <label>Fecha Inicio</label>
                            <input type="date" name="agreement_start_date" id="startInput" readonly>
                        </div>
                        <div class="field">
                            <label>Fecha Fin</label>
                            <input type="date" name="agreement_end_date" id="endInput" readonly>
                        </div>
                    </div>

                    <div id="activityPaymentPeriod" hidden>
                        <p class="form-section-title">Período de actividades · Pago por cumplimiento</p>
                        <p id="activitySinglePayment" hidden>El certificado usará toda la vigencia del convenio porque contempla un solo pago.</p>
                        <div class="field-group field-group-4" id="activityPaymentInputs">
                            <div class="field">
                                <label for="activityFromMonth">Mes de inicio de las actividades</label>
                                <input type="month" id="activityFromMonth" name="activity_from_month" value="<?=$createReportValue('activity_from_month')?>" pattern="[0-9]{4}-(0[1-9]|1[0-2])" placeholder="AAAA-MM" title="Formato AAAA-MM, por ejemplo 2026-03" disabled>
                            </div>
                            <div class="field">
                                <label for="activityUntilMonth">Mes de término de las actividades</label>
                                <input type="month" id="activityUntilMonth" name="activity_until_month" value="<?=$createReportValue('activity_until_month')?>" pattern="[0-9]{4}-(0[1-9]|1[0-2])" placeholder="AAAA-MM" title="Formato AAAA-MM, por ejemplo 2026-05" disabled>
                            </div>
                        </div>
                    </div>
                    <?php if (!$reportSgdEnabled): ?>
                        <p class="form-section-title">Firma en papel</p>
                        <div class="field">
                            <label for="paperSignerProfile">Firmante del informe y del certificado de pago</label>
                            <select name="paper_signer_profile_id" id="paperSignerProfile" required>
                                <?php if (!$createPaperSigners): ?><option value="">No hay firmantes habilitados para tu unidad</option><?php endif; ?>
                                <?php foreach ($createPaperSigners as $person): ?>
                                    <option value="<?=(int) $person['id']?>" <?=((int) $createReportValue('paper_signer_profile_id') === (int) $person['id']) ? 'selected' : ''?>>
                                        <?=htmlspecialchars($person['full_name'], ENT_QUOTES, 'UTF-8')?> · <?=$person['assignment_type'] === 'PRINCIPAL' ? 'Titular' : 'Subrogante'?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <small><?=$createPaperSigners ? 'Selecciona a un subrogante habilitado si no firma el titular de tu unidad.' : 'Contacta a Administración para que habilite al titular o a un subrogante.'?></small>
                        </div>
                    <?php endif; ?>

                    <div class="form-footer">
                        <button class="btn btn-ghost" type="button" id="cancelCreateReportBtn">Cancelar</button>
                        <span class="form-footer-note" id="createReportNextStepNote">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                            El informe se guardará en estado Borrador. La carga de actividades queda para la próxima etapa.
                        </span>
                        <button class="btn" type="submit">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14m-7-7l7 7 7-7"/></svg>
                            <span id="createReportButtonText">Guardar y continuar</span>
                        </button>
                    </div>

                </form>
            </div>
        </div>

        <div class="modal-bg" id="createChoiceModal" aria-hidden="true">
            <div class="modal-box" role="dialog" aria-modal="true" aria-labelledby="createChoiceTitle">
                <div class="modal-head">
                    <div>
                        <h3 id="createChoiceTitle">¿Qué tipo de informe deseas crear?</h3>
                        <p>Elige si el informe se relaciona a un convenio almacenado o si cargarás un PDF ya preparado.</p>
                    </div>
                    <button class="modal-close" type="button" id="closeCreateChoiceModal" aria-label="Cerrar">×</button>
                </div>
                <div class="modal-body">
                    <div class="modal-step" id="createTypeStep">
                        <div class="choice-grid">
                            <button class="choice-card" type="button" data-open-agreement-step>
                                <span class="choice-emoji">C</span>
                                <h4>Relacionarlo a un convenio</h4>
                                <p>Selecciona un convenio vigente o vencido para autocompletar sus antecedentes.</p>
                            </button>
                            <button class="choice-card" type="button" data-create-source="MANUAL">
                                <span class="choice-emoji">P</span>
                                <h4>Cargar informe en PDF</h4>
                                <p>Ingresa los datos manualmente y adjunta el PDF del informe en el mismo formulario.</p>
                            </button>
                        </div>
                    </div>
                    <div class="modal-step" id="createAgreementStep" hidden>
                        <?php if ($reportableAgreements !== []): ?>
                            <div class="agreement-choice-list">
                                <?php foreach ($reportableAgreements as $agreement): ?>
                                    <?php
                                        $hasLinkedDecree = !empty($agreement['linked_decree_id']);
                                        $hasPendingPeriod = suggestAgreementReportPeriod($agreement['start_date'], $agreement['end_date'], $usedAgreementPeriods[(int) $agreement['id']] ?? []) > 0;
                                        $canSelectAgreement = $hasLinkedDecree && $hasPendingPeriod;
                                    ?>
                                    <button class="agreement-choice" type="button" <?php if ($canSelectAgreement): ?>data-select-agreement="<?=(int) $agreement['id']?>"<?php else: ?>disabled<?php endif; ?>>
                                        <span>
                                            <strong><?php echo htmlspecialchars((string) $agreement['agreement_number'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                            <small><?php echo htmlspecialchars((string) $agreement['program_item'], ENT_QUOTES, 'UTF-8'); ?></small>
                                            <small><?=$agreement['end_date'] < $today ? 'Vencido el' : 'Vigente hasta'?> <?=htmlspecialchars(date('d-m-Y', strtotime($agreement['end_date'])), ENT_QUOTES, 'UTF-8')?></small>
                                        </span>
                                        <span class="agreement-choice-action"><?=$canSelectAgreement ? 'Seleccionar' : ($hasLinkedDecree ? 'Sin meses pendientes' : 'Falta vincular decreto en Mis convenios')?></span>
                                    </button>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div class="empty-agreements">No tienes convenios disponibles. Podrás crear un informe cuando comience la vigencia de un convenio.</div>
                        <?php endif; ?>
                        <div class="modal-step-actions">
                            <button class="btn btn-ghost" type="button" id="cancelAgreementChoiceBtn">Cancelar</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="modal-bg" id="pdfPreviewModal" aria-hidden="true">
            <div class="modal-box pdf-preview-box" role="dialog" aria-modal="true" aria-labelledby="pdfPreviewTitle">
                <div class="modal-head">
                    <div>
                        <h3 id="pdfPreviewTitle">Informe</h3>
                        <p>Documento PDF cargado.</p>
                    </div>
                    <div class="report-action-buttons">
                        <a class="btn btn-ghost btn-sm" id="downloadPrintPackage" style="display:none">Descargar PDF</a>
                        <button class="modal-close" type="button" id="closePdfPreviewModal" aria-label="Cerrar vista previa">×</button>
                    </div>
                </div>
                <div class="pdf-preview-body">
                    <nav class="pdf-document-nav" id="pdfDocumentNav" aria-label="Documentos del informe" hidden>
                        <strong>Documentos</strong>
                        <div class="pdf-document-nav-list" id="pdfDocumentNavList"></div>
                        <div class="pdf-document-nav-controls">
                            <button class="btn btn-ghost btn-sm" type="button" id="pdfDocumentPrevious" aria-label="Documento anterior" title="Documento anterior">←</button>
                            <button class="btn btn-ghost btn-sm" type="button" id="pdfDocumentNext" aria-label="Documento siguiente" title="Documento siguiente">→</button>
                        </div>
                        <div class="pdf-document-downloads">
                            <button class="btn btn-sm" type="button" id="downloadAllDocuments" hidden>Descargar todo (ZIP)</button>
                            <button class="btn btn-ghost btn-sm" type="button" id="downloadAllDocumentsPdf" title="PDF unificado para consulta; usa el ZIP para verificar firmas digitales" hidden>Descargar todo (PDF)</button>
                            <small id="downloadAllDocumentsStatus" role="status"></small>
                        </div>
                    </nav>
                    <iframe class="pdf-preview-frame" id="pdfPreviewFrame" title="Vista previa del informe PDF"></iframe>
                </div>
                <div class="pdf-preview-footer" id="pdfPreviewFooter">
                    <form method="post" id="previewSignForm" data-signature-request-form>
                        <input type="hidden" name="action" value="send_signature_request">
                        <input type="hidden" name="report_id" id="previewSignReportId" value="">
                        <input type="hidden" name="file_id" value="0">
                        <input type="hidden" name="prepare_convenio_pdf" value="1">
                        <button class="btn" type="submit">Firmar</button>
                    </form>
                </div>
            </div>
        </div>
        <?php if (
            $selectedReportId > 0
            && isset($reportsById[$selectedReportId])
            && $selectedReportCanEditActivities
        ): ?>
        <?php
            $selectedReport = $reportsById[$selectedReportId];
            $certificateSubstitutes = !$reportSgdEnabled && $wizardStep >= 3 && empty($selectedReport['paper_signer_profile_id'])
                ? paymentCertificateSigners($pdo, (int) (($selectedReport['direction_id'] ?? 0) ?: $configuredDirectionId), 'SUBROGANTE') : [];
            $selectedIsConvenio = (string) ($selectedReport['source_type'] ?? '') === 'CONVENIO';
            $selectedAnnexes = [];
            if ($selectedIsConvenio) {
                $annexesStmt = $pdo->prepare("SELECT id, original_name, size_bytes FROM monthly_report_files
                    WHERE report_id = :rid AND file_type = 'OTRO' AND stored_path LIKE 'uploads/anexos/%' ORDER BY id");
                $annexesStmt->execute(['rid' => $selectedReportId]);
                $selectedAnnexes = $annexesStmt->fetchAll();
            }
            $selectedAgreementId = (int) ($selectedReport['agreement_id'] ?? 0);
            $selectedAgreement = $selectedAgreementId > 0 ? ($agreementById[$selectedAgreementId] ?? null) : null;
            $selectedFunctions = $selectedAgreementId > 0 ? ($agreementFunctionsMap[$selectedAgreementId] ?? []) : [];
            $selectedActivities = $activityRows[$selectedReportId] ?? [];
            $selectedBoletaFile = $boletaFilesByReport[$selectedReportId] ?? null;
            $selectedManualAgreementFile = $manualDocumentFilesByReport[$selectedReportId]['CONVENIO_FIRMADO'] ?? null;
            $selectedManualDecreeFile = $manualDocumentFilesByReport[$selectedReportId]['DECRETO'] ?? null;
            $selectedMissingBoletaFields = [];
            if (trim((string) ($selectedReport['boleta_number'] ?? '')) === '') $selectedMissingBoletaFields[] = 'número de boleta';
            if (trim((string) ($selectedReport['boleta_date'] ?? '')) === '') $selectedMissingBoletaFields[] = 'fecha de boleta';
            if ((float) ($selectedReport['boleta_amount'] ?? 0) <= 0) $selectedMissingBoletaFields[] = 'valor total de la boleta';
            if ($selectedBoletaFile === null) $selectedMissingBoletaFields[] = 'archivo PDF de la boleta';
            if (!$selectedIsConvenio && $selectedManualAgreementFile === null) $selectedMissingBoletaFields[] = 'archivo PDF del convenio';
            if (!$selectedIsConvenio && $selectedManualDecreeFile === null) $selectedMissingBoletaFields[] = 'archivo PDF del decreto';
            $selectedMissingBoletaMessage = implode(', ', $selectedMissingBoletaFields);
            $installmentsTotal = $selectedAgreement !== null ? (int) ($selectedAgreement['installments_total'] ?? 0) : 0;
            $selectedReportPdf = $pdfFilesByReport[$selectedReportId] ?? null;
            $selectedActivitiesComplete = !$selectedIsConvenio || (
                count($selectedFunctions) > 0
                && count($selectedActivities) === count($selectedFunctions)
            );
            $selectedDateIssue = savedReportPeriodDateIssue($pdo, $selectedReportId, (int) $dbUser['id']);
            $selectedReadyForReview = $selectedDateIssue === '' && $selectedActivitiesComplete
                && $selectedMissingBoletaFields === []
                && ($selectedIsConvenio || ($selectedReportPdf !== null && $selectedManualAgreementFile !== null && $selectedManualDecreeFile !== null));
            $selectedAgreementNumber = $selectedIsConvenio ? (string) ($selectedAgreement['agreement_number'] ?? 'Convenio asociado') : 'Informe manual';
            $wizardStep = max(2, $wizardStep);
        ?>
        <div class="card report-activity-card" id="reportWizard">
            <div class="card-header">
                <h2>Preparar informe <?php echo $selectedIsConvenio ? 'por convenio' : 'manual'; ?></h2>
                <a class="btn btn-ghost btn-sm" href="dashboard.php" title="Volver a la portada">Cerrar</a>
            </div>
            <div class="card-body">
                <div class="wizard-section-title">Progreso del informe · Paso <?php echo (int) $wizardStep; ?> de 4</div>
                <div class="report-wizard-progress" role="group" aria-label="Etapas del informe">
                    <div class="report-wizard-step is-complete<?php echo $wizardStep === 1 ? ' is-active' : ''; ?>">
                        <span class="report-wizard-number">✓</span>
                        <span class="report-wizard-label"><strong>Datos del informe</strong><small>Guardados</small></span>
                    </div>
                    <a class="report-wizard-step<?php echo $wizardStep === 2 ? ' is-active' : ''; ?><?php echo $selectedReadyForReview ? ' is-complete' : ''; ?>" href="?report_id=<?php echo (int) $selectedReportId; ?>&amp;step=2#reportWizard">
                        <span class="report-wizard-number"><?php echo $selectedReadyForReview ? '✓' : '2'; ?></span>
                        <span class="report-wizard-label"><strong><?php echo $selectedIsConvenio ? 'Actividades y boleta' : 'Adjuntar documentos'; ?></strong><small><?php echo $selectedIsConvenio ? 'Completar antecedentes' : 'Informe, decreto, convenio y boleta'; ?></small></span>
                    </a>
                    <a class="report-wizard-step<?php echo $wizardStep === 3 ? ' is-active' : ''; ?><?php echo $wizardStep > 3 && $selectedReadyForReview ? ' is-complete' : ''; ?>" href="?report_id=<?php echo (int) $selectedReportId; ?>&amp;step=3#reportWizard">
                        <span class="report-wizard-number"><?php echo $wizardStep > 3 && $selectedReadyForReview ? '✓' : '3'; ?></span>
                        <span class="report-wizard-label"><strong>Revisión</strong><small>Validar y visualizar</small></span>
                    </a>
                    <a class="report-wizard-step<?php echo $wizardStep === 4 ? ' is-active' : ''; ?>" href="?report_id=<?php echo (int) $selectedReportId; ?>&amp;step=4#reportWizard">
                        <span class="report-wizard-number">4</span>
                        <span class="report-wizard-label"><strong><?php echo !$reportSgdEnabled ? 'Imprimir' : ($selectedIsConvenio ? 'Firmar y enviar' : 'Enviar al director'); ?></strong><small><?php echo !$reportSgdEnabled ? 'Informe y certificado' : ($selectedIsConvenio ? 'Enviar enlace de firma' : 'El informe ya está firmado'); ?></small></span>
                    </a>
                </div>

                <?php if ($certificateSubstitutes): ?>
                    <div class="field" style="max-width:420px;margin-bottom:16px">
                        <label for="certificateSubstitute">Firmante del certificado de pago</label>
                        <select id="certificateSubstitute" data-report-id="<?=(int) $selectedReportId?>">
                            <option value="">Titular de la unidad</option>
                            <?php foreach ($certificateSubstitutes as $person): ?>
                                <option value="<?=(int) $person['id']?>"><?=htmlspecialchars($person['full_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')?> · Subrogante</option>
                            <?php endforeach; ?>
                        </select>
                        <small>Esta selección se usa en la vista previa y en el expediente para imprimir.</small>
                    </div>
                <?php endif; ?>
                <?php if ($wizardStep === 2): ?>
                <div class="wizard-summary wizard-summary-context">
                    <div class="wizard-summary-item"><span>Periodo</span><strong><?php echo htmlspecialchars(($monthNames[(int) $selectedReport['report_month']] ?? '') . ' de ' . (string) $selectedReport['report_year'], ENT_QUOTES, 'UTF-8'); ?></strong></div>
                    <div class="wizard-summary-item"><span>Dirección</span><strong><?php echo htmlspecialchars((string) $selectedReport['supervision_unit'], ENT_QUOTES, 'UTF-8'); ?></strong></div>
                    <div class="wizard-summary-item"><span><?php echo $selectedIsConvenio ? 'Convenio' : 'Modalidad'; ?></span><strong><?php echo htmlspecialchars($selectedAgreementNumber, ENT_QUOTES, 'UTF-8'); ?></strong></div>
                    <div class="wizard-summary-item"><span>Cuota</span><strong><?php echo $selectedIsConvenio ? 'N.º ' . (int) ($selectedReport['installment_number'] ?? 0) : 'No aplica'; ?></strong></div>
                </div>

                <?php if ($selectedIsConvenio): ?>
                <form method="post" enctype="multipart/form-data" id="wizardActivitiesForm">
                    <input type="hidden" name="action" value="save_activities">
                    <input type="hidden" name="report_id" value="<?php echo (int) $selectedReportId; ?>">
                    <input type="hidden" name="profession_experience" value="<?php echo htmlspecialchars((string) ($selectedReport['profession_experience'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="program_activity_text" value="<?php echo htmlspecialchars((string) ($selectedReport['program_activity_text'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="decree_number_text" value="<?php echo htmlspecialchars((string) ($selectedReport['decree_number_text'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="agreement_start_date" value="<?php echo htmlspecialchars((string) ($selectedReport['agreement_start_date'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="agreement_end_date" value="<?php echo htmlspecialchars((string) ($selectedReport['agreement_end_date'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    <?php if ((int) ($selectedReport['installment_number'] ?? 0) > 0): ?>
                        <input type="hidden" name="installment_number" value="<?php echo (int) $selectedReport['installment_number']; ?>">
                    <?php else: ?>
                        <div class="field" style="max-width:260px;margin-bottom:18px;">
                            <label>N.º de cuota pendiente</label>
                            <select name="installment_number" required>
                                <option value="">Seleccionar</option>
                                <?php for ($i = 1; $i <= max(1, $installmentsTotal); $i++): ?><option value="<?php echo $i; ?>"><?php echo $i; ?></option><?php endfor; ?>
                            </select>
                        </div>
                    <?php endif; ?>

                    <p class="form-section-title">Antecedentes de la boleta</p>
                    <div class="field-group field-group-4">
                        <div class="field">
                            <label>N° boleta</label>
                            <input name="boleta_number" required value="<?php echo htmlspecialchars((string) ($selectedReport['boleta_number'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                        </div>
                        <div class="field">
                            <label>Fecha de boleta</label>
                            <input type="date" name="boleta_date" required value="<?php echo htmlspecialchars((string) ($selectedReport['boleta_date'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                        </div>
                        <div class="field">
                            <label>Total Honorarios (monto bruto)</label>
                            <input type="number" min="1" step="1" name="boleta_amount" required value="<?php echo htmlspecialchars((string) ($selectedReport['boleta_amount'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" placeholder="Ej: 805125">
                            <small>Usa la fila «Total Honorarios», antes de descontar la retención.</small>
                        </div>
                        <div class="field">
                            <label for="wizard-boleta-pdf">Archivo de la boleta (PDF)</label>
                            <?php require __DIR__ . '/src/wizard_boleta_picker.php'; ?>
                        </div>
                    </div>

                    <p class="form-section-title">Actividades realizadas</p>
                    <?php if (count($selectedFunctions) > 0): ?>
                        <div class="activity-field-stack">
                            <?php foreach ($selectedFunctions as $index => $fn): ?>
                                <div class="field">
                                    <label><?php echo htmlspecialchars((string) $fn['text'], ENT_QUOTES, 'UTF-8'); ?></label>
                                    <textarea class="activity-textarea" name="activity_texts[]"><?php echo htmlspecialchars((string) (($selectedActivities[$index]['activity_description'] ?? '')), ENT_QUOTES, 'UTF-8'); ?></textarea>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <p class="form-hint">Si durante el mes no realizaste actividades relacionadas con una función, deja su campo vacío. Esa función no aparecerá en el informe.</p>
                    <?php else: ?>
                        <div class="alert alert-err">El convenio seleccionado no tiene funciones configuradas.</div>
                    <?php endif; ?>

                    <p class="form-section-title">Anexos (opcionales)</p>
                    <div class="field annex-drop" id="annexDrop">
                        <label for="reportAnnexes" id="annexLabel">Adjuntar anexos en PDF</label>
                        <input type="file" id="reportAnnexes" name="report_annexes[]" accept="application/pdf" multiple>
                        <button class="btn btn-ghost btn-sm" type="button" id="addAnnexFiles" hidden>Agregar PDF</button>
                        <small id="annexHint">Puedes seleccionar varios PDF, de hasta 20 MB cada uno.</small>
                    </div>
                    <input type="hidden" name="annex_csrf" value="<?php echo htmlspecialchars($_SESSION['report_annex_csrf'], ENT_QUOTES, 'UTF-8'); ?>">
                    <p id="annexErrors" role="status"></p>
                    <ul class="annex-files" id="annexFiles">
                        <?php foreach ($selectedAnnexes as $annex): ?>
                            <li class="annex-file">
                                <div class="annex-details">
                                    <strong><?php echo htmlspecialchars((string) $annex['original_name'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                    <small><?php echo number_format((int) $annex['size_bytes'] / 1024, 1, ',', '.'); ?> KB · <span data-annex-state>Guardado</span></small>
                                </div>
                                <div class="annex-buttons">
                                    <button class="btn btn-ghost btn-sm" type="button" data-preview-pdf="?action=view_annex_pdf&amp;report_id=<?php echo $selectedReportId; ?>&amp;file_id=<?php echo (int) $annex['id']; ?>">Ver</button>
                                    <button class="btn btn-ghost btn-sm" type="button" data-remove-annex hidden>Quitar</button>
                                </div>
                                <input type="hidden" name="remove_annex_ids[]" value="<?php echo (int) $annex['id']; ?>" disabled>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <div class="form-footer" style="align-items:center;">
                        <button class="btn btn-ghost" type="submit" name="wizard_submit" value="save" formnovalidate>
                            Guardar Borrador
                        </button>
                        <div style="display:flex;gap:10px;flex-wrap:wrap;justify-content:flex-end;">
                            <button class="btn btn-ghost" type="button" id="previewConvenioDraft">Vista previa del informe</button>
                            <a class="btn btn-ghost" href="dashboard.php" title="Volver a la portada">Cerrar</a>
                            <button class="btn" type="submit" name="wizard_submit" value="continue">
                                Continuar
                            </button>
                        </div>
                    </div>
                </form>
                <?php else: ?>
                <form method="post" enctype="multipart/form-data" id="wizardManualBoletaForm">
                    <input type="hidden" name="action" value="save_manual_boleta">
                    <input type="hidden" name="report_id" value="<?php echo (int) $selectedReportId; ?>">

                    <p class="form-section-title">Adjuntar documentos</p>
                    <div class="field-group field-group-4">
                        <div class="field">
                            <label>Informe firmado (PDF)</label>
                            <?php if ($selectedReportPdf !== null): ?><small>Actual: <?php echo htmlspecialchars((string) $selectedReportPdf['original_name'], ENT_QUOTES, 'UTF-8'); ?></small><?php endif; ?>
                            <input type="file" name="report_pdf" accept="application/pdf">
                            <small><?php echo $selectedReportPdf !== null ? 'Selecciona otro PDF solo para reemplazarlo.' : 'Adjunta el informe que ya contiene la firma del prestador.'; ?></small>
                        </div>
                        <div class="field">
                            <label>Decreto (PDF)</label>
                            <?php if ($selectedManualDecreeFile !== null): ?><small>Actual: <?php echo htmlspecialchars((string) $selectedManualDecreeFile['original_name'], ENT_QUOTES, 'UTF-8'); ?></small><?php endif; ?>
                            <input type="file" name="decree_pdf" accept="application/pdf">
                            <small><?php echo $selectedManualDecreeFile !== null ? 'Selecciona otro PDF solo para reemplazarlo.' : 'Documento obligatorio.'; ?></small>
                        </div>
                        <div class="field">
                            <label>Convenio (PDF)</label>
                            <?php if ($selectedManualAgreementFile !== null): ?><small>Actual: <?php echo htmlspecialchars((string) $selectedManualAgreementFile['original_name'], ENT_QUOTES, 'UTF-8'); ?></small><?php endif; ?>
                            <input type="file" name="agreement_pdf" accept="application/pdf">
                            <small><?php echo $selectedManualAgreementFile !== null ? 'Selecciona otro PDF solo para reemplazarlo.' : 'Documento obligatorio.'; ?></small>
                        </div>
                        <div class="field">
                            <label for="wizard-boleta-pdf">Boleta (PDF)</label>
                            <?php require __DIR__ . '/src/wizard_boleta_picker.php'; ?>
                        </div>
                    </div>

                    <p class="form-section-title">Antecedentes de la boleta</p>
                    <div class="field-group field-group-4">
                        <div class="field">
                            <label>N° boleta</label>
                            <input name="boleta_number" value="<?php echo htmlspecialchars((string) ($selectedReport['boleta_number'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                        </div>
                        <div class="field">
                            <label>Fecha de boleta</label>
                            <input type="date" name="boleta_date" value="<?php echo htmlspecialchars((string) ($selectedReport['boleta_date'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                        </div>
                        <div class="field">
                            <label>Total Honorarios (monto bruto)</label>
                            <input type="number" min="1" step="1" name="boleta_amount" value="<?php echo htmlspecialchars((string) ($selectedReport['boleta_amount'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" placeholder="Ej: 805125">
                            <small>Usa la fila «Total Honorarios», antes de descontar la retención.</small>
                        </div>
                    </div>
                    <?php $restoreManualProfileFields = $error !== '' && ($_POST['action'] ?? '') === 'save_manual_boleta' && isset($_POST['save_profile_records']); ?>
                    <div class="manual-profile-option">
                        <label>
                            <input type="checkbox" name="save_profile_records" id="saveManualProfileRecordsStep2" <?php echo $restoreManualProfileFields ? 'checked' : ''; ?>>
                            Guardar convenio y decreto en mi perfil
                        </label>
                        <p class="form-footer-note">Permite reutilizar estos documentos en futuros informes.</p>
                    </div>
                    <div id="manualProfileFieldsStep2" style="display:<?php echo $restoreManualProfileFields ? 'block' : 'none'; ?>;margin-top:14px;">
                        <div class="field-group field-group-4">
                            <div class="field"><label>N° convenio</label><input name="agreement_number_manual" placeholder="Ej: CONV-2026-014" value="<?php echo htmlspecialchars($restoreManualProfileFields ? (string) ($_POST['agreement_number_manual'] ?? '') : '', ENT_QUOTES, 'UTF-8'); ?>"></div>
                            <div class="field"><label>Fecha convenio</label><input type="date" name="agreement_date_manual" value="<?php echo htmlspecialchars($restoreManualProfileFields ? (string) ($_POST['agreement_date_manual'] ?? '') : '', ENT_QUOTES, 'UTF-8'); ?>"></div>
                            <div class="field"><label>Total de cuotas</label><input type="number" min="1" name="installments_total_manual" value="<?php echo htmlspecialchars($restoreManualProfileFields ? (string) ($_POST['installments_total_manual'] ?? '') : '', ENT_QUOTES, 'UTF-8'); ?>"></div>
                            <div class="field"><label>Fecha decreto</label><input type="date" name="decree_date_manual" value="<?php echo htmlspecialchars((string) ($restoreManualProfileFields ? ($_POST['decree_date_manual'] ?? '') : ($selectedReport['decree_date'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>"></div>
                        </div>
                    </div>
                    <div class="form-footer" style="align-items:center;">
                        <button class="btn btn-ghost" type="submit" name="wizard_submit" value="save" formnovalidate>Guardar Borrador</button>
                        <div style="display:flex;gap:10px;flex-wrap:wrap;justify-content:flex-end;">
                            <a class="btn btn-ghost" href="dashboard.php" title="Volver a la portada">Cerrar</a>
                            <button class="btn" type="submit" name="wizard_submit" value="continue" formnovalidate>Continuar</button>
                        </div>
                    </div>
                </form>
                <?php endif; ?>
                <?php elseif ($wizardStep === 3): ?>
                    <div class="wizard-review-grid">
                        <section class="wizard-review-panel">
                            <h3>Resumen del informe</h3>
                            <div class="wizard-summary" style="grid-template-columns:repeat(2,minmax(0,1fr));margin-bottom:0;">
                                <div class="wizard-summary-item"><span>Periodo</span><strong><?php echo htmlspecialchars(($monthNames[(int) $selectedReport['report_month']] ?? '') . ' de ' . (string) $selectedReport['report_year'], ENT_QUOTES, 'UTF-8'); ?></strong></div>
                                <div class="wizard-summary-item"><span>Cuota</span><strong><?php echo $selectedIsConvenio ? 'N.º ' . (int) ($selectedReport['installment_number'] ?? 0) : 'No aplica'; ?></strong></div>
                                <div class="wizard-summary-item"><span><?php echo $selectedIsConvenio ? 'Convenio' : 'Modalidad'; ?></span><strong><?php echo htmlspecialchars($selectedAgreementNumber, ENT_QUOTES, 'UTF-8'); ?></strong></div>
                                <div class="wizard-summary-item"><span>Dirección</span><strong><?php echo htmlspecialchars((string) $selectedReport['supervision_unit'], ENT_QUOTES, 'UTF-8'); ?></strong></div>
                                <div class="wizard-summary-item"><span>Boleta</span><strong>N.º <?php echo htmlspecialchars((string) ($selectedReport['boleta_number'] ?? 'Pendiente'), ENT_QUOTES, 'UTF-8'); ?></strong></div>
                                <div class="wizard-summary-item"><span>Valor total</span><strong>$<?php echo number_format((float) ($selectedReport['boleta_amount'] ?? 0), 0, ',', '.'); ?></strong></div>
                            </div>
                        </section>
                        <section class="wizard-review-panel">
                            <h3>Validación</h3>
                            <ul class="wizard-check-list">
                                <?php if ($selectedIsConvenio): ?>
                                    <li><span class="wizard-check-icon<?php echo $selectedActivitiesComplete ? '' : ' is-missing'; ?>"><?php echo $selectedActivitiesComplete ? '✓' : '!'; ?></span><span><?php echo $selectedActivitiesComplete ? 'Etapa de actividades guardada.' : 'Guarda la etapa de actividades antes de continuar.'; ?></span></li>
                                <?php else: ?>
                                    <li><span class="wizard-check-icon<?php echo $selectedReportPdf !== null ? '' : ' is-missing'; ?>"><?php echo $selectedReportPdf !== null ? '✓' : '!'; ?></span><span>Archivo PDF del informe manual firmado.</span></li>
                                    <li><span class="wizard-check-icon<?php echo $selectedManualDecreeFile !== null ? '' : ' is-missing'; ?>"><?php echo $selectedManualDecreeFile !== null ? '✓' : '!'; ?></span><span>Archivo PDF del decreto.</span></li>
                                    <li><span class="wizard-check-icon<?php echo $selectedManualAgreementFile !== null ? '' : ' is-missing'; ?>"><?php echo $selectedManualAgreementFile !== null ? '✓' : '!'; ?></span><span>Archivo PDF del convenio.</span></li>
                                <?php endif; ?>
                                <?php $selectedHasBoletaIdentity = trim((string) ($selectedReport['boleta_number'] ?? '')) !== '' && trim((string) ($selectedReport['boleta_date'] ?? '')) !== ''; ?>
                                <li><span class="wizard-check-icon<?php echo $selectedHasBoletaIdentity ? '' : ' is-missing'; ?>"><?php echo $selectedHasBoletaIdentity ? '✓' : '!'; ?></span><span>Número y fecha de la boleta.</span></li>
                                <li><span class="wizard-check-icon<?php echo (float) ($selectedReport['boleta_amount'] ?? 0) > 0 ? '' : ' is-missing'; ?>"><?php echo (float) ($selectedReport['boleta_amount'] ?? 0) > 0 ? '✓' : '!'; ?></span><span>Valor total de la boleta.</span></li>
                                <li><span class="wizard-check-icon<?php echo $selectedBoletaFile !== null ? '' : ' is-missing'; ?>"><?php echo $selectedBoletaFile !== null ? '✓' : '!'; ?></span><span>Archivo PDF de la boleta.</span></li>
                            </ul>
                        </section>
                    </div>
                    <?php
                        $reviewDocuments = [
                            ['Informe', $selectedIsConvenio ? 'preview_pdf' : 'view_document_pdf&type=REPORT', $selectedIsConvenio || $selectedReportPdf !== null, 'M6 3h9l4 4v14H6z M14 3v5h5 M9 12h7 M9 16h7'],
                            ['Boleta', 'view_document_pdf&type=BOLETA', $selectedBoletaFile !== null, 'M5 3h14v18l-3-2-4 2-4-2-3 2z M8 8h8 M8 12h8 M8 16h4'],
                            ['Decreto', 'view_document_pdf&type=DECREE', $selectedIsConvenio ? !empty($selectedAgreement['decree_pdf_path']) : $selectedManualDecreeFile !== null, 'M6 3h12v13H6z M9 7h6 M9 10h6 M10 16v5l2-2 2 2v-5'],
                            ['Convenio', 'view_document_pdf&type=AGREEMENT', $selectedIsConvenio ? !empty($selectedAgreement['pdf_path']) : $selectedManualAgreementFile !== null, 'M4 5h7c2 0 3 1 3 3v12c-1-2-2-2-4-2H4z M14 8c0-2 1-3 3-3h4v13h-4c-1 0-2 1-3 2'],
                            ['Anexos', '', false, 'M8 12l6-6a3 3 0 0 1 4 4l-8 8a5 5 0 0 1-7-7l8-8 M7 15l7-7'],
                        ];
                    ?>
                    <section aria-labelledby="reviewDocumentsTitle">
                        <h3 class="form-section-title" id="reviewDocumentsTitle">Documentos del informe</h3>
                        <ol class="review-document-list">
                        <?php foreach ($reviewDocuments as [$label, $documentAction, $available, $icon]): ?>
                        <li>
                            <div class="annex-file">
                                <strong class="review-document-label">
                                    <svg class="review-document-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="<?php echo $icon; ?>"/></svg>
                                    <?php echo $label; ?><?php if ($documentAction === '') echo ' (' . count($selectedAnnexes) . ')'; ?>
                                </strong>
                                <?php if ($available): ?>
                                    <button class="btn btn-ghost btn-sm" type="button" aria-label="Ver <?php echo $label; ?>" data-review-document="<?php echo $label; ?>" data-preview-pdf="<?php echo htmlspecialchars('?action=' . $documentAction . '&report_id=' . $selectedReportId, ENT_QUOTES, 'UTF-8'); ?>">Ver</button>
                                <?php elseif ($documentAction !== ''): ?>
                                    <small>Sin PDF adjunto</small>
                                <?php elseif (!$selectedAnnexes): ?>
                                    <small>Sin anexos</small>
                                <?php endif; ?>
                            </div>
                            <?php if ($documentAction === '' && $selectedAnnexes): ?>
                            <ul class="annex-files">
                                <?php foreach ($selectedAnnexes as $annex): ?>
                                    <?php $annexName = htmlspecialchars((string) $annex['original_name'], ENT_QUOTES, 'UTF-8'); ?>
                                    <li class="annex-file">
                                        <div class="annex-details">
                                            <strong><?php echo $annexName; ?></strong>
                                            <small><?php echo number_format((int) $annex['size_bytes'] / 1024, 1, ',', '.'); ?> KB</small>
                                        </div>
                                        <button class="btn btn-ghost btn-sm" type="button" aria-label="Ver anexo: <?php echo $annexName; ?>" data-review-document="Anexo: <?php echo $annexName; ?>" data-preview-pdf="?action=view_annex_pdf&amp;report_id=<?php echo $selectedReportId; ?>&amp;file_id=<?php echo (int) $annex['id']; ?>">Ver</button>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                            <?php endif; ?>
                        </li>
                        <?php endforeach; ?>
                        </ol>
                    </section>
                    <?php if ($selectedDateIssue !== ''): ?>
                        <p class="alert alert-err"><?php echo htmlspecialchars($selectedDateIssue, ENT_QUOTES, 'UTF-8'); ?></p>
                    <?php endif; ?>
                    <div class="form-footer">
                        <div style="display:flex;gap:10px;flex-wrap:wrap;">
                            <a class="btn btn-ghost" href="?report_id=<?php echo (int) $selectedReportId; ?>&amp;step=2#reportWizard">Volver</a>
                            <?php if (!$selectedIsConvenio): ?>
                                <button class="btn btn-ghost" type="button" data-preview-manual-bundle="<?php echo $selectedReportId; ?>">Ver todos agrupados</button>
                            <?php endif; ?>
                            <button class="btn btn-ghost" type="button" data-review-document="Certificado de pago" data-preview-pdf="?action=preview_payment_certificate&amp;report_id=<?php echo $selectedReportId; ?>">Ver certificado de pago</button>
                        </div>
                        <?php if ($selectedReadyForReview): ?>
                            <a class="btn" href="?report_id=<?php echo (int) $selectedReportId; ?>&amp;step=4#reportWizard">Continuar</a>
                        <?php else: ?>
                            <a class="btn" href="?report_id=<?php echo (int) $selectedReportId; ?>&amp;step=2#reportWizard">Corregir información faltante</a>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <?php if ($selectedReadyForReview): ?>
                        <div class="wizard-sign-panel">
                            <?php if (!$reportSgdEnabled): ?>
                                <?php
                                    $printMonth = strtolower($monthNames[(int) $selectedReport['report_month']] ?? 'mes');
                                    $printProvider = trim((string) ($selectedReport['provider_name'] ?: $dbUser['full_name']));
                                    $printProvider = trim(preg_replace('/[^\p{L}\p{M}\p{N}_-]+/u', '_', $printProvider) ?? '', '_');
                                    $printFilename = 'Informe_' . $printMonth . '_' . ($printProvider ?: 'prestador') . '_' . (int) $selectedReport['report_year'] . '.pdf';
                                    $printReportQuery = '&report_id=' . $selectedReportId;
                                    $printDocuments = [
                                        ['name' => 'Certificado de pago', 'url' => '?action=preview_payment_certificate' . $printReportQuery],
                                        ['name' => 'Informe', 'url' => ($selectedIsConvenio ? '?action=preview_pdf' : '?action=view_document_pdf&type=REPORT') . $printReportQuery . '&print_report=1'],
                                    ];
                                    foreach ($selectedAnnexes as $annex) {
                                        $printDocuments[] = ['name' => 'Anexo: ' . $annex['original_name'], 'url' => '?action=view_annex_pdf' . $printReportQuery . '&file_id=' . (int) $annex['id']];
                                    }
                                    foreach (['BOLETA' => 'Boleta de honorarios', 'DECREE' => 'Decreto', 'AGREEMENT' => 'Convenio'] as $type => $name) {
                                        $printDocuments[] = ['name' => $name, 'url' => '?action=view_document_pdf&type=' . $type . $printReportQuery];
                                    }
                                ?>
                                <h3>Expediente listo para imprimir</h3>
                                <p>Abre un solo PDF con el certificado de pago, el informe, los anexos, la boleta de honorarios, el decreto y el convenio.</p>
                                <button class="btn" type="button" id="openPrintPackage" data-filename="<?php echo htmlspecialchars($printFilename, ENT_QUOTES, 'UTF-8'); ?>" data-documents="<?php echo htmlspecialchars(json_encode($printDocuments, JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8'); ?>">Abrir expediente para imprimir</button>
                                <p id="printPackageStatus" role="status"></p>
                                <?php if ((string) $selectedReport['status'] === 'BORRADOR'): ?>
                                    <form method="post" enctype="multipart/form-data" style="margin-top:20px;text-align:left">
                                        <input type="hidden" name="action" value="archive_paper_signed">
                                        <input type="hidden" name="report_id" value="<?php echo $selectedReportId; ?>">
                                        <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($_SESSION['paper_archive_csrf'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <h3>Archivar documentos firmados</h3>
                                        <p>Después de firmar en papel, adjunta solo el informe y el certificado de pago firmados. Los demás respaldos se conservan.</p>
                                        <div class="field-group field-group-2">
                                            <label>1. Adjuntar informe firmado y certificado de pago (un solo PDF)<input type="file" name="paper_signed_package" accept="application/pdf" data-pdf-picker required></label>
                                            <label>2. Adjuntar otros documentos firmados (PDF opcional)<input type="file" name="paper_signed_other" accept="application/pdf" data-pdf-picker></label>
                                        </div>
                                        <button class="btn" type="submit" style="margin-top:12px">Archivar y finalizar informe</button>
                                    </form>
                                <?php endif; ?>
                            <?php elseif ($selectedIsConvenio): ?>
                                <h3>Informe listo para firmar</h3>
                                <p>Al continuar, recibirás en tu correo un enlace personal para firmar el informe. Después de tu firma se enviará automáticamente al buzón del director correspondiente.</p>
                                <form method="post" data-signature-request-form data-missing-boleta="">
                                    <input type="hidden" name="action" value="send_signature_request">
                                    <input type="hidden" name="report_id" value="<?php echo (int) $selectedReportId; ?>">
                                    <input type="hidden" name="file_id" value="0">
                                    <input type="hidden" name="prepare_convenio_pdf" value="1">
                                    <button class="btn" type="submit">Firmar</button>
                                </form>
                            <?php else: ?>
                                <h3>Informe firmado listo para enviar</h3>
                                <p>El PDF del informe manual ya está firmado por el prestador. Elige el buzón autorizado del SGD para enviarlo directamente a revisión y firma del director.</p>
                                <button class="btn" type="button" data-sgd-send="<?php echo (int)$selectedReportId; ?>" data-sgd-kind="manual">Enviar al director</button>
                            <?php endif; ?>
                        </div>
                        <div class="form-footer"><a class="btn btn-ghost" href="?report_id=<?php echo (int) $selectedReportId; ?>&amp;step=3#reportWizard">Volver a revisión</a></div>
                    <?php else: ?>
                        <div class="alert alert-err">El informe aún tiene información pendiente. Completa <?php echo $selectedIsConvenio ? 'las actividades y los antecedentes de la boleta antes de enviarlo a firma' : 'los documentos y antecedentes antes de enviarlo al director'; ?>.</div>
                        <div class="form-footer"><a class="btn" href="?report_id=<?php echo (int) $selectedReportId; ?>&amp;step=2#reportWizard">Completar información</a></div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Listado -->
        <?php if (!$showCreateForm && $selectedReportId <= 0): ?>
        <div class="card" id="reportsListCard">
            <div class="card-header">
                <h2><span class="step">3</span> Informes registrados</h2>
                <span style="font-size:.82rem;color:var(--text-muted);"><?php echo count($reports); ?> informe<?php echo count($reports) !== 1 ? 's' : ''; ?></span>
            </div>
            <div class="card-body" style="padding-bottom: 0;">
                <div class="options-note">
                    <p><strong>Informes de convenio.</strong> Registra las actividades realizadas durante el mes y deja vacías las funciones sin actividad.</p>
                    <p><strong>Informes manuales.</strong> Debes adjuntar el PDF del informe ya firmado; se enviará al director mediante el SGD.</p>
                </div>
            </div>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Periodo</th>
                            <th>Origen</th>
                            <th>Convenio</th>
                            <th>Estado</th>
                            <th>Actividades</th>
                            <th>Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($reports as $r): ?>
                        <?php
                            $reportId = (int) $r['id'];
                            $agreementId = (int) ($r['agreement_id'] ?? 0);
                            $isConvenio = (string) $r['source_type'] === 'CONVENIO';
                            $hasActivities = (int) ($r['activities_count'] ?? 0) > 0;
                            $functionsForAgreement = $agreementFunctionsMap[$agreementId] ?? [];
                            $uploadedReportPdf = $pdfFilesByReport[$reportId] ?? null;
                            $certificateFile = $certificateFilesByReport[$reportId] ?? null;
                            $paperCombined = $certificateFile === null && str_starts_with((string) ($uploadedReportPdf['stored_path'] ?? ''), 'uploads/paper_archive/');
                            $paperArchived = $paperCombined || str_starts_with((string) ($certificateFile['stored_path'] ?? ''), 'uploads/paper_archive/');
                            $certificateSgdSubmission = $sgdSubmissionsByReport[$reportId] ?? null;
                            $certificateInSgd = $certificateSgdSubmission !== null
                                && trim((string) ($certificateSgdSubmission['sgd_document_id'] ?? '')) !== '';
                            $isSignedReportPdf = $uploadedReportPdf !== null && (int) ($uploadedReportPdf['is_signed'] ?? 0) === 1;
                            $isPendingEmployeeSignature = $uploadedReportPdf !== null && (int) ($uploadedReportPdf['is_pending_signature'] ?? 0) === 1;
                            $isSentToDirector = (string) ($r['status'] ?? '') === 'ENVIADO';
                            $hasDirectorSignature = in_array((string) ($r['status'] ?? ''), ['APROBADO','APROBADO_PAGO'], true)
                                || trim((string) ($r['director_signed_at'] ?? '')) !== '';
                            $isFinalizedReport = $hasDirectorSignature;
                            $canDeleteReport = (string) ($r['status'] ?? '') === 'BORRADOR'
                                && trim((string) ($r['submitted_at'] ?? '')) === ''
                                && (int) ($r['signature_requests_count'] ?? 0) === 0;
                            $missingBoletaFields = [];
                            if (trim((string) ($r['boleta_number'] ?? '')) === '') $missingBoletaFields[] = 'número de boleta';
                            if (trim((string) ($r['boleta_date'] ?? '')) === '') $missingBoletaFields[] = 'fecha de boleta';
                            if ((float) ($r['boleta_amount'] ?? 0) <= 0) $missingBoletaFields[] = 'valor total de la boleta';
                            if ((int) ($r['boleta_file_count'] ?? 0) < 1) $missingBoletaFields[] = 'archivo PDF de la boleta';
                            $missingBoletaMessage = implode(', ', $missingBoletaFields);
                            $canCompleteActivities = (string) ($r['status'] ?? '') === 'RECHAZADO'
                                || (
                                    !$isPendingEmployeeSignature
                                    && !$isSignedReportPdf
                                    && !$hasDirectorSignature
                                    && !in_array((string) ($r['status'] ?? ''), ['ENVIADO','SGD_PENDIENTE','ENVIADO_SGD'], true)
                                );
                        ?>
                        <tr>
                            <td class="td-period">
                                <?php echo htmlspecialchars($monthNames[(int) $r['report_month']] ?? (string) $r['report_month'], ENT_QUOTES, 'UTF-8'); ?>
                                <?php echo htmlspecialchars((string) $r['report_year'], ENT_QUOTES, 'UTF-8'); ?>
                            </td>
                            <td>
                                <span class="td-origin <?php echo $isConvenio ? 'origin-convenio' : 'origin-manual'; ?>">
                                    <?php echo $isConvenio ? 'Convenio' : 'Manual'; ?>
                                </span>
                            </td>
                            <td><?php echo htmlspecialchars((string) ($agreementMap[$agreementId] ?? '—'), ENT_QUOTES, 'UTF-8'); ?></td>
                            <td><?php echo statusBadge((string) $r['status']); ?></td>
                            <td>
                                <?php if ($isConvenio): ?>
                                    <span class="btn btn-muted btn-sm">
                                        <?php echo (int) ($r['activities_count'] ?? 0); ?> actividad<?php echo (int) ($r['activities_count'] ?? 0) !== 1 ? 'es' : ''; ?>
                                    </span>
                                <?php else: ?>
                                    <span class="btn btn-muted btn-sm">No aplica</span>
                                <?php endif; ?>
                            </td>
                            <td class="actions-cell">
                                <div class="action-stack">
                                    <?php if ((string) $r['status'] === 'RECHAZADO'): ?>
                                    <div class="action-box" style="border-color:#fecaca;background:#fff7f7">
                                        <h4><?php echo trim((string)($r['finance_rejected_at'] ?? '')) !== '' ? 'Informe rechazado por Finanzas' : 'Informe devuelto para corrección'; ?></h4>
                                        <p><strong>Observación:</strong> <?php echo htmlspecialchars((string) (
                                            trim((string)($r['finance_observation'] ?? '')) !== ''
                                                ? $r['finance_observation']
                                                : ($r['director_rejection_observation'] ?? $r['observations'] ?? '')
                                        ), ENT_QUOTES, 'UTF-8'); ?></p>
                                        <form method="post"><input type="hidden" name="action" value="reopen_rejected"><input type="hidden" name="report_id" value="<?php echo $reportId; ?>"><button class="btn btn-sm" type="submit">Corregir y enviar nuevamente</button></form>
                                    </div>
                                    <?php endif; ?>
                                    <?php if ($paperArchived && $isFinalizedReport && $uploadedReportPdf !== null): ?>
                                        <?php
                                        $signedDocuments = [[
                                            'title' => $paperCombined ? 'Informe y certificado' : 'Informe firmado',
                                            'url' => 'informe_mensual.php?action=view_uploaded_pdf&file_id=' . (int) $uploadedReportPdf['id'],
                                        ]];
                                        if (!$paperCombined) {
                                            $signedDocuments[] = ['title' => 'Certificado de pago firmado', 'url' => 'informe_mensual.php?action=view_document_pdf&type=CERTIFICATE&report_id=' . $reportId];
                                        }
                                        foreach (array_reverse($annexesByReport[$reportId] ?? []) as $index => $annex) {
                                            $signedDocuments[] = ['title' => 'Anexo ' . ($index + 1), 'filename' => 'Anexo: ' . $annex['original_name'], 'url' => 'informe_mensual.php?action=view_annex_pdf&report_id=' . $reportId . '&file_id=' . (int) $annex['id']];
                                        }
                                        if (isset($paperExtrasByReport[$reportId])) {
                                            $signedDocuments[] = ['title' => 'Otros anexos', 'url' => 'informe_mensual.php?action=view_uploaded_pdf&file_id=' . (int) $paperExtrasByReport[$reportId]['id']];
                                        }
                                        foreach (['BOLETA' => ['Boleta', $r['boleta_file_count']], 'DECREE' => ['Decreto', $r['has_decree_pdf']], 'AGREEMENT' => ['Convenio', $r['has_agreement_pdf']]] as $type => [$title, $available]) {
                                            if ($available) $signedDocuments[] = ['title' => $title, 'url' => 'informe_mensual.php?action=view_document_pdf&type=' . $type . '&report_id=' . $reportId];
                                        }
                                        ?>
                                        <button class="btn btn-ghost btn-sm" type="button" data-document-report="<?php echo $reportId; ?>" data-signed-documents="<?php echo htmlspecialchars(json_encode($signedDocuments, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8'); ?>">Ver documentos</button>
                                    <?php elseif ($isConvenio && ($isFinalizedReport || $isSignedReportPdf || $isPendingEmployeeSignature)): ?>
                                    <div class="action-box">
                                        <?php if ($isFinalizedReport && $uploadedReportPdf !== null): ?>
                                        <h4><?php echo $paperArchived ? 'Firmas en papel archivadas' : 'Proceso de firmas finalizado'; ?></h4>
                                        <div class="uploaded-pdf-actions">
                                            <button class="btn btn-ghost btn-sm" type="button" data-preview-pdf="informe_mensual.php?action=view_uploaded_pdf&amp;file_id=<?php echo (int) $uploadedReportPdf['id']; ?>"><?php echo $paperCombined ? 'Ver informe y certificado firmados' : 'Ver informe'; ?></button>
                                            <?php if (!$paperCombined): ?>
                                            <button class="btn btn-ghost btn-sm" type="button" data-preview-pdf="informe_mensual.php?action=view_document_pdf&amp;type=CERTIFICATE&amp;report_id=<?php echo $reportId; ?>">Ver certificado</button>
                                            <button class="btn btn-ghost btn-sm" type="button" data-print-bundle="<?php echo $reportId; ?>" title="Unir e imprimir expediente" aria-label="Unir e imprimir informe, boleta, certificado, decreto y convenio">🖨</button>
                                            <?php endif; ?>
                                            <?php if ($certificateFile !== null && sgdIsConfigured() && $sgdStorageReady): ?>
                                                <?php if ($certificateInSgd): ?>
                                                    <span class="btn btn-muted btn-sm">Por recibir en SGD · Firma solicitada</span>
                                                    <button class="btn btn-ghost btn-sm" type="button" data-sgd-status="<?php echo $reportId; ?>">Consultar estado en SGD</button>
                                                <?php else: ?>
                                                    <?php if ($reportSgdEnabled && !$paperArchived): ?><button class="btn btn-sm" type="button" data-sgd-send="<?php echo $reportId; ?>"><?php echo $certificateSgdSubmission !== null ? 'Reintentar envío a SGD' : 'Enviar a firma en SGD'; ?></button><?php endif; ?>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </div>
                                        <?php elseif ($isSignedReportPdf && $uploadedReportPdf !== null): ?>
                                        <h4>Enviado a Firma (Director(a))</h4>
                                        <div class="uploaded-pdf-actions">
                                            <button class="btn btn-ghost btn-sm" type="button" data-preview-pdf="informe_mensual.php?action=view_uploaded_pdf&amp;file_id=<?php echo (int) $uploadedReportPdf['id']; ?>">Ver informe</button>
                                        </div>
                                        <?php elseif ($isPendingEmployeeSignature && $uploadedReportPdf !== null): ?>
                                        <h4>Enviado a Firma (Funcionario)</h4>
                                        <div class="uploaded-pdf-actions">
                                            <button class="btn btn-ghost btn-sm" type="button" data-preview-pdf="informe_mensual.php?action=view_uploaded_pdf&amp;file_id=<?php echo (int) $uploadedReportPdf['id']; ?>">Ver informe</button>
                                        </div>
                                        <?php endif; ?>
                                    </div>
                                    <?php endif; ?>

                                    <?php if (!$isConvenio && in_array((string)$r['status'], ['SGD_PENDIENTE','ENVIADO_SGD'], true)): ?>
                                    <div class="action-box">
                                        <h4><?php echo $r['status'] === 'ENVIADO_SGD' ? 'Por recibir en SGD · Firma solicitada' : 'Envío al SGD pendiente de confirmación'; ?></h4>
                                        <div class="uploaded-pdf-actions">
                                            <?php if ($uploadedReportPdf !== null): ?><button class="btn btn-ghost btn-sm" type="button" data-preview-pdf="informe_mensual.php?action=view_uploaded_pdf&amp;file_id=<?php echo (int)$uploadedReportPdf['id']; ?>">Ver informe</button><?php endif; ?>
                                            <?php if ($r['status'] === 'ENVIADO_SGD'): ?>
                                                <button class="btn btn-ghost btn-sm" type="button" data-sgd-kind="manual" data-sgd-status="<?php echo $reportId; ?>">Consultar estado en SGD</button>
                                            <?php else: ?>
                                                <?php if ($reportSgdEnabled): ?><button class="btn btn-sm" type="button" data-sgd-kind="manual" data-sgd-send="<?php echo $reportId; ?>">Reintentar envío a SGD</button><?php endif; ?>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <?php elseif (!$isConvenio && !$canCompleteActivities): ?>
                                    <div class="action-box">
                                        <h4><?php echo $isFinalizedReport ? ($paperArchived ? 'Firmas en papel archivadas' : 'Proceso de firmas finalizado') : ($isSentToDirector ? 'Enviado a Firma (Director(a))' : ($isPendingEmployeeSignature ? 'Enviado a Firma (Funcionario)' : 'Adjuntar informe firmado en PDF')); ?></h4>
                                        <?php if (!$isPendingEmployeeSignature && !$isSignedReportPdf && !$isSentToDirector && !$isFinalizedReport): ?>
                                            <form method="post" enctype="multipart/form-data" class="manual-boleta-form" style="display:grid;grid-template-columns:1fr 1fr 1fr 1.4fr auto;gap:8px;margin-bottom:12px;align-items:end">
                                                <input type="hidden" name="action" value="save_manual_boleta"><input type="hidden" name="report_id" value="<?php echo $reportId; ?>">
                                                <label>N.º boleta<input name="boleta_number" value="<?php echo htmlspecialchars((string)($r['boleta_number'] ?? ''),ENT_QUOTES,'UTF-8'); ?>"></label>
                                                <label>Fecha<input type="date" name="boleta_date" value="<?php echo htmlspecialchars((string)($r['boleta_date'] ?? ''),ENT_QUOTES,'UTF-8'); ?>"></label>
                                                <label>Total Honorarios (monto bruto)<input type="number" min="0" step="1" name="boleta_amount" value="<?php echo htmlspecialchars((string)($r['boleta_amount'] ?? ''),ENT_QUOTES,'UTF-8'); ?>"><small>Usa la fila «Total Honorarios», antes de descontar la retención.</small></label>
                                                <label>PDF de boleta<input type="file" name="boleta_pdf" accept="application/pdf"></label>
                                                <button class="btn btn-sm" type="submit">Guardar boleta</button>
                                            </form>
                                        <?php endif; ?>                                        <?php if ($uploadedReportPdf !== null): ?>
                                            <div class="uploaded-pdf-row">
                                                <div class="uploaded-pdf-info" title="<?php echo htmlspecialchars((string) $uploadedReportPdf['original_name'], ENT_QUOTES, 'UTF-8'); ?>">
                                                    <span aria-hidden="true">✓</span>
                                                    <span class="uploaded-pdf-name"><?php echo htmlspecialchars((string) $uploadedReportPdf['original_name'], ENT_QUOTES, 'UTF-8'); ?></span>
                                                </div>
                                                <div class="uploaded-pdf-actions">
                                                    <?php if ($isSentToDirector): ?>
                                                        <button class="btn btn-sm" type="button" data-preview-pdf="informe_mensual.php?action=view_uploaded_pdf&amp;file_id=<?php echo (int) $uploadedReportPdf['id']; ?>">Ver Informe</button>
                                                        <?php if ($reportSgdEnabled): ?><button class="btn btn-sm" type="button" data-sgd-send="<?php echo $reportId; ?>" data-sgd-kind="manual">Enviar al SGD</button><?php endif; ?>
                                                    <?php elseif ($isFinalizedReport || $isSignedReportPdf): ?>
                                                        <button class="btn btn-sm" type="button" data-preview-pdf="informe_mensual.php?action=view_uploaded_pdf&amp;file_id=<?php echo (int) $uploadedReportPdf['id']; ?>"><?php echo $paperCombined ? 'Ver informe y certificado firmados' : 'Ver informe'; ?></button>
                                                        <?php if ($isFinalizedReport && !$paperCombined): ?>
                                                            <button class="btn btn-ghost btn-sm" type="button" data-preview-pdf="informe_mensual.php?action=view_document_pdf&amp;type=CERTIFICATE&amp;report_id=<?php echo $reportId; ?>">Ver certificado</button>
                                                            <button class="btn btn-ghost btn-sm" type="button" data-print-bundle="<?php echo $reportId; ?>" title="Unir e imprimir expediente" aria-label="Unir e imprimir informe, boleta, certificado, decreto y convenio">🖨</button>
                                                            <?php if ($certificateFile !== null && sgdIsConfigured() && $sgdStorageReady): ?>
                                                                <?php if ($certificateInSgd): ?>
                                                                    <span class="btn btn-muted btn-sm">Por recibir en SGD · Firma solicitada</span>
                                                                    <button class="btn btn-ghost btn-sm" type="button" data-sgd-status="<?php echo $reportId; ?>">Consultar estado en SGD</button>
                                                                <?php else: ?>
                                                                    <?php if ($reportSgdEnabled && !$paperArchived): ?><button class="btn btn-sm" type="button" data-sgd-send="<?php echo $reportId; ?>"><?php echo $certificateSgdSubmission !== null ? 'Reintentar envío a SGD' : 'Enviar a firma en SGD'; ?></button><?php endif; ?>
                                                                <?php endif; ?>
                                                            <?php endif; ?>
                                                        <?php endif; ?>
                                                    <?php elseif ($isPendingEmployeeSignature): ?>
                                                        <button class="btn btn-ghost btn-sm" type="button" data-preview-pdf="informe_mensual.php?action=view_uploaded_pdf&amp;file_id=<?php echo (int) $uploadedReportPdf['id']; ?>">Vista previa</button>
                                                    <?php else: ?>
                                                        <form method="post" class="upload-inline" data-delete-pdf-form>
                                                            <input type="hidden" name="action" value="delete_pdf">
                                                            <input type="hidden" name="report_id" value="<?php echo $reportId; ?>">
                                                            <input type="hidden" name="file_id" value="<?php echo (int) $uploadedReportPdf['id']; ?>">
                                                            <button class="btn btn-sm btn-delete-pdf" type="submit">Borrar</button>
                                                        </form>
                                                        <button class="btn btn-ghost btn-sm" type="button" data-preview-pdf="informe_mensual.php?action=view_uploaded_pdf&amp;file_id=<?php echo (int) $uploadedReportPdf['id']; ?>">Vista previa</button>
                                                        <?php if ($reportSgdEnabled): ?><button class="btn btn-sm" type="button" data-sgd-send="<?php echo $reportId; ?>" data-sgd-kind="manual">Enviar al director</button><?php endif; ?>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        <?php else: ?>
                                            <p>Adjunta el archivo PDF del informe final realizado fuera del sistema.</p>
                                            <form method="post" enctype="multipart/form-data" class="upload-inline">
                                                <input type="hidden" name="action" value="upload_pdf">
                                                <input type="hidden" name="report_id" value="<?php echo $reportId; ?>">
                                                <input type="file" name="report_pdf" accept="application/pdf" required>
                                                <button class="btn btn-sm" type="submit">Subir PDF</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                    <?php endif; ?>

                                    <?php if ($canCompleteActivities || $canDeleteReport): ?>
                                    <div class="report-action-buttons">
                                        <?php if ($canCompleteActivities): ?>
                                            <a class="btn btn-sm" href="?report_id=<?php echo $reportId; ?>&amp;step=2#reportWizard">Continuar informe</a>
                                        <?php endif; ?>
                                        <?php if ($canDeleteReport): ?>
                                            <form method="post" data-delete-report-form>
                                                <input type="hidden" name="action" value="delete_report">
                                                <input type="hidden" name="report_id" value="<?php echo $reportId; ?>">
                                                <button class="btn btn-sm btn-delete-pdf" type="submit">Borrar informe</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (count($reports) === 0): ?>
                        <tr><td colspan="6" class="td-empty">
                            <svg width="32" height="32" style="display:block;margin:0 auto 10px;opacity:.35" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/></svg>
                            No hay informes creados aún. Usa el formulario de arriba para crear el primero.
                        </td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

            </main>
        </div>
    </div>

    <dialog id="boletaReadingDialog" aria-labelledby="boletaReadingTitle"
            style="width:min(380px,calc(100% - 2rem));border:1px solid #cbdde8;border-radius:14px;padding:24px;text-align:center;color:#15324b;">
        <h3 id="boletaReadingTitle" role="status">Leyendo datos de la boleta…</h3>
        <progress id="boletaReadingProgress" aria-label="Lectura en curso" style="accent-color:#087286"></progress>
        <form method="dialog" style="margin-top:16px">
            <button class="btn btn-ghost" type="submit">Ingresar manualmente</button>
        </form>
    </dialog>
    <script src="assets/vendor/pdf-lib.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script>
        (() => {
            const input = document.getElementById('reportAnnexes');
            if (!input || typeof DataTransfer !== 'function') return;
            const picker = input.cloneNode();
            picker.removeAttribute('id');
            picker.removeAttribute('name');
            picker.hidden = true;
            input.after(picker);
            input.hidden = true;
            const drop = document.getElementById('annexDrop');
            const list = document.getElementById('annexFiles');
            const add = document.getElementById('addAnnexFiles');
            const errors = document.getElementById('annexErrors');
            document.getElementById('annexLabel').removeAttribute('for');
            document.getElementById('annexHint').textContent = 'Arrastra aquí tus PDF o pulsa Agregar PDF. Máximo 20 MB por archivo.';
            const pending = new Map();
            const sync = () => {
                const transfer = new DataTransfer();
                for (const {file} of pending.values()) transfer.items.add(file);
                input.files = transfer.files;
            };
            const makeButton = (text) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-ghost btn-sm';
                button.textContent = text;
                return button;
            };
            const addFiles = (files) => {
                const messages = [];
                for (const file of files) {
                    if (!/\.pdf$/i.test(file.name) || !file.size || file.size > 20 * 1024 * 1024) {
                        messages.push(`${file.name}: selecciona un PDF de hasta 20 MB.`);
                        continue;
                    }
                    const key = JSON.stringify([file.name, file.size, file.lastModified]);
                    if (pending.has(key)) continue;
                    const row = document.createElement('li');
                    row.className = 'annex-file';
                    const details = document.createElement('div');
                    details.className = 'annex-details';
                    const name = document.createElement('strong');
                    name.textContent = file.name;
                    const state = document.createElement('small');
                    state.textContent = `${(file.size / 1024).toLocaleString('es-CL', {maximumFractionDigits: 1})} KB · Pendiente de guardar`;
                    details.append(name, state);
                    const actions = document.createElement('div');
                    actions.className = 'annex-buttons';
                    const view = makeButton('Ver');
                    const url = URL.createObjectURL(new Blob([file], {type:'application/pdf'}));
                    view.dataset.previewPdf = url;
                    const remove = makeButton('Quitar');
                    remove.addEventListener('click', () => {
                        pending.delete(key);
                        URL.revokeObjectURL(url);
                        row.remove();
                        sync();
                        add.focus();
                    });
                    actions.append(view, remove);
                    row.append(details, actions);
                    list.append(row);
                    pending.set(key, {file});
                }
                sync();
                errors.textContent = messages.join('\n');
            };
            add.hidden = false;
            add.addEventListener('click', () => picker.click());
            picker.addEventListener('change', () => {
                addFiles(picker.files);
                picker.value = '';
            });
            drop.addEventListener('dragover', (event) => {
                event.preventDefault();
                drop.classList.add('is-dragging');
            });
            drop.addEventListener('dragleave', (event) => {
                if (!drop.contains(event.relatedTarget)) drop.classList.remove('is-dragging');
            });
            drop.addEventListener('drop', (event) => {
                event.preventDefault();
                drop.classList.remove('is-dragging');
                addFiles(event.dataTransfer.files);
            });
            list.querySelectorAll('[data-remove-annex]').forEach((button) => {
                button.hidden = false;
                const row = button.closest('li');
                const removal = row.querySelector('input');
                const state = row.querySelector('[data-annex-state]');
                const view = row.querySelector('[data-preview-pdf]');
                button.addEventListener('click', () => {
                    const marked = removal.disabled;
                    removal.disabled = !marked;
                    view.hidden = marked;
                    state.textContent = marked ? 'Se quitará al guardar' : 'Guardado';
                    button.textContent = marked ? 'Deshacer' : 'Quitar';
                });
            });
        })();
    </script>
    <script>
        const boletaZones = <?php echo json_encode(getBoletaTemplate($pdo)['zones'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        if (document.getElementById('wizardActivitiesForm') || document.getElementById('wizardManualBoletaForm')) {
            import('./assets/boleta-pdf.mjs?v=total-honorarios-fila').then(module => module.warmBoletaOcr()).catch(() => {});
        }
        const boletaReadingDialog = document.getElementById('boletaReadingDialog');
        let activeBoletaReading;
        boletaReadingDialog.addEventListener('close', () => {
            if (!boletaReadingDialog.open) activeBoletaReading?.abort();
        });
        document.querySelectorAll('input[type="file"][name="boleta_pdf"], input[type="file"][name="boleta_pdf_manual"]').forEach((input) => {
            const fields = Object.fromEntries(['boleta_number', 'boleta_date', 'boleta_amount'].map((name) => [name, input.form.elements.namedItem(name)]));
            if (Object.values(fields).some((field) => !field)) return;
            const feedback = document.createElement('small');
            feedback.setAttribute('role', 'status');
            input.after(feedback);
            let revision = 0;
            let reading;
            input.addEventListener('change', async () => {
                const currentRevision = ++revision;
                reading?.abort();
                const file = input.files[0];
                feedback.textContent = '';
                if (!file) return;
                const original = Object.fromEntries(Object.entries(fields).map(([name, field]) => [name, field.value]));
                reading = new AbortController();
                const signal = reading.signal;
                const controller = reading;
                activeBoletaReading?.abort();
                activeBoletaReading = controller;
                feedback.textContent = 'Leyendo datos de la boleta…';
                try {
                    if (typeof boletaReadingDialog.showModal === 'function' && !boletaReadingDialog.open) boletaReadingDialog.showModal();
                    const {readBoleta} = await import('./assets/boleta-pdf.mjs?v=total-honorarios-fila');
                    const data = await readBoleta(file, {signal, zones: boletaZones, onOcr: () => {
                        if (currentRevision === revision) feedback.textContent = 'Reconociendo la boleta con OCR en este navegador…';
                    }});
                    if (currentRevision !== revision || signal.aborted) return;
                    let filled = 0;
                    for (const [name, field] of Object.entries(fields)) {
                        if (data[name] != null && field.value === original[name]) {
                            field.value = String(data[name]);
                            filled++;
                        }
                    }
                    feedback.textContent = filled === 3 ? 'Datos extraídos. Revísalos antes de guardar.'
                        : 'Revisa los datos y completa manualmente los que falten. El PDF sigue adjunto.';
                } catch (error) {
                    if (currentRevision !== revision) return;
                    feedback.textContent = error.message === 'ocr-timeout'
                        ? 'El OCR tardó demasiado. Ingresa los datos manualmente; el PDF sigue adjunto.'
                        : error.message === 'ocr-assets'
                            ? 'No se pudo iniciar o ejecutar el OCR. Ingresa los datos manualmente; el PDF sigue adjunto.'
                            : 'No fue posible leer la boleta automáticamente. Ingresa los datos manualmente; el PDF sigue adjunto.';
                } finally {
                    if (signal.aborted && currentRevision === revision) feedback.textContent = 'Ingresa los datos manualmente; el PDF sigue adjunto.';
                    if (activeBoletaReading === controller) {
                        activeBoletaReading = undefined;
                        if (boletaReadingDialog.open) boletaReadingDialog.close();
                    }
                }
            });
        });
    </script>
    <script>
        const srcConvenio    = document.getElementById('srcConvenio');
        const srcManual      = document.getElementById('srcManual');
        const agreementSelect = document.getElementById('agreementSelect');
        const agreementWrap  = document.getElementById('agreementSelectWrap');
        const professionInput = document.querySelector('#reportForm input[name="profession_experience"]');
        const supervisionInput = document.getElementById('supervisionInput');
        const programInput   = document.getElementById('programInput');
        const decreeInput    = document.getElementById('decreeInput');
        const startInput     = document.getElementById('startInput');
        const endInput       = document.getElementById('endInput');
        const installmentInput = document.getElementById('installmentInput');
        const createCard = document.getElementById('createReportCard');
        const createChoiceModal = document.getElementById('createChoiceModal');
        const openCreateChoiceBtn = document.getElementById('openCreateChoiceBtn');
        const closeCreateChoiceModal = document.getElementById('closeCreateChoiceModal');
        const choiceCards = document.querySelectorAll('[data-create-source]');
        const openAgreementStepButton = document.querySelector('[data-open-agreement-step]');
        const createTypeStep = document.getElementById('createTypeStep');
        const createAgreementStep = document.getElementById('createAgreementStep');
        const cancelAgreementChoiceButton = document.getElementById('cancelAgreementChoiceBtn');
        const agreementChoiceButtons = document.querySelectorAll('[data-select-agreement]');
        const createChoiceTitle = document.getElementById('createChoiceTitle');
        const createChoiceDescription = createChoiceTitle ? createChoiceTitle.nextElementSibling : null;
        const createWizardProgress = document.getElementById('createWizardProgress');
        const createReportButtonText = document.getElementById('createReportButtonText');
        const createWizardStepTwoTitle = document.getElementById('createWizardStepTwoTitle');
        const createWizardStepTwoSubtitle = document.getElementById('createWizardStepTwoSubtitle');
        const createWizardStepFourTitle = document.getElementById('createWizardStepFourTitle');
        const createWizardStepFourSubtitle = document.getElementById('createWizardStepFourSubtitle');
        const createReportNextStepNote = document.getElementById('createReportNextStepNote');
        const manualCreateBoletaFields = document.querySelectorAll('.manual-create-boleta-field');
        const manualPdfPanel = document.getElementById('manualPdfPanel');
        const manualProfileFields = document.getElementById('manualProfileFields');
        const saveProfileRecords = document.getElementById('saveProfileRecords');
        const reportPdfManual = document.getElementById('reportPdfManual');
        const agreementPdfManual = document.getElementById('agreementPdfManual');
        const decreePdfManual = document.getElementById('decreePdfManual');
        const boletaPdfManual = document.getElementById('boletaPdfManual');
        const boletaNumberInput = document.getElementById('boletaNumberInput');
        const boletaDateInput = document.getElementById('boletaDateInput');
        const createSourcePill = document.getElementById('createSourcePill');
        const agreementNumberManual = document.getElementById('agreementNumberManual');
        const agreementDateManual = document.getElementById('agreementDateManual');
        const installmentsTotalManual = document.getElementById('installmentsTotalManual');
        const decreeDateManual = document.getElementById('decreeDateManual');
        const saveManualProfileRecordsStep2 = document.getElementById('saveManualProfileRecordsStep2');
        const manualProfileFieldsStep2 = document.getElementById('manualProfileFieldsStep2');
        const reportsListCard = document.getElementById('reportsListCard');
        const reportActivitiesCard = document.getElementById('reportActivitiesCard');

        function applyAgreementData(useSuggestions = false) {
            const opt = agreementSelect.options[agreementSelect.selectedIndex];
            if (!opt || !opt.value) return;
            const agreementIdField = document.getElementById('selectedAgreementId');
            const agreementChanged = agreementIdField.value !== opt.value;
            agreementIdField.value = opt.value;
            if (professionInput) professionInput.value = (opt.dataset.profession || '').trim() || professionInput.defaultValue;
            programInput.value = opt.dataset.program || '';
            decreeInput.value = opt.dataset.decree || '';
            startInput.value = opt.dataset.start || '';
            endInput.value = opt.dataset.end || '';
            const total = Number(opt.dataset.installments || 0);
            const monthly = Number(opt.dataset.monthlyCount || 0);
            const isMilestone = monthly > 0 && total > 0 && total !== monthly;
            const showDates = isMilestone && total > 1;
            document.getElementById('activityPaymentPeriod').hidden = !isMilestone;
            document.getElementById('activitySinglePayment').hidden = total !== 1;
            document.getElementById('activityPaymentInputs').hidden = !showDates;
            for (const id of ['activityFromMonth', 'activityUntilMonth']) {
                const input = document.getElementById(id);
                input.disabled = !showDates;
                input.required = showDates;
                input.min = (opt.dataset.start || '').slice(0, 7);
                input.max = (opt.dataset.end || '').slice(0, 7);
                if (agreementChanged) input.value = '';
            }
            if (installmentInput) {
                const installmentsTotal = Number(opt.dataset.installments || 0);
                const nextInstallment = Number(opt.dataset.nextInstallment || 1);
                if (installmentsTotal > 0) installmentInput.max = String(installmentsTotal);
                else installmentInput.removeAttribute('max');
                if (useSuggestions) installmentInput.value = installmentsTotal > 0 && nextInstallment > installmentsTotal ? '' : String(nextInstallment);
            }
            if (useSuggestions) {
                const suggested = Number(opt.dataset.suggestedPeriod);
                const month = document.getElementById('createReportMonth');
                const year = month?.form?.elements.namedItem('report_year');
                if (month && year && suggested > 0) {
                    month.value = String(suggested % 100);
                    year.value = String(Math.floor(suggested / 100));
                }
            }
        }

        function setCreateSource(source) {
            const isManual = source === 'MANUAL';
            srcManual.checked = isManual;
            srcConvenio.checked = !isManual;
            agreementWrap.style.display = isManual ? 'none' : 'flex';
            manualPdfPanel.classList.remove('is-visible');
            manualPdfPanel.style.display = 'none';
            reportPdfManual.required = false;
            if (boletaNumberInput) boletaNumberInput.required = false;
            if (boletaDateInput) boletaDateInput.required = false;
            if (installmentInput) installmentInput.required = !isManual;
            if (!isManual && manualProfileFields) {
                manualProfileFields.style.display = 'none';
            }
            if (createSourcePill) {
                createSourcePill.textContent = isManual ? 'Modalidad: Manual con PDF' : 'Modalidad: Convenio almacenado';
            }
            if (createWizardProgress) createWizardProgress.style.display = 'grid';
            if (createReportButtonText) createReportButtonText.textContent = 'Guardar y continuar';
            if (createWizardStepTwoTitle) createWizardStepTwoTitle.textContent = isManual ? 'Adjuntar documentos' : 'Actividades y boleta';
            if (createWizardStepTwoSubtitle) createWizardStepTwoSubtitle.textContent = isManual ? 'Informe, decreto, convenio y boleta' : 'Funciones y respaldo';
            if (createWizardStepFourTitle) createWizardStepFourTitle.textContent = <?php echo $reportSgdEnabled ? 'true' : 'false'; ?> ? (isManual ? 'Enviar al director' : 'Firmar y enviar') : 'Imprimir';
            if (createWizardStepFourSubtitle) createWizardStepFourSubtitle.textContent = <?php echo $reportSgdEnabled ? 'true' : 'false'; ?> ? (isManual ? 'El informe ya está firmado' : 'Envío al director') : 'Informe y certificado';
            if (createReportNextStepNote) {
                createReportNextStepNote.lastChild.textContent = isManual
                    ? ' El informe se guardará como borrador. Los cuatro documentos se adjuntan en la etapa siguiente.'
                    : ' El informe se guardará como borrador. Las actividades se completan en la etapa siguiente.';
            }
            manualCreateBoletaFields.forEach(function (field) {
                field.style.display = 'none';
            });
            if (!isManual) {
                applyAgreementData();
            }
            toggleManualProfileFields();
        }

        function toggleManualProfileFields() {
            const isManual = srcManual.checked;
            const saveProfile = !!(saveProfileRecords && saveProfileRecords.checked);
            if (!manualProfileFields) {
                return;
            }

            manualProfileFields.style.display = isManual && saveProfile ? 'grid' : 'none';
            if (agreementPdfManual) agreementPdfManual.required = isManual && saveProfile;
            if (decreePdfManual) decreePdfManual.required = isManual && saveProfile;
            if (boletaPdfManual) boletaPdfManual.required = false;
            if (agreementNumberManual) agreementNumberManual.required = isManual && saveProfile;
            if (agreementDateManual) agreementDateManual.required = isManual && saveProfile;
            if (installmentsTotalManual) installmentsTotalManual.required = isManual && saveProfile;
            if (decreeDateManual) decreeDateManual.required = isManual && saveProfile;
            if (decreeInput) decreeInput.required = isManual && saveProfile;
        }

        function toggleSource() {
            const isManual = srcManual.checked;
            setCreateSource(isManual ? 'MANUAL' : 'CONVENIO');
        }

        srcConvenio.addEventListener('change', toggleSource);
        srcManual.addEventListener('change', toggleSource);
        agreementSelect.addEventListener('change', () => applyAgreementData(true));
        installmentInput?.addEventListener('beforeinput', event => {
            if (event.data && /[^0-9]/.test(event.data)) event.preventDefault();
        });
        if (saveProfileRecords) {
            saveProfileRecords.addEventListener('change', toggleManualProfileFields);
        }
        if (saveManualProfileRecordsStep2 && manualProfileFieldsStep2) {
            saveManualProfileRecordsStep2.addEventListener('change', function () {
                manualProfileFieldsStep2.style.display = saveManualProfileRecordsStep2.checked ? 'block' : 'none';
                manualProfileFieldsStep2.querySelectorAll('input[name]').forEach(function (input) {
                    input.required = saveManualProfileRecordsStep2.checked;
                });
            });
        }
        toggleSource();
        toggleManualProfileFields();
    </script>
<script>
        document.addEventListener('DOMContentLoaded', function () {
            const cancelButton = document.getElementById('cancelCreateReportBtn');
            const confirmRemoveManualRow = function () {
                if (typeof window.Swal === 'undefined') {
                    return Promise.resolve(window.confirm('Se eliminará esta función con sus actividades. ¿Deseas continuar?'));
                }

                return window.Swal.fire({
                    title: '¿Eliminar función?',
                    text: 'Se borrará esta función junto con las actividades asociadas en esta vista.',
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonText: 'Sí, borrar',
                    cancelButtonText: 'Cancelar',
                    confirmButtonColor: '#b42318',
                    cancelButtonColor: '#086374',
                    reverseButtons: true,
                    focusCancel: true,
                    background: '#ffffff',
                    color: '#1e3a5f'
                }).then(function (result) {
                    return result.isConfirmed;
                });
            };

            document.querySelectorAll('[data-delete-pdf-form]').forEach(function (form) {
                form.addEventListener('submit', function (event) {
                    if (!window.confirm('¿Deseas borrar el PDF cargado? Podrás seleccionar uno nuevo después.')) {
                        event.preventDefault();
                    }
                });
            });

            document.querySelectorAll('[data-delete-report-form]').forEach(function (form) {
                form.addEventListener('submit', function (event) {
                    event.preventDefault();

                    if (typeof window.Swal === 'undefined') {
                        if (window.confirm('¿Deseas borrar este informe? Se eliminarán sus actividades, archivos y solicitudes de firma.')) {
                            HTMLFormElement.prototype.submit.call(form);
                        }
                        return;
                    }

                    window.Swal.fire({
                        title: '¿Borrar informe?',
                        text: 'Se eliminarán el informe, sus actividades, archivos y solicitudes de firma. Esta acción no se puede deshacer.',
                        icon: 'warning',
                        showCancelButton: true,
                        confirmButtonText: 'Sí, borrar informe',
                        cancelButtonText: 'Cancelar',
                        confirmButtonColor: '#b42318',
                        cancelButtonColor: '#086374',
                        reverseButtons: true,
                        focusCancel: true,
                        background: '#ffffff',
                        color: '#1e3a5f'
                    }).then(function (result) {
                        if (!result.isConfirmed) return;

                        window.Swal.fire({
                            title: 'Eliminando informe',
                            text: 'Espere un momento.',
                            allowOutsideClick: false,
                            allowEscapeKey: false,
                            showConfirmButton: false,
                            didOpen: function () {
                                window.Swal.showLoading();
                            }
                        });
                        HTMLFormElement.prototype.submit.call(form);
                    });
                });
            });
            const pdfPreviewModal = document.getElementById('pdfPreviewModal');
            const pdfPreviewFrame = document.getElementById('pdfPreviewFrame');
            const closePdfPreviewModalButton = document.getElementById('closePdfPreviewModal');
            const pdfPreviewFooter = document.getElementById('pdfPreviewFooter');
            const previewSignForm = document.getElementById('previewSignForm');
            const previewSignReportId = document.getElementById('previewSignReportId');
            const pdfTitle = document.getElementById('pdfPreviewTitle');
            const pdfDocumentNav = document.getElementById('pdfDocumentNav');
            const pdfDocumentNavList = document.getElementById('pdfDocumentNavList');
            const downloadAllDocuments = document.getElementById('downloadAllDocuments');
            const downloadAllDocumentsPdf = document.getElementById('downloadAllDocumentsPdf');
            const downloadAllDocumentsStatus = document.getElementById('downloadAllDocumentsStatus');
            const pdfDocumentPrevious = document.getElementById('pdfDocumentPrevious');
            const pdfDocumentNext = document.getElementById('pdfDocumentNext');
            const reviewDocumentButtons = Array.from(document.querySelectorAll('[data-review-document]'));
            let activePreviewDocuments = [];
            let reviewDocumentIndex = -1;
            let previewOpener = null;
            let draftPreviewUrl = '';
            let billPreviewUrl = '';
            let printPackageUrl = '';
            const printPackageDownload = document.getElementById('downloadPrintPackage');
            const certificateSubstitute = document.getElementById('certificateSubstitute');
            if (certificateSubstitute) {
                const key = 'honorarios:certificate-substitute:' + certificateSubstitute.dataset.reportId;
                try {
                    const saved = sessionStorage.getItem(key);
                    if (Array.from(certificateSubstitute.options).some(option => option.value === saved)) certificateSubstitute.value = saved;
                } catch {}
                certificateSubstitute.addEventListener('change', () => {
                    try { sessionStorage.setItem(key, certificateSubstitute.value); } catch {}
                });
            }
            const withCertificateSigner = (url) => {
                if (!certificateSubstitute?.value || !url) return url;
                const target = new URL(url, window.location.href);
                if (target.searchParams.get('action') !== 'preview_payment_certificate') return url;
                target.searchParams.set('certificate_substitute', certificateSubstitute.value);
                return target.href;
            };

            const selectReviewDocument = function (index) {
                const source = activePreviewDocuments[index];
                if (!source) return;
                reviewDocumentIndex = index;
                pdfPreviewFrame.src = withCertificateSigner(source.url);
                pdfTitle.textContent = source.title;
                pdfPreviewFrame.title = 'Vista previa: ' + source.title;
                Array.from(pdfDocumentNavList.children).forEach((item, itemIndex) => {
                    if (itemIndex === index) item.setAttribute('aria-current', 'true');
                    else item.removeAttribute('aria-current');
                });
                pdfDocumentPrevious.disabled = index === 0;
                pdfDocumentNext.disabled = index === activePreviewDocuments.length - 1;
            };
            const renderPreviewNav = function (documents) {
                activePreviewDocuments = documents;
                pdfDocumentNavList.replaceChildren();
                documents.forEach((source, index) => {
                    const item = document.createElement('button');
                    item.type = 'button';
                    item.className = 'btn btn-ghost btn-sm';
                    item.textContent = source.title;
                    item.addEventListener('click', () => selectReviewDocument(index));
                    pdfDocumentNavList.append(item);
                });
            };
            pdfDocumentPrevious.addEventListener('click', () => selectReviewDocument(reviewDocumentIndex - 1));
            pdfDocumentNext.addEventListener('click', () => selectReviewDocument(reviewDocumentIndex + 1));

            const closePdfPreview = function () {
                if (!pdfPreviewModal) return;
                pdfPreviewModal.style.display = 'none';
                pdfPreviewModal.setAttribute('aria-hidden', 'true');
                if (pdfPreviewFrame) pdfPreviewFrame.removeAttribute('src');
                if (billPreviewUrl) { URL.revokeObjectURL(billPreviewUrl); billPreviewUrl = ''; }
                if (draftPreviewUrl) {
                    URL.revokeObjectURL(draftPreviewUrl);
                    draftPreviewUrl = '';
                }
                if (printPackageUrl) {
                    printPackageDownload.style.display = 'none';
                    printPackageDownload.removeAttribute('href');
                    // Allow a just-started download to read the blob after closing the visor.
                    const completedUrl = printPackageUrl;
                    printPackageUrl = '';
                    setTimeout(() => URL.revokeObjectURL(completedUrl), 1500);
                }
                if (pdfPreviewFooter) pdfPreviewFooter.classList.remove('is-visible');
                if (previewSignReportId) previewSignReportId.value = '';
                pdfDocumentNav.hidden = true;
                reviewDocumentIndex = -1;
                pdfTitle.textContent = 'Informe';
                pdfPreviewFrame.title = 'Vista previa del documento PDF';
                document.body.style.overflow = '';
                if (previewOpener) previewOpener.focus();
                previewOpener = null;
            };

            const openPdfPreview = function (button) {
                    if (!pdfPreviewModal || !pdfPreviewFrame) return;
                    previewOpener = button;
                    const signed = button.dataset.signedDocuments;
                    downloadAllDocuments.hidden = !signed;
                    downloadAllDocumentsPdf.hidden = !signed;
                    if (!downloadAllDocuments.disabled) downloadAllDocumentsStatus.textContent = '';
                    const reviewIndex = signed ? 0 : reviewDocumentButtons.indexOf(button);
                    if (reviewIndex >= 0) renderPreviewNav(signed ? JSON.parse(signed) : reviewDocumentButtons.map(source => ({
                        title: source.dataset.reviewDocument, url: source.dataset.previewPdf,
                    })));
                    pdfDocumentNav.hidden = reviewIndex < 0;
                    if (reviewIndex >= 0) selectReviewDocument(reviewIndex);
                    else pdfPreviewFrame.src = button.dataset.previewPdf || '';
                    const signReportId = button.dataset.previewSignReport || '';
                    if (previewSignReportId) previewSignReportId.value = signReportId;
                    if (previewSignForm) previewSignForm.dataset.missingBoleta = button.dataset.missingBoleta || '';
                    if (pdfPreviewFooter) pdfPreviewFooter.classList.toggle('is-visible', signReportId !== '');
                    pdfPreviewModal.style.display = 'flex';
                    pdfPreviewModal.setAttribute('aria-hidden', 'false');
                    document.body.style.overflow = 'hidden';
                    if (reviewIndex >= 0) pdfDocumentNavList.children[reviewIndex].focus();
            };
            const downloadDocumentPackage = async (format) => {
                if (downloadAllDocuments.hidden || downloadAllDocuments.disabled || !previewOpener?.dataset.signedDocuments) return;
                const documents = activePreviewDocuments.slice();
                const reportId = previewOpener.dataset.documentReport;
                downloadAllDocuments.disabled = true;
                downloadAllDocumentsPdf.disabled = true;
                try {
                    const readDocument = async ({url, title}, remaining) => {
                        downloadAllDocumentsStatus.textContent = 'Descargando: ' + title + '…';
                        const response = await fetch(url, {cache: 'no-store', credentials: 'same-origin'});
                        if (!response.ok || !response.headers.get('Content-Type')?.includes('application/pdf')) {
                            throw new Error('No se pudo descargar: ' + title + '.');
                        }
                        if (Number(response.headers.get('Content-Length')) > remaining) throw new Error('La descarga supera los 256 MB.');
                        return response.arrayBuffer();
                    };
                    const filename = 'Documentos_informe_' + reportId + '.' + format;
                    let file;
                    if (format === 'pdf') {
                        if (!window.PDFLib) throw new Error('No se pudo cargar la herramienta para unir PDF.');
                        let remaining = 256 * 1024 * 1024;
                        const bytes = await mergePrintDocuments(documents.map(doc => ({...doc, name: doc.title})), filename, window.PDFLib, async doc => {
                            const original = await readDocument(doc, remaining);
                            remaining -= original.byteLength;
                            if (remaining < 0) throw new Error('Los documentos superan los 256 MB.');
                            return original;
                        }, name => { downloadAllDocumentsStatus.textContent = 'Preparando copia imprimible: ' + name + '…'; });
                        file = new Blob([bytes], {type: 'application/pdf'});
                    } else {
                        const {buildDocumentZip} = await import('./assets/document-zip.mjs');
                        file = await buildDocumentZip(documents, readDocument);
                    }
                    const url = URL.createObjectURL(file);
                    const link = document.createElement('a');
                    link.href = url;
                    link.download = filename;
                    document.body.append(link);
                    link.click();
                    link.remove();
                    setTimeout(() => URL.revokeObjectURL(url), 30000);
                    downloadAllDocumentsStatus.textContent = format === 'pdf' ? 'PDF unificado listo. Usa el ZIP para verificar firmas digitales.' : 'Archivo ZIP listo.';
                } catch (error) {
                    downloadAllDocumentsStatus.textContent = error.message || 'No se pudo preparar la descarga.';
                } finally {
                    downloadAllDocuments.disabled = false;
                    downloadAllDocumentsPdf.disabled = false;
                }
            };
            downloadAllDocuments.addEventListener('click', () => downloadDocumentPackage('zip'));
            downloadAllDocumentsPdf.addEventListener('click', () => downloadDocumentPackage('pdf'));
            const billInput = document.getElementById('wizard-boleta-pdf');
            const billPreview = document.getElementById('wizard-boleta-preview');
            if (billInput && billPreview) {
                const savedUrl = billPreview.dataset.savedUrl;
                const syncBillPreview = () => {
                    const file = billInput.files[0];
                    billPreview.hidden = file ? !/\.pdf$/i.test(file.name) : !savedUrl;
                };
                billInput.addEventListener('change', syncBillPreview);
                syncBillPreview();
                billPreview.addEventListener('click', () => {
                    const file = billInput.files[0];
                    if (file && !/\.pdf$/i.test(file.name)) return;
                    if (billPreviewUrl) URL.revokeObjectURL(billPreviewUrl);
                    billPreviewUrl = file ? URL.createObjectURL(new Blob([file], {type: 'application/pdf'})) : '';
                    if (!billPreviewUrl && !savedUrl) return;
                    billPreview.dataset.previewPdf = billPreviewUrl || savedUrl;
                    openPdfPreview(billPreview);
                    delete billPreview.dataset.previewPdf;
                    pdfTitle.textContent = 'Vista previa de la boleta';
                    pdfPreviewFrame.title = 'Vista previa de la boleta';
                    closePdfPreviewModalButton?.focus();
                });
            }
            document.addEventListener('click', function (event) {
                const button = event.target.closest('[data-preview-pdf], [data-signed-documents]');
                if (button) openPdfPreview(button);
            });

            const draftPreviewButton = document.getElementById('previewConvenioDraft');
            draftPreviewButton?.addEventListener('click', async () => {
                const form = draftPreviewButton.form;
                const params = new URLSearchParams();
                for (const name of ['boleta_number', 'boleta_date', 'boleta_amount', 'installment_number']) {
                    const input = form.elements.namedItem(name);
                    if (input) params.append(name, input.value);
                }
                form.querySelectorAll('textarea[name="activity_texts[]"]').forEach((input) => params.append(input.name, input.value));
                params.set('csrf', form.elements.namedItem('annex_csrf').value);
                draftPreviewButton.disabled = true;
                draftPreviewButton.textContent = 'Preparando vista previa…';
                try {
                    const response = await fetch('?action=preview_draft_pdf&report_id=' + encodeURIComponent(form.elements.namedItem('report_id').value), {method: 'POST', body: params});
                    if (!response.ok || !response.headers.get('Content-Type')?.includes('application/pdf')) throw new Error();
                    if (draftPreviewUrl) URL.revokeObjectURL(draftPreviewUrl);
                    draftPreviewUrl = URL.createObjectURL(await response.blob());
                    draftPreviewButton.dataset.previewPdf = draftPreviewUrl;
                    draftPreviewButton.disabled = false;
                    openPdfPreview(draftPreviewButton);
                    delete draftPreviewButton.dataset.previewPdf;
                    closePdfPreviewModalButton?.focus();
                } catch (error) {
                    const message = 'No se pudo generar la vista previa. Los datos del formulario no se han modificado.';
                    if (window.Swal) window.Swal.fire({icon: 'error', text: message});
                    else window.alert(message);
                } finally {
                    draftPreviewButton.disabled = false;
                    draftPreviewButton.textContent = 'Vista previa del informe';
                }
            });

            const mergePrintDocuments = async function (documents, filename, pdfLib, readDocument, onVisualCopy) {
                const merged = await pdfLib.PDFDocument.create();
                merged.setTitle(filename.replace(/\.pdf$/i, ''));
                for (const documentInfo of documents) {
                    const original = await readDocument(documentInfo);
                    let source;
                    try {
                        source = await pdfLib.PDFDocument.load(original);
                    } catch (error) {
                        if (error.name !== 'EncryptedPDFError' && !/is encrypted/i.test(error.message)) throw error;
                        onVisualCopy(documentInfo.name);
                        let renderer;
                        try { renderer = await import('./assets/print-pdf.mjs'); }
                        catch (loadError) { throw new Error('No se pudo cargar PDF.js para imprimir: ' + documentInfo.name + '.'); }
                        await renderer.appendVisualPrintPages(merged, original, documentInfo.name);
                        continue;
                    }
                    if (!source.getPageCount()) throw new Error('El documento no tiene páginas: ' + documentInfo.name + '.');
                    const pages = await merged.copyPages(source, source.getPageIndices());
                    pages.forEach((page) => merged.addPage(page));
                }
                return merged.save();
            };
            const printPackageButton = document.getElementById('openPrintPackage');
            printPackageButton?.addEventListener('click', async () => {
                const status = document.getElementById('printPackageStatus');
                if (!window.PDFLib) {
                    status.textContent = 'No se pudo cargar la herramienta para unir PDF.';
                    return;
                }
                printPackageButton.disabled = true;
                status.textContent = 'Preparando el expediente…';
                try {
                    const filename = printPackageButton.dataset.filename;
                    const documents = JSON.parse(printPackageButton.dataset.documents);
                    const bytes = await mergePrintDocuments(documents, filename, window.PDFLib, async ({name, url}) => {
                        status.textContent = 'Preparando: ' + name + '…';
                        const response = await fetch(withCertificateSigner(url), {cache: 'no-store'});
                        if (!response.ok || !response.headers.get('Content-Type')?.includes('application/pdf')) {
                            const detail = response.status === 422 ? (await response.text()).slice(0, 400) : '';
                            throw new Error('No se pudo abrir: ' + name + '.' + (detail ? ' ' + detail : ' Revisa que el PDF esté disponible.'));
                        }
                        return response.arrayBuffer();
                    }, name => { status.textContent = 'Preparando copia en el navegador: ' + name + '…'; });
                    if (printPackageUrl) URL.revokeObjectURL(printPackageUrl);
                    printPackageUrl = URL.createObjectURL(new Blob([bytes], {type: 'application/pdf'}));
                    printPackageButton.dataset.previewPdf = printPackageUrl;
                    openPdfPreview(printPackageButton);
                    delete printPackageButton.dataset.previewPdf;
                    pdfTitle.textContent = 'Expediente para imprimir';
                    pdfPreviewFrame.title = 'Vista previa del expediente para imprimir';
                    printPackageDownload.href = printPackageUrl;
                    printPackageDownload.download = filename;
                    printPackageDownload.style.display = '';
                    printPackageDownload.focus();
                    status.textContent = '';
                } catch (error) {
                    status.textContent = error.message || 'No se pudo preparar el expediente.';
                } finally {
                    printPackageButton.disabled = false;
                }
            });

            let manualBundleObjectUrl = '';
            document.querySelectorAll('[data-preview-manual-bundle]').forEach(function (button) {
                button.addEventListener('click', async function () {
                    const reportId = button.dataset.previewManualBundle || '';
                    if (!reportId || !pdfPreviewModal || !pdfPreviewFrame || typeof window.PDFLib === 'undefined') return;
                    const manualDocuments = ['REPORT', 'BOLETA', 'DECREE', 'AGREEMENT'];
                    if (typeof window.Swal !== 'undefined') {
                        window.Swal.fire({
                            title: 'Agrupando documentos',
                            text: 'Preparando informe, decreto, convenio y boleta.',
                            allowOutsideClick: false,
                            allowEscapeKey: false,
                            showConfirmButton: false,
                            didOpen: function () { window.Swal.showLoading(); }
                        });
                    }
                    try {
                        const responses = await Promise.all(manualDocuments.map(function (type) {
                            return fetch('informe_mensual.php?action=view_document_pdf&report_id=' + encodeURIComponent(reportId) + '&type=' + type);
                        }));
                        if (responses.some(function (response) { return !response.ok; })) {
                            throw new Error('No fue posible cargar todos los documentos.');
                        }
                        const mergedPdf = await PDFLib.PDFDocument.create();
                        for (const response of responses) {
                            const sourcePdf = await PDFLib.PDFDocument.load(await response.arrayBuffer());
                            const copiedPages = await mergedPdf.copyPages(sourcePdf, sourcePdf.getPageIndices());
                            copiedPages.forEach(function (page) { mergedPdf.addPage(page); });
                        }
                        const mergedBytes = await mergedPdf.save();
                        if (manualBundleObjectUrl) URL.revokeObjectURL(manualBundleObjectUrl);
                        manualBundleObjectUrl = URL.createObjectURL(new Blob([mergedBytes], {type: 'application/pdf'}));
                        pdfPreviewFrame.src = manualBundleObjectUrl;
                        if (pdfPreviewFooter) pdfPreviewFooter.classList.remove('is-visible');
                        pdfPreviewModal.style.display = 'flex';
                        pdfPreviewModal.setAttribute('aria-hidden', 'false');
                        document.body.style.overflow = 'hidden';
                        if (typeof window.Swal !== 'undefined') window.Swal.close();
                    } catch (error) {
                        if (typeof window.Swal !== 'undefined') {
                            window.Swal.fire({title:'No fue posible agrupar',text:error.message || 'Revisa los documentos adjuntos.',icon:'error',confirmButtonText:'Entendido'});
                        } else {
                            window.alert(error.message || 'No fue posible agrupar los documentos.');
                        }
                    }
                });
            });

            const submitSignatureRequest = function (form) {
                const missingBoleta = (form.dataset.missingBoleta || '').trim();
                if (missingBoleta !== '') {
                    const warningText = 'Antes de firmar debes completar: ' + missingBoleta + '. Guarda nuevamente el informe y luego intenta firmar.';
                    if (typeof window.Swal !== 'undefined') {
                        window.Swal.fire({
                            title: 'Faltan antecedentes de la boleta',
                            text: warningText,
                            icon: 'warning',
                            confirmButtonText: 'Entendido',
                            confirmButtonColor: '#086374'
                        });
                    } else {
                        window.alert(warningText);
                    }
                    return;
                }

                const sendRequest = function () {
                    if (typeof window.Swal !== 'undefined') {
                        window.Swal.fire({
                            title: 'Enviando informe a firma',
                            text: 'Espere un momento mientras enviamos el correo.',
                            allowOutsideClick: false,
                            allowEscapeKey: false,
                            showConfirmButton: false,
                            didOpen: function () {
                                window.Swal.showLoading();
                            }
                        });
                        window.setTimeout(function () {
                            HTMLFormElement.prototype.submit.call(form);
                        }, 150);
                        return;
                    }

                    form.querySelectorAll('button[type="submit"]').forEach(function (button) {
                        button.disabled = true;
                        button.textContent = 'Enviando informe a firma';
                    });
                    HTMLFormElement.prototype.submit.call(form);
                };

                if (typeof window.Swal === 'undefined') {
                    if (window.confirm('¿Está seguro que desea enviar el informe a firma?\n\nLo recibirá en su correo para firmar.')) {
                        sendRequest();
                    }
                    return;
                }

                window.Swal.fire({
                    title: '¿Está seguro que desea enviar el informe a firma?',
                    text: 'Lo recibirá en su correo para firmar.',
                    icon: 'question',
                    showCancelButton: true,
                    confirmButtonText: 'Firmar',
                    cancelButtonText: 'Cancelar',
                    confirmButtonColor: '#086374',
                    cancelButtonColor: '#64748b',
                    reverseButtons: true,
                    focusCancel: true
                }).then(function (result) {
                    if (result.isConfirmed) {
                        sendRequest();
                    }
                });
            };

            document.querySelectorAll('[data-signature-request-form]').forEach(function (form) {
                form.addEventListener('submit', function (event) {
                    event.preventDefault();
                    submitSignatureRequest(form);
                });
            });


            document.querySelectorAll('[data-send-signature-report]').forEach(function (button) {
                button.addEventListener('click', function () {
                    if (!previewSignForm || !previewSignReportId) return;
                    previewSignReportId.value = button.dataset.sendSignatureReport || '';
                    previewSignForm.dataset.missingBoleta = button.dataset.missingBoleta || '';
                    submitSignatureRequest(previewSignForm);
                });
            });
            let bundleObjectUrl = '';
            document.querySelectorAll('[data-print-bundle]').forEach(function (button) {
                button.addEventListener('click', async function () {
                    const reportId = button.dataset.printBundle || '';
                    if (!reportId || typeof window.PDFLib === 'undefined') return;
                    const documents = [
                        ['REPORT', 'informe'], ['BOLETA', 'boleta'], ['CERTIFICATE', 'certificado'], ['DECREE', 'decreto'], ['AGREEMENT', 'convenio']
                    ];
                    if (typeof window.Swal !== 'undefined') window.Swal.fire({title:'Preparando expediente',text:'Uniendo informe, boleta, certificado, decreto y convenio.',allowOutsideClick:false,allowEscapeKey:false,showConfirmButton:false,didOpen:function(){window.Swal.showLoading();}});
                    try {
                        const responses = await Promise.all(documents.map(function (documentInfo) {
                            return fetch('informe_mensual.php?action=view_document_pdf&report_id=' + encodeURIComponent(reportId) + '&type=' + documentInfo[0]);
                        }));
                        const missing = responses.map(function (response,index) { return response.ok ? '' : documents[index][1]; }).filter(Boolean);
                        if (missing.length) throw new Error('No se puede completar el expediente. Faltan: ' + missing.join(', ') + '.');
                        const merged = await PDFLib.PDFDocument.create();
                        for (let index=0; index<responses.length; index++) {
                            const source = await PDFLib.PDFDocument.load(await responses[index].arrayBuffer());
                            const pages = await merged.copyPages(source, source.getPageIndices());
                            pages.forEach(function (page) { merged.addPage(page); });
                        }
                        const mergedBytes = await merged.save();
                        if (bundleObjectUrl) URL.revokeObjectURL(bundleObjectUrl);
                        bundleObjectUrl = URL.createObjectURL(new Blob([mergedBytes], {type:'application/pdf'}));
                        if (typeof window.Swal !== 'undefined') window.Swal.close();
                        if (pdfPreviewModal && pdfPreviewFrame) {
                            pdfPreviewFrame.src = bundleObjectUrl;
                            pdfPreviewModal.style.display = 'flex';
                            pdfPreviewModal.setAttribute('aria-hidden','false');
                            document.body.style.overflow='hidden';
                        } else {
                            window.open(bundleObjectUrl, '_blank', 'noopener');
                        }
                    } catch (bundleError) {
                        const message = bundleError.message || 'No fue posible unir los documentos.';
                        if (typeof window.Swal !== 'undefined') window.Swal.fire({title:'Expediente incompleto',text:message,icon:'warning',confirmButtonText:'Entendido',confirmButtonColor:'#086374'});
                        else window.alert(message);
                    }
                });
            });

            const sgdBusyButtons = new WeakSet();
            const readJsonResponse = async function (response) {
                let payload = {};
                try { payload = await response.json(); } catch (ignore) {}
                if (!response.ok || payload.ok === false) {
                    throw new Error(payload.message || ('El servidor respondió HTTP ' + response.status + '.'));
                }
                return payload;
            };

            document.querySelectorAll('[data-sgd-send]').forEach(function (button) {
                button.addEventListener('click', async function () {
                    if (sgdBusyButtons.has(button)) return;
                    sgdBusyButtons.add(button);
                    button.disabled = true;
                    const reportId = button.dataset.sgdSend || '';
                    const isManualSgd = button.dataset.sgdKind === 'manual';
                    try {
                        if (typeof window.Swal !== 'undefined') window.Swal.fire({title:'Consultando destinos autorizados',allowOutsideClick:false,allowEscapeKey:false,showConfirmButton:false,didOpen:function(){window.Swal.showLoading();}});
                        const catalog = await readJsonResponse(await fetch('informe_mensual.php?action=sgd_catalog&report_id=' + encodeURIComponent(reportId) + (isManualSgd ? '&kind=manual' : ''), {headers:{'Accept':'application/json'}}));
                        if (!Array.isArray(catalog.destinos) || catalog.destinos.length === 0) throw new Error('El SGD no devolvió destinos autorizados para esta integración.');

                        const content = document.createElement('div');
                        content.style.textAlign = 'left';
                        const mailboxLabel = document.createElement('label');
                        mailboxLabel.textContent = 'Buzón de destino';
                        mailboxLabel.style.display = 'block';
                        mailboxLabel.style.marginBottom = '12px';
                        const mailboxSelect = document.createElement('select');
                        mailboxSelect.className = 'swal2-select';
                        mailboxSelect.style.width = '100%'; mailboxSelect.style.margin = '6px 0 0';
                        mailboxLabel.appendChild(mailboxSelect);
                        const typeLabel = document.createElement('label');
                        typeLabel.textContent = 'Tipo de documento';
                        typeLabel.style.display = 'block'; typeLabel.style.marginBottom = '12px';
                        const typeSelect = document.createElement('select');
                        typeSelect.className = 'swal2-select';
                        typeSelect.style.width = '100%'; typeSelect.style.margin = '6px 0 0';
                        typeLabel.appendChild(typeSelect);
                        const matterLabel = document.createElement('label');
                        matterLabel.textContent = 'Materia (opcional)'; matterLabel.style.display = 'block';
                        const matterInput = document.createElement('input');
                        matterInput.className = 'swal2-input'; matterInput.maxLength = 255;
                        matterInput.style.width = '100%'; matterInput.style.margin = '6px 0 0';
                        matterLabel.appendChild(matterInput);
                        content.append(mailboxLabel, typeLabel, matterLabel);

                        const uniqueMailboxes = new Map();
                        catalog.destinos.forEach(function (item) { uniqueMailboxes.set(String(item.id_buzon), String(item.buzon)); });
                        uniqueMailboxes.forEach(function (name, id) { mailboxSelect.add(new Option(name, id)); });
                        const fillTypes = function () {
                            typeSelect.innerHTML = '';
                            catalog.destinos.filter(function (item) { return String(item.id_buzon) === mailboxSelect.value; })
                                .forEach(function (item) { typeSelect.add(new Option(String(item.tipo_documento), String(item.id_tipo_documento))); });
                        };
                        mailboxSelect.addEventListener('change', fillTypes);
                        if (catalog.envio) {
                            mailboxSelect.value = String(catalog.envio.id_buzon || '');
                            matterInput.value = String(catalog.envio.materia || '');
                        }
                        fillTypes();
                        if (catalog.envio) typeSelect.value = String(catalog.envio.id_tipo_documento || '');
                        const isRetry = !!catalog.envio;
                        if (isRetry) {
                            mailboxSelect.disabled = true; typeSelect.disabled = true; matterInput.disabled = true;
                        }

                        const result = await window.Swal.fire({
                            title: isRetry ? 'Reintentar envío a firma en SGD' : (isManualSgd ? 'Enviar al director en SGD' : 'Enviar a firma en SGD'),
                            text: isRetry ? 'Se reutilizarán exactamente la referencia, el PDF y los datos del intento anterior.' : 'Selecciona una combinación autorizada por el SGD.',
                            html: content, icon: 'question', showCancelButton: true,
                            confirmButtonText: isRetry ? 'Reintentar envío' : 'Enviar a firma', cancelButtonText: 'Cancelar',
                            confirmButtonColor:'#086374', cancelButtonColor:'#64748b', reverseButtons:true,
                            preConfirm: function () {
                                if (!mailboxSelect.value || !typeSelect.value) return window.Swal.showValidationMessage('Selecciona el buzón y el tipo de documento.');
                                return {id_buzon:mailboxSelect.value,id_tipo_documento:typeSelect.value,materia:matterInput.value.trim()};
                            }
                        });
                        if (!result.isConfirmed) return;
                        window.Swal.fire({title:isManualSgd ? 'Enviando informe al SGD' : 'Enviando certificado al SGD',text:'No cierres esta ventana. Se conservará una copia idéntica para cualquier reintento.',allowOutsideClick:false,allowEscapeKey:false,showConfirmButton:false,didOpen:function(){window.Swal.showLoading();}});
                        const form = new FormData();
                        form.set('action',isManualSgd ? 'send_manual_to_director' : 'send_certificate_sgd'); form.set('report_id',reportId);
                        form.set('id_buzon',result.value.id_buzon); form.set('id_tipo_documento',result.value.id_tipo_documento); form.set('materia',result.value.materia);
                        const sent = await readJsonResponse(await fetch('informe_mensual.php', {method:'POST',body:form,headers:{'Accept':'application/json'}}));
                        await window.Swal.fire({title:'Solicitud registrada',text:(sent.message || 'Por recibir en SGD · Firma solicitada') + (sent.id_documento ? ' (ID SGD: ' + sent.id_documento + ')' : ''),icon:'success',confirmButtonText:'Aceptar',confirmButtonColor:'#086374'});
                        if (isManualSgd) window.location.href = 'informe_mensual.php'; else window.location.reload();
                    } catch (sgdError) {
                        if (typeof window.Swal !== 'undefined') window.Swal.fire({title:'No fue posible enviar al SGD',text:sgdError.message || 'Revisa la configuración e inténtalo nuevamente.',icon:'error',confirmButtonText:'Entendido',confirmButtonColor:'#086374'});
                        else window.alert(sgdError.message || 'No fue posible enviar al SGD.');
                    } finally {
                        sgdBusyButtons.delete(button); button.disabled = false;
                    }
                });
            });

            document.querySelectorAll('[data-sgd-status]').forEach(function (button) {
                button.addEventListener('click', async function () {
                    if (sgdBusyButtons.has(button)) return;
                    sgdBusyButtons.add(button); button.disabled = true;
                    try {
                        if (typeof window.Swal !== 'undefined') window.Swal.fire({title:'Consultando estado en SGD',allowOutsideClick:false,allowEscapeKey:false,showConfirmButton:false,didOpen:function(){window.Swal.showLoading();}});
                        const data = await readJsonResponse(await fetch('informe_mensual.php?action=sgd_status&report_id=' + encodeURIComponent(button.dataset.sgdStatus || '') + (button.dataset.sgdKind === 'manual' ? '&kind=manual' : ''), {headers:{'Accept':'application/json'}}));
                        const content = document.createElement('div'); content.style.textAlign='left';
                        const id = document.createElement('p'); id.textContent='ID SGD: ' + String(data.id_documento || ''); content.appendChild(id);
                        const stage = document.createElement('p'); stage.append(document.createTextNode('Etapa de tramitación: '));
                        const strong = document.createElement('strong'); strong.textContent = data.etapa || 'Sin etapa informada'; stage.appendChild(strong); content.appendChild(stage);
                        const title = document.createElement('h4'); title.textContent='Estados por buzón'; content.appendChild(title);
                        if (!Array.isArray(data.bandejas) || data.bandejas.length === 0) {
                            const empty = document.createElement('p'); empty.textContent='El SGD no informó bandejas para este documento.'; content.appendChild(empty);
                        } else {
                            const list = document.createElement('ul');
                            data.bandejas.forEach(function (item) {
                                const row=document.createElement('li');
                                const name=item.buzon || item.nombre_buzon || item.nombre || ('Buzón ' + (item.id_buzon || ''));
                                const state=item.estado || item.etapa || item.status || 'Sin estado informado';
                                row.textContent=String(name) + ': ' + String(state); list.appendChild(row);
                            });
                            content.appendChild(list);
                        }
                        await window.Swal.fire({title:'Estado del documento',html:content,icon:'info',confirmButtonText:'Cerrar',confirmButtonColor:'#086374'});
                    } catch (sgdError) {
                        if (typeof window.Swal !== 'undefined') window.Swal.fire({title:'No fue posible consultar el SGD',text:sgdError.message || 'Inténtalo nuevamente.',icon:'error',confirmButtonText:'Entendido',confirmButtonColor:'#086374'});
                        else window.alert(sgdError.message || 'No fue posible consultar el SGD.');
                    } finally { sgdBusyButtons.delete(button); button.disabled=false; }
                });
            });
            if (closePdfPreviewModalButton) closePdfPreviewModalButton.addEventListener('click', closePdfPreview);
            if (pdfPreviewModal) {
                pdfPreviewModal.addEventListener('click', function (event) {
                    if (event.target === pdfPreviewModal) closePdfPreview();
                });
            }
            document.addEventListener('keydown', function (event) {
                if (event.key === 'Escape' && pdfPreviewModal && pdfPreviewModal.getAttribute('aria-hidden') === 'false') closePdfPreview();
            });
            document.querySelectorAll('[data-sign-pdf]').forEach(function (button) {
                button.addEventListener('click', function () {
                    if (typeof window.Swal !== 'undefined') {
                        window.Swal.fire({
                            title: 'Firma electrónica',
                            text: 'La integración para firmar el PDF estará disponible próximamente.',
                            icon: 'info',
                            confirmButtonText: 'Entendido',
                            confirmButtonColor: '#086374'
                        });
                        return;
                    }
                    window.alert('La integración para firmar el PDF estará disponible próximamente.');
                });
            });
            const openModal = function () {
                if (!createChoiceModal) {
                    return;
                }
                showAgreementStep();
                createChoiceModal.style.display = 'flex';
                createChoiceModal.setAttribute('aria-hidden', 'false');
                openCreateChoiceBtn.setAttribute('aria-expanded', 'true');
            };

            const closeModal = function () {
                if (!createChoiceModal) {
                    return;
                }
                createChoiceModal.style.display = 'none';
                createChoiceModal.setAttribute('aria-hidden', 'true');
                openCreateChoiceBtn.setAttribute('aria-expanded', String(createCard.classList.contains('is-visible')));
            };

            const showCreateTypeStep = function () {
                if (createTypeStep) createTypeStep.hidden = false;
                if (createAgreementStep) createAgreementStep.hidden = true;
                if (createChoiceTitle) createChoiceTitle.textContent = '¿Qué tipo de informe deseas crear?';
                if (createChoiceDescription) createChoiceDescription.textContent = 'Elige si el informe se relaciona a un convenio almacenado o si cargarás un PDF ya preparado.';
            };

            const showAgreementStep = function () {
                if (createTypeStep) createTypeStep.hidden = true;
                if (createAgreementStep) createAgreementStep.hidden = false;
                if (createChoiceTitle) createChoiceTitle.textContent = 'Selecciona un convenio';
                if (createChoiceDescription) createChoiceDescription.textContent = '¿Para qué convenio quieres crear el informe mensual de actividades? Al seleccionarlo, completaremos sus datos en la etapa 1.';
            };

            if (!openCreateChoiceBtn || !createChoiceModal || !createCard) {
                return;
            }

            const setVisible = function (visible) {
                createCard.classList.toggle('is-visible', visible);
                openCreateChoiceBtn.setAttribute('aria-expanded', String(visible));
                createCard.style.display = visible ? 'block' : 'none';
                if (reportsListCard) reportsListCard.style.display = visible ? 'none' : '';
                if (reportActivitiesCard) reportActivitiesCard.style.display = visible ? 'none' : '';
            };

            const chooseSource = function (source) {
                setCreateSource(source);
                setVisible(true);
                closeModal();
                window.location.hash = '#reportForm';
                if (source === 'MANUAL' && reportPdfManual) {
                    setTimeout(function () {
                        reportPdfManual.focus();
                    }, 50);
                }
            };

            if (createCard.classList.contains('is-visible')) {
                openCreateChoiceBtn.setAttribute('aria-expanded', 'true');
            }

            openCreateChoiceBtn.addEventListener('click', function (event) {
                event.preventDefault();
                openModal();
                (agreementChoiceButtons[0] || closeCreateChoiceModal)?.focus();
            });

            if (cancelButton) {
                cancelButton.addEventListener('click', function (event) {
                    event.preventDefault();
                    setVisible(false);
                });
            }

            if (closeCreateChoiceModal) {
                closeCreateChoiceModal.addEventListener('click', closeModal);
            }

            choiceCards.forEach(function (card) {
                card.addEventListener('click', function () {
                    chooseSource(card.dataset.createSource || 'CONVENIO');
                });
            });

            if (openAgreementStepButton) {
                openAgreementStepButton.addEventListener('click', showAgreementStep);
            }

            if (cancelAgreementChoiceButton) {
                cancelAgreementChoiceButton.addEventListener('click', () => {
                    closeModal();
                    openCreateChoiceBtn.focus();
                });
            }

            agreementChoiceButtons.forEach(function (button) {
                button.addEventListener('click', function () {
                    const agreementId = button.dataset.selectAgreement || '';
                    if (agreementSelect) {
                        agreementSelect.value = agreementId;
                        applyAgreementData(true);
                    }
                    chooseSource('CONVENIO');
                    document.getElementById('createReportMonth')?.focus();
                });
            });

            if (createChoiceModal) {
                createChoiceModal.addEventListener('click', function (event) {
                    if (event.target === createChoiceModal) {
                        closeModal();
                    }
                });
            }

            document.addEventListener('keydown', function (event) {
                if (event.key === 'Escape') {
                    closeModal();
                }
            });

            if (openCreateChoiceBtn) {
                openCreateChoiceBtn.setAttribute('aria-expanded', String(createCard.classList.contains('is-visible')));
            }

            const manualRowsWrap = document.getElementById('manualFunctionsActivitiesRows');
            const addManualRowButton = document.getElementById('addManualFunctionActivityRow');

            const updateManualLabels = function () {
                if (!manualRowsWrap) {
                    return;
                }
                const rows = manualRowsWrap.querySelectorAll('[data-manual-row]');
                rows.forEach(function (row, idx) {
                    const labels = row.querySelectorAll('label');
                    if (labels.length > 0) {
                        labels[0].textContent = 'Función ' + (idx + 1);
                    }
                    if (labels.length > 1) {
                        labels[1].textContent = 'Actividad de la función ' + (idx + 1);
                    }
                });
            };

            const bindManualRemoveButtons = function () {
                if (!manualRowsWrap) {
                    return;
                }
                manualRowsWrap.querySelectorAll('[data-remove-manual-row]').forEach(function (button) {
                    button.onclick = async function () {
                        const rows = manualRowsWrap.querySelectorAll('[data-manual-row]');
                        if (rows.length <= 1) {
                            return;
                        }
                        const confirmed = await confirmRemoveManualRow();
                        if (!confirmed) {
                            return;
                        }
                        const row = button.closest('[data-manual-row]');
                        if (row) {
                            row.remove();
                            updateManualLabels();
                        }
                    };
                });
            };

            if (manualRowsWrap && addManualRowButton) {
                addManualRowButton.addEventListener('click', function () {
                    const current = manualRowsWrap.querySelectorAll('[data-manual-row]').length;
                    const next = current + 1;
                    const wrapper = document.createElement('div');
                    wrapper.className = 'field';
                    wrapper.setAttribute('data-manual-row', '1');
                    wrapper.innerHTML =
                        '<div class="manual-row-header">' +
                        '<div class="field">' +
                        '<label>Función ' + next + '</label>' +
                        '<input name="manual_function_titles[]" placeholder="Ej: Función de coordinación territorial">' +
                        '</div>' +
                        '<button class="manual-row-remove" type="button" data-remove-manual-row title="Borrar esta función y sus actividades" aria-label="Borrar esta función y sus actividades">×</button>' +
                        '</div>' +
                        '<label style="margin-top:8px;">Actividad de la función ' + next + '</label>' +
                        '<textarea class="activity-textarea" name="manual_activity_texts[]" placeholder="Describe las actividades realizadas para esta función..."></textarea>';
                    manualRowsWrap.appendChild(wrapper);
                    bindManualRemoveButtons();
                    updateManualLabels();
                });
                bindManualRemoveButtons();
                updateManualLabels();
            }
        });
    </script>
    </body>
</html>









