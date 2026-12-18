<?php
declare(strict_types=1);
require_once __DIR__ . '/src/agreement_edit.php';

require_once __DIR__ . '/src/auth.php';
require_once __DIR__ . '/src/honorario_data.php';

$authUser = requireRole(ROLE_HONORARIO);
$dbUser = ensureHonorarioDbUser($authUser);
$pdo = db();
$supervisionDirections = $pdo->query('SELECT id, name FROM directions WHERE is_active = 1 ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
$selectedSupervisionDirectionId = (int) ($_POST['supervision_direction_id'] ?? $dbUser['direction_id'] ?? 0);

$success = isset($_GET['edited']) ? 'Convenio actualizado correctamente.' : '';
$error = '';
$showCreateAgreementForm = isset($_POST['create_agreement']) || isset($_POST['create_decree_inline']);
$_SESSION['inline_decree_csrf'] ??= bin2hex(random_bytes(32));
$inlineDecreeJson = isset($_POST['create_decree_inline']) && ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json';

function respondInlineDecree(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function resolveAgreementStatus(string $startDate, string $endDate): string
{
    try {
        $today = new DateTimeImmutable('today');
        $start = new DateTimeImmutable($startDate);
        $end = new DateTimeImmutable($endDate);
    } catch (Throwable $e) {
        return 'VIGENTE';
    }

    if ($today < $start) {
        return 'PENDIENTE_FIRMA';
    }

    if ($today > $end) {
        return 'NO_VIGENTE';
    }

    return 'VIGENTE';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (isset($_POST['create_decree_inline'])) {
            if (!hash_equals($_SESSION['inline_decree_csrf'], (string) ($_POST['inline_decree_csrf'] ?? ''))) {
                throw new RuntimeException('La sesión del formulario venció.');
            }
            $decreeNumber = trim((string) ($_POST['decree_number_inline'] ?? ''));
            $decreeDate = trim((string) ($_POST['decree_date_inline'] ?? ''));

            if ($decreeNumber === '' || $decreeDate === '') {
                throw new RuntimeException('Completa numero y fecha del decreto.');
            }

            $decreePdf = uploadPdf($_FILES['decree_pdf_inline'] ?? [], 'decrees/' . $dbUser['run']);

            $stmt = $pdo->prepare('INSERT INTO decrees (honorario_user_id, decree_number, decree_date, pdf_original_name, pdf_path, created_by_user_id)
                                   VALUES (:uid,:num,:dt,:pdfn,:pdfp,:actor)
                                   ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id), decree_date=VALUES(decree_date), pdf_original_name=COALESCE(VALUES(pdf_original_name), pdf_original_name), pdf_path=COALESCE(VALUES(pdf_path), pdf_path)');
            $stmt->execute([
                'uid' => $dbUser['id'],
                'num' => $decreeNumber,
                'dt' => $decreeDate,
                'pdfn' => $decreePdf['original_name'] ?? null,
                'pdfp' => $decreePdf['stored_path'] ?? null,
                'actor' => $dbUser['id'],
            ]);

            if ($inlineDecreeJson) {
                respondInlineDecree(['id' => (int) $pdo->lastInsertId(), 'label' => $decreeNumber . ' (' . $decreeDate . ')']);
            }
            $success = 'Decreto agregado desde modal.';
        }

        if (isset($_POST['create_agreement'])) {
            $agreementNumber = trim((string) ($_POST['agreement_number'] ?? ''));
            $agreementDate = trim((string) ($_POST['agreement_date'] ?? ''));
            $startDate = trim((string) ($_POST['start_date'] ?? ''));
            $endDate = trim((string) ($_POST['end_date'] ?? ''));
            $programItem = trim((string) ($_POST['program_item'] ?? ''));
            $professionExperience = trim((string) ($_POST['profession_experience'] ?? ''));
            $supervisionUnit = $supervisionDirections[$selectedSupervisionDirectionId] ?? '';
            if ($supervisionUnit === '') {
                throw new RuntimeException('Selecciona una dirección o unidad de supervisión habilitada.');
            }
            $decreeId = filter_var($_POST['decree_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($decreeId === false) {
                throw new RuntimeException('Selecciona o agrega el decreto aprobatorio antes de guardar el convenio.');
            }
            $ownDecree = $pdo->prepare('SELECT 1 FROM decrees WHERE id = ? AND honorario_user_id = ?');
            $ownDecree->execute([$decreeId, $dbUser['id']]);
            if (!$ownDecree->fetchColumn()) {
                throw new RuntimeException('Selecciona un decreto registrado en Mis decretos.');
            }

            $functionItems = $_POST['functions_items'] ?? [];
            $functionsList = [];
            if (is_array($functionItems)) {
                foreach ($functionItems as $item) {
                    $text = trim((string) $item);
                    if ($text !== '') {
                        $functionsList[] = $text;
                    }
                }
            }

            if (count($functionsList) === 0) {
                $functionsRaw = trim((string) ($_POST['functions_text'] ?? ''));
                $legacyLines = preg_split('/\r\n|\r|\n/', $functionsRaw) ?: [];
                foreach ($legacyLines as $line) {
                    $text = trim((string) $line);
                    if ($text !== '') {
                        $functionsList[] = $text;
                    }
                }
            }

            if ($agreementNumber === '' || $agreementDate === '' || $startDate === '' || $endDate === '' || $programItem === '' || $professionExperience === '' || $supervisionUnit === '') {
                throw new RuntimeException('Completa los campos obligatorios del convenio.');
            }

            foreach ([$startDate, $endDate] as $validityDate) {
                $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $validityDate);
                if ($parsedDate === false || $parsedDate->format('Y-m-d') !== $validityDate || (int) $parsedDate->format('Y') < 1000) {
                    throw new RuntimeException('Ingresa fechas de vigencia válidas.');
                }
            }
            if ($endDate < $startDate) {
                throw new RuntimeException('La fecha de fin de vigencia no puede ser anterior a la de inicio.');
            }
            $installments = ((int) substr($endDate, 0, 4) - (int) substr($startDate, 0, 4)) * 12
                + (int) substr($endDate, 5, 2) - (int) substr($startDate, 5, 2) + 1;
            $installmentsRaw = $_POST['installments_total'] ?? '';
            if ($installmentsRaw !== '') {
                $override = filter_var($installmentsRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
                if ($override === false) throw new RuntimeException('Ingresa un número entero positivo de cuotas o pagos.');
                $installments = $override;
            }
            $status = resolveAgreementStatus($startDate, $endDate);

            $duplicate = $pdo->prepare('SELECT id FROM agreements WHERE honorario_user_id=? AND agreement_number=?');
            $duplicate->execute([$dbUser['id'], $agreementNumber]);
            if ($duplicate->fetchColumn()) throw new RuntimeException('Ya existe un convenio con ese nombre.');
            $agreementPdf = uploadPdf($_FILES['agreement_pdf'] ?? [], 'agreements/' . $dbUser['run']);
            if ($agreementPdf === null) {
                throw new RuntimeException('Adjunta el PDF del convenio firmado antes de guardar.');
            }

            $stmt = $pdo->prepare('INSERT INTO agreements (
                    honorario_user_id, agreement_number, agreement_date, start_date, end_date, installments_total,
                        program_item, profession_experience, supervision_unit, decree_id, pdf_original_name, pdf_path, status, created_by_user_id
                ) VALUES (
                        :uid, :num, :ad, :sd, :ed, :ins, :prog, :profession, :supervision, :decree, :pdfn, :pdfp, :st, :actor
                )');

            $stmt->execute([
                'uid' => $dbUser['id'],
                'num' => $agreementNumber,
                'ad' => $agreementDate,
                'sd' => $startDate,
                'ed' => $endDate,
                'ins' => $installments,
                'prog' => $programItem,
                'profession' => $professionExperience,
                'supervision' => $supervisionUnit,
                'decree' => $decreeId,
                'pdfn' => $agreementPdf['original_name'] ?? null,
                'pdfp' => $agreementPdf['stored_path'] ?? null,
                'st' => $status,
                'actor' => $dbUser['id'],
            ]);

            $agFind = $pdo->prepare('SELECT id FROM agreements WHERE honorario_user_id = :uid AND agreement_number = :num LIMIT 1');
            $agFind->execute(['uid' => $dbUser['id'], 'num' => $agreementNumber]);
            $agreement = $agFind->fetch();

            if ($agreement !== false) {
                $agreementId = (int) $agreement['id'];
                $pdo->prepare('DELETE FROM agreement_functions WHERE agreement_id = :id')->execute(['id' => $agreementId]);

                $order = 1;
                foreach ($functionsList as $text) {
                    $insFn = $pdo->prepare('INSERT INTO agreement_functions (agreement_id, function_text, sort_order) VALUES (:aid, :txt, :ord)');
                    $insFn->execute(['aid' => $agreementId, 'txt' => $text, 'ord' => $order]);
                    $order++;
                }
            }

            $success = 'Convenio guardado correctamente.';
            $showCreateAgreementForm = false;
        }

        if (isset($_POST['update_agreement_functions'])) {
            $agreementId = (int) ($_POST['agreement_id'] ?? 0);
            if ($agreementId <= 0) {
                throw new RuntimeException('Convenio invalido para actualizar funciones.');
            }

            if (!hash_equals($_SESSION['inline_decree_csrf'], (string) ($_POST['functions_csrf'] ?? ''))) {
                throw new RuntimeException('El formulario venció. Recarga la página e inténtalo de nuevo.');
            }
            $pdo->beginTransaction();
            if (!lockOwnedAgreement($pdo, $agreementId, (int) $dbUser['id'])) {
                throw new RuntimeException('No tienes permiso para editar este convenio.');
            }
            $agreementOwner = $pdo->prepare('SELECT a.id FROM agreements a WHERE a.id = :id AND a.honorario_user_id = :uid AND ' . AGREEMENT_WITHOUT_REPORTS);
            $agreementOwner->execute(['id' => $agreementId, 'uid' => $dbUser['id']]);
            if ($agreementOwner->fetch() === false) {
                throw new RuntimeException('No puedes editar las funciones de este convenio si tiene informes relacionados o no es tuyo.');
            }

            $idsRaw = $_POST['function_ids'] ?? [];
            $textsRaw = $_POST['function_texts'] ?? [];
            if (!is_array($idsRaw) || !is_array($textsRaw)) {
                throw new RuntimeException('Formato de funciones invalido.');
            }

            $submittedRows = [];
            $len = max(count($idsRaw), count($textsRaw));
            for ($i = 0; $i < $len; $i++) {
                $rowId = isset($idsRaw[$i]) ? (int) $idsRaw[$i] : 0;
                $rowText = isset($textsRaw[$i]) ? trim((string) $textsRaw[$i]) : '';
                if ($rowText === '') {
                    continue;
                }
                $submittedRows[] = ['id' => $rowId, 'text' => $rowText];
            }

            $currentStmt = $pdo->prepare('SELECT id, function_text FROM agreement_functions WHERE agreement_id = :aid ORDER BY sort_order ASC, id ASC');
            $currentStmt->execute(['aid' => $agreementId]);
            $currentRows = $currentStmt->fetchAll();
            $currentById = [];
            foreach ($currentRows as $row) {
                $currentById[(int) $row['id']] = (string) $row['function_text'];
            }

            $submittedExistingIds = [];
            foreach ($submittedRows as $row) {
                if ($row['id'] > 0) {
                    $submittedExistingIds[] = $row['id'];
                }
            }

            $deletedIds = array_values(array_diff(array_keys($currentById), $submittedExistingIds));
            if (count($deletedIds) > 0) {
                $deletedTexts = [];
                foreach ($deletedIds as $deletedId) {
                    $deletedTexts[] = $currentById[$deletedId];
                }

                if (count($deletedTexts) > 0) {
                    $inTexts = implode(',', array_fill(0, count($deletedTexts), '?'));
                    $checkSql = 'SELECT 1
                                 FROM monthly_report_activities a
                                 JOIN monthly_reports r ON r.id = a.report_id
                                 WHERE r.honorario_user_id = ?
                                   AND r.agreement_id = ?
                                   AND a.activity_description IN (' . $inTexts . ')
                                 LIMIT 1';
                    $checkStmt = $pdo->prepare($checkSql);
                    $checkStmt->execute(array_merge([$dbUser['id'], $agreementId], $deletedTexts));
                    if ($checkStmt->fetch() !== false) {
                        throw new RuntimeException('No puedes eliminar funciones que ya estan relacionadas a actividades de informes.');
                    }
                }
            }

            try {
                $updateStmt = $pdo->prepare('UPDATE agreement_functions SET function_text = :txt, sort_order = :ord WHERE id = :id AND agreement_id = :aid');
                $insertStmt = $pdo->prepare('INSERT INTO agreement_functions (agreement_id, function_text, sort_order) VALUES (:aid, :txt, :ord)');
                $order = 1;
                foreach ($submittedRows as $row) {
                    if ($row['id'] > 0 && isset($currentById[$row['id']])) {
                        $updateStmt->execute([
                            'txt' => $row['text'],
                            'ord' => $order,
                            'id' => $row['id'],
                            'aid' => $agreementId,
                        ]);
                    } else {
                        $insertStmt->execute([
                            'aid' => $agreementId,
                            'txt' => $row['text'],
                            'ord' => $order,
                        ]);
                    }
                    $order++;
                }

                if (count($deletedIds) > 0) {
                    $inDelete = implode(',', array_fill(0, count($deletedIds), '?'));
                    $deleteSql = 'DELETE FROM agreement_functions WHERE agreement_id = ? AND id IN (' . $inDelete . ')';
                    $deleteStmt = $pdo->prepare($deleteSql);
                    $deleteStmt->execute(array_merge([$agreementId], $deletedIds));
                }

                $pdo->commit();
            } catch (Throwable $txe) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $txe;
            }

            $success = 'Funciones del convenio actualizadas correctamente.';
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($inlineDecreeJson) {
            if ($e instanceof RuntimeException && !($e instanceof PDOException)) {
                respondInlineDecree(['error' => $e->getMessage()], 422);
            }
            respondInlineDecree(['error' => 'No fue posible guardar el decreto. Intenta nuevamente.'], 500);
        }
        $error = $e->getMessage();
    }
}

$decreeStmt = $pdo->prepare('SELECT id, decree_number, decree_date FROM decrees WHERE honorario_user_id = :uid ORDER BY decree_date DESC');
$decreeStmt->execute(['uid' => $dbUser['id']]);
$decrees = $decreeStmt->fetchAll();

$agreementsStmt = $pdo->prepare('SELECT a.*, d.decree_number, (' . AGREEMENT_WITHOUT_REPORTS . ') AS can_edit FROM agreements a LEFT JOIN decrees d ON d.id = a.decree_id WHERE a.honorario_user_id = :uid ORDER BY a.start_date DESC, a.id DESC');
$agreementsStmt->execute(['uid' => $dbUser['id']]);
$agreements = $agreementsStmt->fetchAll();

$functionsByAgreement = [];
if (count($agreements) > 0) {
    $ids = array_map(static fn(array $a): int => (int) $a['id'], $agreements);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $fnStmt = $pdo->prepare("SELECT agreement_id, id, function_text FROM agreement_functions WHERE agreement_id IN ($in) ORDER BY sort_order ASC, id ASC");
    $fnStmt->execute($ids);
    foreach ($fnStmt->fetchAll() as $row) {
        $aid = (int) $row['agreement_id'];
        if (!isset($functionsByAgreement[$aid])) {
            $functionsByAgreement[$aid] = [];
        }
        $functionsByAgreement[$aid][] = [
            'id' => (int) $row['id'],
            'text' => (string) $row['function_text'],
        ];
    }
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Convenios | Honorarios</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; }

        :root {
            --c-bg: #f2f6fb;
            --c-surface: #ffffff;
            --c-text: #12324f;
            --c-muted: #5a7690;
            --c-border: #d8e4ef;
            --c-primary: #0e7893;
            --c-primary-dark: #0a5f74;
            --c-soft: #eef6fb;
            --c-success-bg: #edfbf3;
            --c-success-text: #17623f;
            --c-error-bg: #fff1f1;
            --c-error-text: #992020;
            --radius-lg: 16px;
            --radius-md: 10px;
            --shadow-card: 0 14px 38px rgba(14, 71, 113, .08);
            --sidebar-width: 280px;
        }

        body {
            margin: 0;
            color: var(--c-text);
            background:
                radial-gradient(1200px 400px at -10% -10%, #d7e9f6 0%, transparent 60%),
                radial-gradient(1000px 380px at 120% -15%, #e4f3f3 0%, transparent 58%),
                var(--c-bg);
            font-family: "Segoe UI", system-ui, sans-serif;
        }

        .shell {
            min-height: 100vh;
            display: flex;
            align-items: flex-start;
        }

        .sidebar {
            width: var(--sidebar-width);
            min-height: 100vh;
            position: sticky;
            top: 0;
            align-self: flex-start;
            padding: 22px 18px;
            border-right: 1px solid var(--c-border);
            background: rgba(255,255,255,.8);
            backdrop-filter: blur(10px);
            overflow-y: auto;
        }

        .sidebar-brand {
            margin: 0 0 4px;
            font-size: 1.03rem;
            font-weight: 800;
            color: var(--c-primary-dark);
        }

        .sidebar-subtitle {
            margin: 0 0 16px;
            color: var(--c-muted);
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
            border: 1px solid var(--c-border);
            background: #fff;
            color: var(--c-text);
            text-decoration: none;
            font-weight: 700;
            font-size: .92rem;
        }

        .sidebar-link.active {
            background: linear-gradient(120deg, #ecf8fa, #f8fbff);
            border-color: #cfe5ef;
            color: var(--c-primary-dark);
        }

        .sidebar-tag {
            flex-shrink: 0;
            font-size: .74rem;
            font-weight: 800;
            color: var(--c-muted);
            border: 1px solid var(--c-border);
            border-radius: 999px;
            padding: 2px 8px;
            white-space: nowrap;
        }

        .content-shell {
            flex: 1;
            min-width: 0;
        }

        .topbar {
            position: sticky;
            top: 0;
            z-index: 30;
            backdrop-filter: blur(8px);
            background: rgba(242, 246, 251, .9);
            border-bottom: 1px solid var(--c-border);
        }

        .topbar-inner {
            max-width: 1200px;
            margin: 0 auto;
            padding: 14px 20px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            flex-wrap: wrap;
        }

        .brand {
            font-size: 1.05rem;
            font-weight: 800;
            letter-spacing: .02em;
            color: var(--c-primary-dark);
            text-decoration: none;
        }

        .actions {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        .btn {
            appearance: none;
            border: 0;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            padding: 10px 14px;
            border-radius: var(--radius-md);
            font-size: .9rem;
            font-weight: 700;
            cursor: pointer;
            transition: transform .08s ease, background .16s ease;
            white-space: nowrap;
        }

        .btn:active { transform: translateY(1px); }

        .btn-primary { background: var(--c-primary); color: #fff; }
        .btn-primary:hover { background: var(--c-primary-dark); }

        .btn-add-functions {
            min-height: 42px;
            padding-inline: 12px 15px;
            gap: 8px;
            border: 1px solid #8fc3ce;
            background: #e7f5f8;
            color: #07586a;
            font-weight: 750;
        }
        .btn-add-functions:hover { background: #d7eef3; border-color: #0b7285; }
        .btn-add-functions:focus-visible { outline: 2px solid #0b7285; outline-offset: 2px; }
        .btn-add-functions svg { display: block; flex: none; }

        .btn-soft {
            background: var(--c-soft);
            color: #244d72;
            border: 1px solid #d7e7f5;
        }
        .btn-soft:hover { background: #e4f1fb; }

        .btn-link {
            background: transparent;
            color: var(--c-primary-dark);
            border: 1px dashed #b8d2e7;
            padding: 8px 12px;
            font-size: .82rem;
        }

        .page {
            max-width: 1200px;
            margin: 24px auto 36px;
            padding: 0 20px;
        }

        .page-header {
            margin-bottom: 14px;
        }

        .page-title {
            margin: 0;
            font-size: clamp(1.55rem, 2vw, 2rem);
            font-weight: 800;
        }

        .page-subtitle {
            margin: 7px 0 0;
            color: var(--c-muted);
            font-size: .93rem;
            max-width: 780px;
            line-height: 1.45;
        }

        .alert {
            border-radius: var(--radius-md);
            padding: 11px 13px;
            margin: 14px 0;
            font-size: .9rem;
            border: 1px solid transparent;
        }

        .alert-ok {
            background: var(--c-success-bg);
            border-color: #bceace;
            color: var(--c-success-text);
        }

        .alert-err {
            background: var(--c-error-bg);
            border-color: #f2c5c5;
            color: var(--c-error-text);
        }

        .agreement-create-card { display: none; }
        .agreement-create-card.is-visible { display: block; }

        .card {
            background: var(--c-surface);
            border: 1px solid var(--c-border);
            border-radius: var(--radius-lg);
            box-shadow: var(--shadow-card);
            margin-top: 18px;
            overflow: hidden;
        }

        .card-head {
            padding: 16px 18px;
            border-bottom: 1px solid var(--c-border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
        }

        .card-head h2 {
            margin: 0;
            font-size: 1.2rem;
            font-weight: 800;
        }

        .card-body { padding: 18px; }

        .form-hint {
            margin: 0 0 14px;
            color: var(--c-muted);
            font-size: .9rem;
        }

        .grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(180px, 1fr));
            gap: 12px;
        }

        .grid-2 {
            display: grid;
            grid-template-columns: repeat(2, minmax(240px, 1fr));
            gap: 12px;
        }

        .field {
            display: flex;
            flex-direction: column;
            gap: 6px;
        }

        .field-label-help { display:flex; align-items:center; gap:6px; }
        .field-help { position:relative; display:inline-flex; }
        .field-help-button { width:21px; height:21px; border:1px solid #b9d6e3; border-radius:50%; background:#edf7fa; color:#07586a; font-weight:750; cursor:help; }
        .field-help-tip { display:none; position:absolute; left:0; top:100%; z-index:10; width:min(280px,65vw); padding:10px 12px; border-radius:8px; background:#17324a; color:#fff; font-size:.82rem; }
        .field-help:hover .field-help-tip, .field-help:focus-within .field-help-tip { display:block; }
        .payment-mode { margin:12px 0 0; min-inline-size:0; padding:10px 12px 12px; border:1px solid var(--c-line, #cfe0ed); border-radius:10px; }
        .payment-mode legend { padding:0 5px; font-weight:700; }
        .payment-mode-options { display:grid; grid-template-columns:repeat(auto-fit, minmax(min(100%, 240px), 1fr)); gap:8px; }
        .payment-mode-option { padding:8px 10px; border:1px solid #cfe0ed; border-radius:8px; }
        .payment-mode-option:has(input:checked) { border-color:#70afbd; background:#edf7fa; }
        .payment-mode-option label { display:flex; align-items:center; gap:7px; font-weight:700; }
        .payment-mode-option input[type="radio"] { width:auto; margin:0; accent-color:#086476; }
        .payment-mode-help { display:block; margin:4px 0 0; font-size:.82rem; color:var(--c-muted); }
        .payment-mode-summary { margin:8px 0 0; font-size:.82rem; }
        .field label {
            font-size: .76rem;
            letter-spacing: .06em;
            text-transform: uppercase;
            color: var(--c-muted);
            font-weight: 700;
        }

        input, select, textarea {
            width: 100%;
            border: 1.5px solid #c8d8e6;
            border-radius: var(--radius-md);
            padding: 10px 11px;
            color: var(--c-text);
            background: #fff;
            font-size: .92rem;
            outline: none;
            transition: border-color .16s ease, box-shadow .16s ease;
            font-family: inherit;
        }

        input:focus, select:focus, textarea:focus {
            border-color: var(--c-primary);
            box-shadow: 0 0 0 3px rgba(14, 120, 147, .16);
        }

        textarea { min-height: 110px; resize: vertical; }

        .decree-field { grid-column: span 2; }
        .decree-helper {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            align-items: center;
            gap: 12px;
        }
        .decree-helper button { justify-self: start; }

        .form-footer {
            margin-top: 14px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            flex-wrap: wrap;
        }

        .table-wrap {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 800px;
        }

        thead th {
            background: #f7fbff;
            color: #3c5f7f;
            font-size: .78rem;
            text-transform: uppercase;
            letter-spacing: .06em;
            border-bottom: 1px solid var(--c-border);
            padding: 12px 11px;
            text-align: left;
            white-space: nowrap;
        }

        tbody td {
            border-bottom: 1px solid #edf3f8;
            padding: 12px 11px;
            font-size: .9rem;
            vertical-align: top;
        }

        tbody tr:hover td { background: #fbfdff; }

        .agreement-title {
            margin: 0 0 4px;
            font-size: .95rem;
            font-weight: 800;
            color: #103556;
        }

        .agreement-meta {
            margin: 0;
            color: #416280;
            line-height: 1.35;
        }

        .status-badge {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            border-radius: 99px;
            padding: 2px 9px;
            font-size: .75rem;
            font-weight: 800;
            letter-spacing: .02em;
        }

        .status-vigente { background: #e9fbf3; color: #147348; }
        .status-pendiente { background: #fff8e6; color: #9b6100; }
        .status-no-vigente { background: #fdeeee; color: #9f2828; }

        .list-chip {
            display: inline-block;
            background: #eff6ff;
            border: 1px solid #d7e5f5;
            border-radius: 999px;
            padding: 3px 10px;
            margin: 2px;
            font-size: .81rem;
            color: #2a4e73;
            line-height: 1.22;
        }

        .empty {
            color: var(--c-muted);
            text-align: center;
            padding: 22px 10px;
        }

        .pdf-link {
            font-weight: 700;
            color: var(--c-primary-dark);
            text-decoration: none;
        }

        .pdf-link:hover { text-decoration: underline; }

        .fn-row {
            display: flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 8px;
        }

        .fn-row input[type="text"] {
            flex: 1;
        }

        .fn-row textarea {
            flex: 1;
            min-width: 0;
            align-self: flex-start;
        }

        .btn-danger {
            background: #ffeaea;
            color: #972b2b;
            border: 1px solid #efbcbc;
            padding: 8px 10px;
            border-radius: var(--radius-md);
            font-size: .8rem;
            font-weight: 700;
            cursor: pointer;
        }

        .btn-danger:hover {
            background: #ffd9d9;
        }

        .modal-bg {
            position: fixed;
            inset: 0;
            background: rgba(7, 24, 40, .5);
            display: none;
            align-items: center;
            justify-content: center;
            padding: 16px;
            z-index: 90;
        }

        .modal {
            background: #fff;
            border-radius: var(--radius-lg);
            max-width: 560px;
            width: 100%;
            border: 1px solid var(--c-border);
            box-shadow: 0 18px 44px rgba(6, 30, 58, .24);
            overflow: hidden;
        }

        #viewFunctionsDialog {
            width: min(560px, calc(100% - 2rem));
            max-height: calc(100% - 2rem);
            margin: auto;
            padding: 0;
            overflow: auto;
        }

        .modal-head {
            padding: 14px 16px;
            border-bottom: 1px solid var(--c-border);
            background: #f8fbfe;
        }

        .modal-head h3 {
            margin: 0;
            font-size: 1.05rem;
            font-weight: 800;
        }

        .modal-body { padding: 16px; }
        .functions-modal {
            display: flex;
            flex-direction: column;
            max-height: calc(100vh - 32px);
            max-height: calc(100dvh - 32px);
        }
        .functions-modal > .modal-head { flex-shrink: 0; }
        .functions-modal > .modal-body,
        .functions-modal form {
            display: flex;
            flex-direction: column;
            min-height: 0;
        }
        .functions-modal .function-list {
            min-height: 0;
            overflow-y: auto;
            overscroll-behavior: contain;
            padding: 3px;
        }
        .functions-modal .form-hint,
        .functions-modal .modal-actions { flex-shrink: 0; }
        .functions-modal .modal-actions { border-top: 1px solid var(--c-border); padding-top: 12px; }

        .modal-actions {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
            margin-top: 14px;
        }

        @media (max-width: 980px) {
            .grid { grid-template-columns: repeat(2, minmax(200px, 1fr)); }
            .grid-2 { grid-template-columns: 1fr; }
        }

        @media (max-width: 640px) {
            .decree-field { grid-column: auto; }
            .decree-helper { grid-template-columns: 1fr; }
            .page { padding: 0 14px; }
            .shell { display: block; }
            .sidebar {
                width: 100%;
                min-height: auto;
                position: relative;
                border-right: 0;
                border-bottom: 1px solid var(--c-border);
            }
            .topbar-inner { padding: 12px 14px; }
            .grid { grid-template-columns: 1fr; }
            .actions .btn { flex: 1 1 auto; }
            .card-head h2 { font-size: 1.08rem; }
        }
    </style>
    <style><?php require __DIR__ . '/assets/honorario-navigation.css'; ?></style>
    <link rel="stylesheet" href="assets/honorario-pdf-picker.css">
    <script defer src="assets/honorario-pdf-picker.js"></script>
</head>
<body>
    <?php require __DIR__ . '/src/honorario_topbar.php'; ?>
    <div class="shell honorario-layout">
        <?php $honorarioActivePage = 'convenios.php'; require __DIR__ . '/src/honorario_navigation.php'; ?>

        <div class="content-shell">

            <main class="page">
                <div class="page-header">
                    <h1 class="page-title">Convenios</h1>
                    <p class="page-subtitle">Registra tus convenios, funciones y documentos de respaldo en una sola vista clara para seguimiento mensual.</p>
                    <button class="btn btn-primary" type="button" id="openAgreementForm">Agregar Convenio</button>
                </div>

            <?php if ($success !== ''): ?><div class="alert alert-ok"><?php echo htmlspecialchars($success, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
            <?php if ($error !== ''): ?><div class="alert alert-err"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>

            <section class="card">
            <div class="card-head">
                <h2>Mis convenios</h2>
                <span style="color: var(--c-muted); font-size: .84rem; font-weight: 700;">
                    <?php echo count($agreements); ?> convenio<?php echo count($agreements) !== 1 ? 's' : ''; ?>
                </span>
            </div>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Convenio</th>
                            <th>Vigencia</th>
                            <th>Decreto</th>
                            <th>PDF</th>
                            <th>Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($agreements as $a): ?>
                            <?php
                                $status = resolveAgreementStatus((string) $a['start_date'], (string) $a['end_date']);
                                $statusClass = $status === 'VIGENTE' ? 'status-vigente' : ($status === 'PENDIENTE_FIRMA' ? 'status-pendiente' : 'status-no-vigente');
                                $statusLabel = $status === 'PENDIENTE_FIRMA' ? 'Vigencia futura' : $status;
                            ?>
                            <tr>
                                <td>
                                    <p class="agreement-title"><?php echo htmlspecialchars((string) $a['agreement_number'], ENT_QUOTES, 'UTF-8'); ?></p>
                                    <p class="agreement-meta"><?php echo htmlspecialchars((string) $a['program_item'], ENT_QUOTES, 'UTF-8'); ?></p>
                                    <p class="agreement-meta" style="margin-top: 6px;">
                                        <span class="status-badge <?php echo $statusClass; ?>"><?php echo htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8'); ?></span>
                                    </p>
                                </td>
                                <td><?php echo htmlspecialchars((string) $a['start_date'] . ' a ' . (string) $a['end_date'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars((string) ($a['decree_number'] ?? 'Falta vincular decreto'), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td>
                                    <?php if (!empty($a['pdf_path'])): ?>
                                        <a class="pdf-link" href="<?php echo htmlspecialchars((string) $a['pdf_path'], ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener">Ver PDF</a>
                                    <?php else: ?>
                                        <span class="agreement-meta">Sin archivo</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php $items = $functionsByAgreement[(int) $a['id']] ?? []; ?>
                                    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                                    <button class="btn btn-link openViewFunctionsModal" type="button" aria-haspopup="dialog">Ver funciones</button>
                                    <?php if ($a['can_edit']): ?><a class="btn btn-link" href="editar_convenio.php?id=<?=(int) $a['id']?>">Editar convenio</a><?php else: ?><span class="agreement-meta">No editable: tiene informes asociados</span><?php endif; ?>
                                    <button
                                        class="btn btn-link openEditFunctionsModal"
                                        <?php if (!$a['can_edit']): ?>style="display:none" disabled<?php endif; ?>
                                        type="button"
                                        data-agreement-id="<?php echo (int) $a['id']; ?>"
                                        data-agreement-number="<?php echo htmlspecialchars((string) $a['agreement_number'], ENT_QUOTES, 'UTF-8'); ?>"
                                        data-functions="<?php echo htmlspecialchars((string) json_encode($items, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>"
                                    >
                                        Editar funciones
                                    </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (count($agreements) === 0): ?>
                            <tr>
                                <td colspan="5" class="empty">No hay convenios registrados.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            </section>

            <section class="card agreement-create-card<?php echo $showCreateAgreementForm ? ' is-visible' : ''; ?>" id="agregar-convenio">
            <div class="card-head">
                <h2>Agregar convenio</h2>
            </div>
            <div class="card-body">
                <p class="form-hint">Completa los datos obligatorios y agrega funciones separadas por línea para reutilizarlas al generar informes mensuales.</p>
                <form method="post" enctype="multipart/form-data">
                    <input type="hidden" name="create_agreement" value="1">

                    <div class="grid">
                        <div class="field">
                            <div class="field-label-help">
                                <label for="agreement-name">Nombre del convenio</label>
                                <span class="field-help">
                                    <button class="field-help-button" type="button" aria-label="Ayuda sobre el nombre del convenio" aria-describedby="agreement-name-help">?</button>
                                    <span class="field-help-tip" id="agreement-name-help" role="tooltip">Escribe un nombre que identifique el período del convenio. Por ejemplo: «Convenio 2026», «Convenio primer semestre 2026», «Convenio primer trimestre 2026» o «Convenio de enero a abril de 2026».</span>
                                </span>
                            </div>
                            <input id="agreement-name" name="agreement_number" aria-describedby="agreement-name-help" required>
                        </div>
                        <div class="field">
                            <label>Fecha convenio</label>
                            <input type="date" name="agreement_date" required>
                        </div>
                        <div class="field">
                            <label for="agreementValidityStart">Fecha Inicio</label>
                            <input type="date" id="agreementValidityStart" name="start_date" required value="<?=htmlspecialchars(isset($_POST['create_agreement']) && is_string($_POST['start_date'] ?? null) ? $_POST['start_date'] : '', ENT_QUOTES, 'UTF-8')?>">
                        </div>
                        <div class="field">
                            <label for="agreementValidityEnd">Fecha Fin</label>
                            <input type="date" id="agreementValidityEnd" name="end_date" required value="<?=htmlspecialchars(isset($_POST['create_agreement']) && is_string($_POST['end_date'] ?? null) ? $_POST['end_date'] : '', ENT_QUOTES, 'UTF-8')?>">
                        </div>

                        <div class="field">
                            <div class="field-label-help">
                                <label for="agreementInstallments">Número de cuotas o pagos</label>
                                <span class="field-help">
                                    <button class="field-help-button" type="button" aria-label="Ayuda sobre el número de cuotas o pagos" aria-describedby="agreement-installments-help">?</button>
                                    <span class="field-help-tip" id="agreement-installments-help" role="tooltip">El sistema sugiere una cuota por cada mes de vigencia. Si tu convenio establece otra forma de pago, por ejemplo, contra la entrega de servicios o el cumplimiento de actividades, ajusta este número al total de pagos pactados. Si contempla un solo pago, ingresa 1.</span>
                                </span>
                            </div>
                            <input type="number" id="agreementInstallments" name="installments_total" min="1" max="2147483647" step="1" inputmode="numeric" aria-describedby="agreement-installments-help" placeholder="Según vigencia" value="<?=htmlspecialchars($showCreateAgreementForm && is_string($_POST['installments_total'] ?? null) ? $_POST['installments_total'] : '', ENT_QUOTES, 'UTF-8')?>">
                        </div>
                        <div class="field">
                            <div class="field-label-help">
                                <label for="agreement-program">Programa o imputación presupuestaria</label>
                                <span class="field-help">
                                    <button class="field-help-button" type="button" aria-label="Ayuda sobre programa o imputación presupuestaria" aria-describedby="agreement-program-help">?</button>
                                    <span class="field-help-tip" id="agreement-program-help" role="tooltip">Si tus servicios corresponden a un programa municipal, escribe su nombre, por ejemplo, «Programa apoyo familiar». Si el convenio indica una imputación presupuestaria, copia el código o la denominación que figura en el convenio o en el decreto que lo aprueba. Si no aparece, consulta a Finanzas.</span>
                                </span>
                            </div>
                            <input id="agreement-program" name="program_item" aria-describedby="agreement-program-help" required placeholder="Ej.: Programa apoyo familiar">
                        </div>
                        <div class="field">
                            <label>Profesión, oficio y/o experiencia</label>
                            <input name="profession_experience" required placeholder="Ej: Administrador Público">
                        </div>
                        <div class="field">
                            <label for="supervisionDirection">Dirección o unidad de supervisión</label>
                            <select id="supervisionDirection" name="supervision_direction_id" required>
                                <option value=""><?php echo $supervisionDirections ? 'Seleccionar dirección' : 'No hay direcciones habilitadas'; ?></option>
                                <?php foreach ($supervisionDirections as $directionId => $directionName): ?>
                                    <option value="<?php echo (int) $directionId; ?>"<?php echo (int) $directionId === $selectedSupervisionDirectionId ? ' selected' : ''; ?>><?php echo htmlspecialchars($directionName, ENT_QUOTES, 'UTF-8'); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field decree-field">
                            <label for="agreementDecree">N° decreto que lo aprueba</label>
                            <div class="decree-helper">
                            <select name="decree_id" id="agreementDecree" required aria-describedby="agreementDecreeHelp">
                                <option value="">Selecciona un decreto</option>
                                <?php foreach ($decrees as $d): ?>
                                    <option value="<?php echo (int) $d['id']; ?>" <?=(string) $d['id'] === ($_POST['decree_id'] ?? '') ? 'selected' : ''?>><?php echo htmlspecialchars((string) $d['decree_number'] . ' (' . (string) $d['decree_date'] . ')', ENT_QUOTES, 'UTF-8'); ?></option>
                                <?php endforeach; ?>
                            </select>
                                <button class="btn btn-link" type="button" id="openDecreeModal">¿No existe? Agregar decreto</button>
                            </div>
                            <small id="agreementDecreeHelp">Debes vincular el decreto aprobatorio para guardar el convenio.</small>
                            <p class="form-hint" id="inlineDecreeStatus" role="status" hidden></p>
                        </div>
                    </div>

                    <fieldset class="payment-mode" aria-describedby="agreementPaymentSummary">
                        <legend>Modalidad de pago</legend>
                        <div class="payment-mode-options">
                            <div class="payment-mode-option">
                                <label for="agreementPaymentMonthly"><input type="radio" id="agreementPaymentMonthly" name="agreement_payment_indicator" aria-describedby="agreementMonthlyHelp" checked disabled> Pago mensual</label>
                                <small class="payment-mode-help" id="agreementMonthlyHelp">Una cuota por cada mes de vigencia del convenio. Es la opción que el sistema marca por defecto.</small>
                            </div>
                            <div class="payment-mode-option">
                                <label for="agreementPaymentMilestone"><input type="radio" id="agreementPaymentMilestone" name="agreement_payment_indicator" aria-describedby="agreementMilestoneHelp" disabled> Pago por cumplimiento</label>
                                <small class="payment-mode-help" id="agreementMilestoneHelp">Para pagos contra la entrega de servicios o el cumplimiento de actividades. Ingresa el total de pagos pactados; si el convenio contempla un solo pago, ingresa 1.</small>
                            </div>
                        </div>
                        <p class="payment-mode-summary" id="agreementPaymentSummary" role="status">La modalidad se marca automáticamente según la vigencia y el número de cuotas o pagos.</p>
                    </fieldset>

                    <div class="grid-2" style="margin-top:12px;">
                        <div class="field">
                            <label>Funciones del convenio</label>
                            <div id="createFunctionsHidden"></div>
                            <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                                <button class="btn btn-add-functions" type="button" id="openCreateFunctionsModal" aria-haspopup="dialog">
                                    <svg aria-hidden="true" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                                        <circle cx="12" cy="12" r="9"></circle><path d="M8 12h8m-4-4v8"></path>
                                    </svg>
                                    Agregar funciones
                                </button>
                                <button class="btn btn-link" type="button" id="createFunctionsCount" style="display:none"></button>
                            </div>
                        </div>
                        <div class="field">
                            <label for="agreementPdf">Convenio PDF firmado</label>
                            <input type="file" id="agreementPdf" name="agreement_pdf" accept="application/pdf" data-pdf-picker required>
                        </div>
                    </div>

                    <div class="form-footer">
                        <button class="btn btn-primary" type="submit">Guardar convenio</button>
                        <button class="btn btn-soft" type="button" id="cancelAgreementForm">Cancelar</button>
                    </div>
                </form>
            </div>
                </section>
            </main>
        </div>
    </div>

    <div id="decreeModalBg" class="modal-bg" aria-hidden="true">
        <div class="modal">
            <div class="modal-head">
                <h3>Agregar decreto sin salir</h3>
            </div>
            <div class="modal-body">
                <form method="post" enctype="multipart/form-data" id="inlineDecreeForm">
                    <input type="hidden" name="create_decree_inline" value="1">
                    <input type="hidden" name="inline_decree_csrf" value="<?php echo htmlspecialchars($_SESSION['inline_decree_csrf'], ENT_QUOTES, 'UTF-8'); ?>">
                    <p id="inlineDecreeError" role="alert" hidden></p>

                    <div class="field">
                        <label>N° decreto</label>
                        <input name="decree_number_inline" required>
                    </div>

                    <div class="field" style="margin-top:10px;">
                        <label>Fecha</label>
                        <input type="date" name="decree_date_inline" required>
                    </div>

                    <div class="field" style="margin-top:10px;">
                        <label for="inline-decree-pdf">PDF decreto</label>
                        <input type="file" id="inline-decree-pdf" name="decree_pdf_inline" accept="application/pdf" data-pdf-picker>
                    </div>

                    <div class="modal-actions">
                        <button class="btn btn-primary" type="submit">Guardar decreto</button>
                        <button class="btn btn-soft" type="button" id="closeDecreeModal">Cerrar</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div id="createFunctionsModalBg" class="modal-bg" aria-hidden="true">
        <div class="modal functions-modal">
            <div class="modal-head">
                <h3>Funciones del convenio</h3>
            </div>
            <div class="modal-body">
                <p class="form-hint">Agrega una funcion por campo. Puedes sumar o quitar filas segun necesites.</p>
                <div id="createFunctionsRows" class="function-list"></div>
                <div class="modal-actions">
                    <button class="btn btn-soft" type="button" id="addCreateFunctionRow">Agregar otra funcion</button>
                    <button class="btn btn-primary" type="button" id="saveCreateFunctions">Guardar funciones</button>
                    <button class="btn btn-soft" type="button" id="closeCreateFunctionsModal">Cerrar</button>
                </div>
            </div>
        </div>
    </div>

    <dialog id="viewFunctionsDialog" class="modal" aria-labelledby="viewFunctionsTitle">
        <div class="modal-head">
            <h3 id="viewFunctionsTitle">Funciones del convenio</h3>
        </div>
        <div class="modal-body">
            <ol id="viewFunctionsList" style="padding-inline-start:1.5rem; overflow-wrap:anywhere; white-space:pre-line;"></ol>
            <p id="viewFunctionsEmpty" hidden>Sin funciones registradas.</p>
            <form method="dialog" class="modal-actions">
                <button class="btn btn-soft" autofocus>Cerrar</button>
            </form>
        </div>
    </dialog>

    <div id="editFunctionsModalBg" class="modal-bg" aria-hidden="true">
        <div class="modal functions-modal">
            <div class="modal-head">
                <h3 id="editFunctionsTitle">Editar funciones</h3>
            </div>
            <div class="modal-body">
                <p class="form-hint">Puedes editar o agregar funciones. Si una funcion ya tiene actividades en informes, no podra eliminarse.</p>
                <form method="post" id="editFunctionsForm">
                    <input type="hidden" name="update_agreement_functions" value="1">
                    <input type="hidden" name="functions_csrf" value="<?=htmlspecialchars($_SESSION['inline_decree_csrf'], ENT_QUOTES, 'UTF-8')?>">
                    <input type="hidden" name="agreement_id" id="editAgreementId" value="0">
                    <div id="editFunctionsRows" class="function-list"></div>
                    <div class="modal-actions">
                        <button class="btn btn-soft" type="button" id="addEditFunctionRow">Agregar otra funcion</button>
                        <button class="btn btn-primary" type="submit">Guardar cambios</button>
                        <button class="btn btn-soft" type="button" id="closeEditFunctionsModal">Cerrar</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        const open = document.getElementById('openDecreeModal');
        const close = document.getElementById('closeDecreeModal');
        const bg = document.getElementById('decreeModalBg');
        const decreeForm = document.getElementById('inlineDecreeForm');
        const decreeSelect = document.getElementById('agreementDecree');
        const decreeError = document.getElementById('inlineDecreeError');
        const decreeStatus = document.getElementById('inlineDecreeStatus');
        decreeForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            const submit = decreeForm.querySelector('[type="submit"]');
            if (submit.disabled) return;
            submit.disabled = true;
            decreeError.hidden = true;
            try {
                const response = await fetch('convenios.php', {
                    method: 'POST', headers: { Accept: 'application/json' }, body: new FormData(decreeForm)
                });
                if (!response.headers.get('Content-Type')?.includes('application/json')) {
                    throw new Error('No se pudo confirmar el guardado del decreto.');
                }
                const result = await response.json();
                if (!response.ok || !result.id) throw new Error(result.error || 'No se pudo guardar el decreto.');
                const id = String(result.id);
                const existing = Array.from(decreeSelect.options).find(option => option.value === id);
                if (existing) existing.textContent = result.label;
                else decreeSelect.add(new Option(result.label, id));
                decreeSelect.value = id;
                decreeStatus.textContent = 'Decreto guardado y seleccionado.';
                decreeStatus.hidden = false;
                decreeForm.reset();
                bg.style.display = 'none';
                decreeSelect.focus();
            } catch (error) {
                decreeError.textContent = error.message || 'No se pudo guardar el decreto.';
                decreeError.hidden = false;
            } finally {
                submit.disabled = false;
            }
        });
        if (open && close && bg) {
            open.addEventListener('click', function () {
                bg.style.display = 'flex';
            });
            close.addEventListener('click', function () {
                bg.style.display = 'none';
            });
            bg.addEventListener('click', function (e) {
                if (e.target === bg) {
                    bg.style.display = 'none';
                }
            });
        }

        function createFunctionRow(value, hiddenId, multiline = false) {
            const row = document.createElement('div');
            row.className = 'fn-row';

            const idInput = document.createElement('input');
            idInput.type = 'hidden';
            idInput.name = hiddenId ? 'function_ids[]' : '';
            idInput.value = hiddenId || '0';

            const input = document.createElement(multiline ? 'textarea' : 'input');
            if (multiline) {
                input.rows = 4;
                input.setAttribute('aria-label', 'Descripción de la función');
            } else {
                input.type = 'text';
            }
            input.value = value || '';
            input.placeholder = 'Describe una funcion...';

            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'btn-danger';
            remove.textContent = 'Quitar';
            remove.addEventListener('click', () => {
                row.remove();
            });

            row.appendChild(idInput);
            row.appendChild(input);
            row.appendChild(remove);

            row.getValue = () => input.value.trim();
            row.getIdValue = () => idInput.value;
            row.bindForEdit = () => {
                idInput.name = 'function_ids[]';
                input.name = 'function_texts[]';
            };

            return row;
        }

        const agreementFormCard = document.getElementById('agregar-convenio');
        const validityStart = agreementFormCard?.querySelector('[name="start_date"]');
        const validityEnd = agreementFormCard?.querySelector('[name="end_date"]');
        const agreementInstallments = document.getElementById('agreementInstallments');
        const paymentMonthly = document.getElementById('agreementPaymentMonthly');
        const paymentMilestone = document.getElementById('agreementPaymentMilestone');
        const paymentSummary = document.getElementById('agreementPaymentSummary');

        if (validityStart && validityEnd && agreementInstallments && paymentMonthly && paymentMilestone && paymentSummary) {
            let installmentsEdited = agreementInstallments.value !== '';
            const updateInstallments = (fillSuggested) => {
                const start = validityStart.value;
                const end = validityEnd.value;
                const reversed = Boolean(start && end && validityEnd.valueAsNumber < validityStart.valueAsNumber);
                validityEnd.setCustomValidity(reversed ? 'La fecha de fin de vigencia no puede ser anterior a la de inicio.' : '');
                let suggested = null;
                if (start && end && !reversed) {
                    const [startYear, startMonth] = start.split('-').map(Number);
                    const [endYear, endMonth] = end.split('-').map(Number);
                    if (startYear >= 1000 && endYear <= 9999) {
                        suggested = (endYear - startYear) * 12 + endMonth - startMonth + 1;
                    }
                }
                if (fillSuggested && !installmentsEdited) {
                    agreementInstallments.value = suggested ?? '';
                }
                const entered = agreementInstallments.valueAsNumber;
                const isOverride = suggested !== null && agreementInstallments.validity.valid
                    && Number.isInteger(entered) && entered !== suggested;
                if (suggested !== null && entered === suggested) installmentsEdited = false;
                paymentMonthly.checked = !isOverride;
                paymentMilestone.checked = isOverride;
                const periodLabel = suggested === 1 ? '1 cuota' : `${suggested} cuotas`;
                const modeLabel = isOverride ? 'Pago por cumplimiento' : 'Pago mensual';
                const message = suggested === null
                    ? 'Completa las fechas de vigencia para calcular las cuotas mensuales.'
                    : `Según la vigencia: ${periodLabel}. Modalidad marcada: ${modeLabel}.`;
                if (paymentSummary.textContent !== message) paymentSummary.textContent = message;
            };
            agreementInstallments.addEventListener('input', () => {
                installmentsEdited = agreementInstallments.value !== '' || agreementInstallments.validity.badInput;
                updateInstallments(false);
            });
            agreementInstallments.addEventListener('blur', () => updateInstallments(true));
            validityStart.addEventListener('input', () => updateInstallments(true));
            validityEnd.addEventListener('input', () => updateInstallments(true));
            updateInstallments(true);
        }
        const openAgreementFormButton = document.getElementById('openAgreementForm');
        const cancelAgreementFormButton = document.getElementById('cancelAgreementForm');

        function setAgreementFormVisible(visible) {
            if (!agreementFormCard) return;
            agreementFormCard.classList.toggle('is-visible', visible);
            if (visible) {
                agreementFormCard.scrollIntoView({ behavior: 'smooth', block: 'start' });
                const firstInput = agreementFormCard.querySelector('input:not([type="hidden"])');
                if (firstInput) setTimeout(() => firstInput.focus(), 350);
            }
        }

        if (openAgreementFormButton) {
            openAgreementFormButton.addEventListener('click', () => setAgreementFormVisible(true));
        }
        if (cancelAgreementFormButton) {
            cancelAgreementFormButton.addEventListener('click', () => setAgreementFormVisible(false));
        }
        const createModalBg = document.getElementById('createFunctionsModalBg');
        const createRows = document.getElementById('createFunctionsRows');
        const createHidden = document.getElementById('createFunctionsHidden');
        const createCount = document.getElementById('createFunctionsCount');
        const openCreateModal = document.getElementById('openCreateFunctionsModal');
        const closeCreateModal = document.getElementById('closeCreateFunctionsModal');
        const addCreateRow = document.getElementById('addCreateFunctionRow');
        const saveCreateRows = document.getElementById('saveCreateFunctions');

        function syncCreateHidden(values) {
            createHidden.innerHTML = '';
            values.forEach((txt) => {
                const hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = 'functions_items[]';
                hidden.value = txt;
                createHidden.appendChild(hidden);
            });
        }

        function currentCreateValues() {
            const values = [];
            const rows = createRows.querySelectorAll('.fn-row');
            rows.forEach((row) => {
                const v = row.getValue();
                if (v !== '') {
                    values.push(v);
                }
            });
            return values;
        }

        function openCreateFunctionsModal() {
            if (!createRows) {
                return;
            }
            if (createRows.children.length === 0) {
                createRows.appendChild(createFunctionRow('', 0));
            }
            createModalBg.style.display = 'flex';
        }

        if (openCreateModal && createCount && closeCreateModal && addCreateRow && saveCreateRows && createModalBg) {
            openCreateModal.addEventListener('click', openCreateFunctionsModal);
            createCount.addEventListener('click', openCreateFunctionsModal);
            closeCreateModal.addEventListener('click', () => {
                createModalBg.style.display = 'none';
            });
            addCreateRow.addEventListener('click', () => {
                const row = createRows.appendChild(createFunctionRow('', 0));
                row.scrollIntoView({block: 'nearest'});
                row.querySelector('textarea')?.focus({preventScroll: true});
            });
            saveCreateRows.addEventListener('click', () => {
                const values = currentCreateValues();
                syncCreateHidden(values);
                createCount.textContent = values.length === 0 ? '' : (
                    values.length === 1 ? '1 función agregada · Editar' : `${values.length} funciones agregadas · Editar`
                );
                createCount.style.display = values.length === 0 ? 'none' : '';
                createModalBg.style.display = 'none';
            });
            createModalBg.addEventListener('click', (e) => {
                if (e.target === createModalBg) {
                    createModalBg.style.display = 'none';
                }
            });

        }

        const viewFunctionsDialog = document.getElementById('viewFunctionsDialog');
        const viewFunctionsTitle = document.getElementById('viewFunctionsTitle');
        const viewFunctionsList = document.getElementById('viewFunctionsList');
        const viewFunctionsEmpty = document.getElementById('viewFunctionsEmpty');
        document.querySelectorAll('.openViewFunctionsModal').forEach((button) => {
            button.addEventListener('click', () => {
                const source = button.closest('tr').querySelector('.openEditFunctionsModal');
                const functions = JSON.parse(source.dataset.functions || '[]');
                viewFunctionsList.hidden = functions.length === 0;
                viewFunctionsEmpty.hidden = functions.length > 0;
                viewFunctionsTitle.textContent = 'Funciones del convenio · ' + source.dataset.agreementNumber;
                viewFunctionsList.replaceChildren(...functions.map((item) => {
                    const entry = document.createElement('li');
                    entry.textContent = item.text;
                    return entry;
                }));
                viewFunctionsDialog.showModal();
            });
        });

        const editModalBg = document.getElementById('editFunctionsModalBg');
        const editRows = document.getElementById('editFunctionsRows');
        const editAgreementId = document.getElementById('editAgreementId');
        const editTitle = document.getElementById('editFunctionsTitle');
        const openEditButtons = document.querySelectorAll('.openEditFunctionsModal');
        const closeEditModal = document.getElementById('closeEditFunctionsModal');
        const addEditRow = document.getElementById('addEditFunctionRow');

        function addEditRowWithData(id, text) {
            const row = createFunctionRow(text, id, true);
            row.bindForEdit();
            editRows.appendChild(row);
            return row;
        }

        if (editModalBg && editRows && editAgreementId && editTitle) {
            openEditButtons.forEach((btn) => {
                btn.addEventListener('click', () => {
                    const agreementId = btn.getAttribute('data-agreement-id') || '0';
                    const agreementNumber = btn.getAttribute('data-agreement-number') || 'Convenio';
                    const functionsRaw = btn.getAttribute('data-functions') || '[]';

                    let fnList = [];
                    try {
                        fnList = JSON.parse(functionsRaw);
                    } catch (e) {
                        fnList = [];
                    }

                    editRows.innerHTML = '';
                    editAgreementId.value = agreementId;
                    editTitle.textContent = 'Editar funciones - ' + agreementNumber;

                    if (fnList.length === 0) {
                        addEditRowWithData(0, '');
                    } else {
                        fnList.forEach((item) => {
                            const id = item && item.id ? Number(item.id) : 0;
                            const text = item && item.text ? String(item.text) : '';
                            addEditRowWithData(id, text);
                        });
                    }

                    editModalBg.style.display = 'flex';
                });
            });

            if (closeEditModal) {
                closeEditModal.addEventListener('click', () => {
                    editModalBg.style.display = 'none';
                });
            }

            if (addEditRow) {
                addEditRow.addEventListener('click', () => {
                    const row = addEditRowWithData(0, '');
                    row.scrollIntoView({block: 'nearest'});
                    row.querySelector('textarea')?.focus({preventScroll: true});
                });
            }

            editModalBg.addEventListener('click', (e) => {
                if (e.target === editModalBg) {
                    editModalBg.style.display = 'none';
                }
            });
        }
    </script>
</body>
</html>
