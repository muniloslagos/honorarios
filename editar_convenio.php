<?php
declare(strict_types=1);
require_once __DIR__ . '/src/auth.php';
require_once __DIR__ . '/src/honorario_data.php';
require_once __DIR__ . '/src/agreement_edit.php';
require_once __DIR__ . '/src/report_payment.php';

$user = ensureHonorarioDbUser(requireRole(ROLE_HONORARIO));
$pdo = db();
$id = (int) ($_GET['id'] ?? 0);
$_SESSION['edit_agreement_csrf'] ??= bin2hex(random_bytes(32));
$scope = 'a.id=? AND a.honorario_user_id=? AND ' . AGREEMENT_WITHOUT_REPORTS;
$find = $pdo->prepare("SELECT a.* FROM agreements a WHERE $scope");
$find->execute([$id, $user['id']]);
$agreement = $find->fetch();
if (!$agreement) { http_response_code(409); exit('El convenio no está disponible para edición o tiene informes relacionados.'); }
$directions = $pdo->query('SELECT name FROM directions WHERE is_active=1 ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);
$decreeStmt = $pdo->prepare('SELECT id,decree_number FROM decrees WHERE honorario_user_id=? ORDER BY decree_date DESC');
$decreeStmt->execute([$user['id']]);
$decrees = $decreeStmt->fetchAll(PDO::FETCH_KEY_PAIR);
$labels = ['agreement_number'=>'Nombre del convenio','agreement_date'=>'Fecha del convenio','start_date'=>'Fecha de inicio','end_date'=>'Fecha de término','program_item'=>'Programa o imputación presupuestaria','profession_experience'=>'Profesión, oficio o experiencia'];
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($_SESSION['edit_agreement_csrf'], (string) ($_POST['csrf'] ?? ''))) throw new RuntimeException('El formulario venció.');
        $data = [];
        foreach ($labels as $field => $label) {
            $data[$field] = trim((string) ($_POST[$field] ?? ''));
            if ($data[$field] === '') throw new RuntimeException('Completa: ' . $label . '.');
        }
        foreach (['agreement_date','start_date','end_date'] as $field) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $data[$field]);
            if (!$date || $date->format('Y-m-d') !== $data[$field] || (int) $date->format('Y') < 1000) throw new RuntimeException('Ingresa fechas válidas.');
        }
        $start = $data['start_date']; $end = $data['end_date']; $today = date('Y-m-d');
        if ($end < $start) throw new RuntimeException('La fecha de fin no puede ser anterior al inicio.');
        $total = $_POST['installments_total'] ?? '';
        $data['installments_total'] = $total === '' ? reportAgreementMonthlyCount($start, $end)
            : filter_var($total, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        if ($data['installments_total'] === false) throw new RuntimeException('Ingresa un número entero positivo de cuotas o pagos.');
        $data['status'] = $today < $start ? 'PENDIENTE_FIRMA' : ($today > $end ? 'NO_VIGENTE' : 'VIGENTE');
        $data['supervision_unit'] = (string) ($_POST['supervision_unit'] ?? '');
        if ($data['supervision_unit'] === '' || (!in_array($data['supervision_unit'], $directions, true) && $data['supervision_unit'] !== $agreement['supervision_unit'])) throw new RuntimeException('Selecciona una dirección habilitada.');
        $decreeId = filter_var($_POST['decree_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($decreeId === false || !isset($decrees[$decreeId])) {
            throw new RuntimeException('Selecciona un decreto registrado en Mis decretos antes de guardar el convenio.');
        }
        $data['decree_id'] = $decreeId;
        $pdo->beginTransaction();
        if (!lockOwnedAgreement($pdo, $id, (int) $user['id'])) {
            throw new RuntimeException('El convenio ya no está disponible para edición.');
        }
        $find->execute([$id, $user['id']]);
        $currentAgreement = $find->fetch();
        if (!$currentAgreement) throw new RuntimeException('El convenio ya tiene informes asociados. No se guardaron los cambios.');
        $pdf = uploadPdf($_FILES['agreement_pdf'] ?? [], 'agreements/' . $user['run'] . '/' . bin2hex(random_bytes(8)));
        if (!$pdf && empty($currentAgreement['pdf_path'])) throw new RuntimeException('Adjunta el PDF del convenio firmado.');
        if ($pdf) $data += ['pdf_original_name'=>$pdf['original_name'], 'pdf_path'=>$pdf['stored_path']];
        $set = implode(', ', array_map(static fn($key) => "$key=?", array_keys($data)));
        $pdo->prepare("UPDATE agreements SET $set WHERE id=? AND honorario_user_id=?")->execute([...array_values($data), $id, $user['id']]);
        $pdo->commit();
        redirectTo('convenios.php?edited=1');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (!empty($pdf['stored_path'])) @unlink(__DIR__ . '/' . $pdf['stored_path']);
        $error = $e instanceof PDOException
            ? (($e->errorInfo[1] ?? null) === 1062 ? 'Ya existe un convenio con ese nombre.' : 'No fue posible actualizar el convenio. Intenta de nuevo.')
            : $e->getMessage();
    }
}
$escape = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$value = static fn($key) => $_POST[$key] ?? $agreement[$key] ?? '';
$hasPdf = !empty($agreement['pdf_path']);
$savedPdfName = $hasPdf ? (trim((string) ($agreement['pdf_original_name'] ?? '')) ?: 'PDF actual del convenio') : '';
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Editar convenio</title>
    <link rel="stylesheet" href="assets/honorario-navigation.css">
    <link rel="stylesheet" href="assets/honorario-pdf-picker.css">
    <script defer src="assets/honorario-pdf-picker.js"></script>
    <style>
        body { margin:0; background:#f1f6fa; color:#16364f; font:1rem/1.45 "Segoe UI", system-ui, sans-serif; }
        .agreement-edit, .agreement-edit * { box-sizing:border-box; }
        .agreement-edit { width:100%; max-width:1040px; margin-inline:auto; padding:clamp(16px, 3vw, 36px); container-type:inline-size; }
        .edit-heading { margin:0 0 6px; font-size:clamp(1.6rem, 3vw, 2rem); line-height:1.2; color:#15344c; }
        .edit-intro { margin:0 0 20px; color:#536d83; }
        .edit-card { background:#fff; border:1px solid #d4e3ef; border-radius:14px; box-shadow:0 10px 26px #15344c0b; }
        .edit-section { margin:0; padding:18px clamp(14px, 3vw, 26px); }
        .edit-section + .edit-section { border-top:1px solid #e3edf5; }
        .edit-section h2 { margin:0 0 12px; font-size:1rem; }
        .edit-grid { display:grid; grid-template-columns:repeat(3, minmax(0, 1fr)); align-items:start; gap:14px 16px; }
        .edit-field { display:flex; flex-direction:column; gap:5px; min-width:0; }
        @supports (grid-template-rows:subgrid) {
            .edit-grid > .edit-field { display:grid; grid-row:span 2; grid-template-rows:subgrid; row-gap:5px; align-items:start; }
            .edit-grid > .edit-field > label { align-self:end; }
        }
        .edit-field label { color:#35566f; font-size:.86rem; font-weight:650; }
        .edit-control { display:block; width:100%; min-width:0; min-height:42px; padding:8px 10px; border:1px solid #c9dced; border-radius:8px; color:inherit; background:#fff; font:inherit; font-size:.95rem; }
        .edit-control:focus-visible, .edit-button:focus-visible { outline:2px solid #0b7285; outline-offset:2px; }
        .edit-help { margin:7px 0 0; color:#536d83; font-size:.84rem; }
        .edit-payment-mode { margin:14px 0 0; min-width:0; padding:10px 12px 12px; border:1px solid #d4e3ef; border-radius:10px; }
        .edit-payment-mode legend { padding:0 5px; font-size:.9rem; font-weight:700; }
        .edit-payment-options { display:grid; grid-template-columns:repeat(auto-fit, minmax(min(100%, 240px), 1fr)); gap:8px; }
        .edit-payment-option { padding:8px 10px; border:1px solid #d4e3ef; border-radius:8px; }
        .edit-payment-option[data-selected] { border-color:#0b7285; background:#edf7fa; box-shadow:inset 3px 0 #0b7285; }
        .edit-payment-option-title { display:flex; align-items:center; flex-wrap:wrap; gap:7px; font-weight:700; font-size:.9rem; }
        .edit-payment-mode-badge { display:none; background:#0b6678; color:#fff; border-radius:999px; padding:1px 8px; font-size:.75rem; }
        .edit-payment-option[data-selected] .edit-payment-mode-badge { display:inline-block; }
        .edit-payment-current { margin:5px 0 0; color:#075767; font-weight:700; font-size:.84rem; }
        .edit-payment-option .edit-help { display:block; margin:4px 0 0; }
        .edit-pdf { max-width:640px; }
        .edit-alert { margin:0 0 14px; padding:10px 14px; color:#9a1b14; background:#fff2f2; border:1px solid #f4cccc; border-radius:8px; }
        .edit-actions { display:flex; justify-content:flex-end; flex-wrap:wrap; gap:8px; padding:14px clamp(14px, 3vw, 26px); border-top:1px solid #e3edf5; }
        .edit-button { display:inline-flex; align-items:center; justify-content:center; min-height:40px; padding:8px 15px; border:1px solid #c9dced; border-radius:8px; background:#fff; color:#086374; font:inherit; font-size:.9rem; font-weight:650; text-decoration:none; cursor:pointer; }
        .edit-button:hover { background:#eef7fa; }
        .edit-button-primary { border-color:#0b7285; background:#0b7285; color:#fff; }
        .edit-button-primary:hover { background:#095c6c; }
        @container (max-width: 760px) { .edit-grid { grid-template-columns:repeat(2, minmax(0, 1fr)); } }
        @container (max-width: 520px) { .edit-grid { grid-template-columns:minmax(0, 1fr); } .edit-actions > * { flex:1; } }
    </style>
</head>
<body>
<?php require __DIR__ . '/src/honorario_topbar.php'; ?>
<div class="honorario-layout">
    <?php $honorarioActivePage = 'convenios.php'; require __DIR__ . '/src/honorario_navigation.php'; ?>
    <main class="agreement-edit">
        <h1 class="edit-heading">Editar convenio</h1>
        <p class="edit-intro">Actualiza los datos del convenio y reemplaza el PDF firmado solo si es necesario.</p>
        <?php if ($error !== ''): ?><p class="edit-alert" role="alert"><?=$escape($error)?></p><?php endif; ?>
        <form class="edit-card" method="post" enctype="multipart/form-data">
            <input type="hidden" name="csrf" value="<?=$escape($_SESSION['edit_agreement_csrf'])?>">
            <?php foreach ([
                'Datos del convenio' => ['agreement_number', 'program_item', 'profession_experience'],
                'Fechas y vigencia' => ['agreement_date', 'start_date', 'end_date'],
            ] as $section => $fields): ?>
                <section class="edit-section">
                    <h2><?=$escape($section)?></h2>
                    <div class="edit-grid">
                        <?php foreach ($fields as $field): ?>
                            <div class="edit-field">
                                <label for="edit-<?=$field?>"><?=$escape($labels[$field])?></label>
                                <input class="edit-control" id="edit-<?=$field?>" name="<?=$field?>" type="<?=str_ends_with($field, '_date') ? 'date' : 'text'?>" required value="<?=$escape($value($field))?>">
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endforeach; ?>
            <section class="edit-section">
                <h2>Pagos y supervisión</h2>
                <div class="edit-grid">
                    <div class="edit-field">
                        <label for="edit-installments">Número de cuotas o pagos</label>
                        <div>
                            <input class="edit-control" id="edit-installments" type="number" name="installments_total" min="1" max="2147483647" step="1" inputmode="numeric" aria-describedby="edit-payment-current edit-payment-summary" value="<?=$escape($value('installments_total'))?>">
                            <p class="edit-payment-current" id="edit-payment-current" role="status">Modalidad calculada según las cuotas</p>
                        </div>
                    </div>
                    <div class="edit-field">
                        <label for="edit-supervision">Dirección o unidad de supervisión</label>
                        <select class="edit-control" name="supervision_unit" id="edit-supervision">
                            <?php foreach (array_unique(array_merge($directions, [(string) $agreement['supervision_unit']])) as $name): ?>
                                <option <?=$name === $value('supervision_unit') ? 'selected' : ''?> value="<?=$escape($name)?>"><?=$escape($name !== '' ? $name : 'Selecciona una unidad')?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="edit-field">
                        <label for="edit-decree">Decreto aprobatorio</label>
                        <div>
                            <select class="edit-control" name="decree_id" id="edit-decree" required aria-describedby="edit-decree-help">
                                <option value="">Selecciona un decreto</option>
                                <?php foreach ($decrees as $decreeId => $number): ?>
                                    <option <?=(int) $decreeId === (int) $value('decree_id') ? 'selected' : ''?> value="<?=(int) $decreeId?>"><?=$escape($number)?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="edit-help" id="edit-decree-help">Obligatorio. Si falta el decreto, agrégalo en <a href="decretos.php" target="_blank" rel="noopener">Mis decretos</a> y vuelve a abrir este formulario.</p>
                        </div>
                    </div>
                </div>
                <fieldset class="edit-payment-mode" aria-describedby="edit-payment-summary">
                    <legend>Modalidad de pago</legend>
                    <div class="edit-payment-options">
                        <div class="edit-payment-option" id="edit-payment-monthly">
                            <div class="edit-payment-option-title">Pago mensual <span class="edit-payment-mode-badge">Seleccionado</span></div>
                            <small class="edit-help" id="edit-monthly-help">Una cuota por cada mes de vigencia del convenio. Es la opción que el sistema marca por defecto.</small>
                        </div>
                        <div class="edit-payment-option" id="edit-payment-milestone">
                            <div class="edit-payment-option-title">Pago por cumplimiento <span class="edit-payment-mode-badge">Seleccionado</span></div>
                            <small class="edit-help" id="edit-milestone-help">Para pagos contra la entrega de servicios o el cumplimiento de actividades. Ingresa el total de pagos pactados; si el convenio contempla un solo pago, ingresa 1.</small>
                        </div>
                    </div>
                    <p class="edit-help" id="edit-payment-summary">La modalidad se marca automáticamente según la vigencia y el número de cuotas o pagos.</p>
                </fieldset>
            </section>
            <section class="edit-section">
                <h2><label for="edit-agreement-pdf">Convenio PDF firmado</label></h2>
                <div class="edit-pdf">
                    <input type="file" id="edit-agreement-pdf" name="agreement_pdf" accept="application/pdf" data-pdf-picker <?=$hasPdf ? 'data-saved-pdf-name="' . $escape($savedPdfName) . '" aria-describedby="edit-pdf-help"' : 'required'?>>
                    <?php if ($hasPdf): ?><p class="edit-help" id="edit-pdf-help">Si no seleccionas otro archivo, se conserva el PDF actual.</p><?php endif; ?>
                </div>
            </section>
            <div class="edit-actions">
                <a class="edit-button" href="convenios.php">Cancelar</a>
                <button class="edit-button edit-button-primary" type="submit">Guardar cambios</button>
            </div>
        </form>
    </main>
</div>
<script>
const start = document.querySelector('[name="start_date"]');
const end = document.querySelector('[name="end_date"]');
const total = document.querySelector('[name="installments_total"]');
const monthlyPayment = document.getElementById('edit-payment-monthly');
const milestonePayment = document.getElementById('edit-payment-milestone');
const paymentSummary = document.getElementById('edit-payment-summary');
const paymentCurrent = document.getElementById('edit-payment-current');
const monthlyCount = () => {
    if (!start.value || !end.value || end.valueAsNumber < start.valueAsNumber) return null;
    const [y1, m1] = start.value.split('-').map(Number);
    const [y2, m2] = end.value.split('-').map(Number);
    return y1 >= 1000 && y2 <= 9999 ? (y2 - y1) * 12 + m2 - m1 + 1 : null;
};
let manual = total.value !== '' && total.valueAsNumber !== monthlyCount();
const validityKey = () => start.value + ':' + end.value;
let lastCalculatedValidity = validityKey();
const showPaymentMode = (suggested) => {
    const entered = total.valueAsNumber;
    const known = suggested !== null && total.validity.valid && Number.isInteger(entered);
    const override = known && entered !== suggested;
    if (suggested !== null && entered === suggested) manual = false;
    monthlyPayment.toggleAttribute('data-selected', known && !override);
    milestonePayment.toggleAttribute('data-selected', override);
    const current = known ? (override ? 'Pago por cumplimiento' : 'Pago mensual') : 'Modalidad por calcular';
    if (paymentCurrent.textContent !== current) paymentCurrent.textContent = current;
    const message = suggested === null
        ? 'Completa una vigencia válida para calcular las cuotas mensuales.'
        : `Según la vigencia: ${suggested} ${suggested === 1 ? 'cuota mensual' : 'cuotas mensuales'}. Cambia el número de cuotas para ajustar la modalidad.`;
    if (paymentSummary.textContent !== message) paymentSummary.textContent = message;
};
const refreshTotal = () => {
    const suggested = monthlyCount();
    if (!manual) total.value = suggested ?? '';
    showPaymentMode(suggested);
};
const onValidityChange = () => {
    const currentValidity = validityKey();
    if (monthlyCount() !== null && currentValidity !== lastCalculatedValidity) {
        lastCalculatedValidity = currentValidity;
        manual = false;
    }
    refreshTotal();
};
for (const date of [start, end]) {
    date.addEventListener('input', onValidityChange);
    date.addEventListener('change', onValidityChange);
}
const onInstallmentChange = () => {
    const suggested = monthlyCount();
    manual = total.validity.badInput || (total.value !== '' && total.valueAsNumber !== suggested);
    showPaymentMode(suggested);
};
total.addEventListener('input', onInstallmentChange);
total.addEventListener('change', onInstallmentChange);
total.addEventListener('blur', refreshTotal);
refreshTotal();
</script>
</body>
</html>
