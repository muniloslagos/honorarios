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
$labels = ['agreement_number'=>'Nombre Convenio','agreement_date'=>'Fecha convenio','start_date'=>'Fecha Inicio','end_date'=>'Fecha Fin','program_item'=>'Programa o ítem','profession_experience'=>'Profesión, oficio y/o experiencia'];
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
        $decreeId = (int) ($_POST['decree_id'] ?? 0);
        if ($decreeId && !isset($decrees[$decreeId])) throw new RuntimeException('Selecciona un decreto de tu perfil.');
        $data['decree_id'] = $decreeId ?: null;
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
?>
<!doctype html><html lang="es"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Editar convenio</title>
<style>body{font:16px system-ui;background:#f4f8fb;color:#16364f;margin:0}main{max-width:850px;margin:24px auto;padding:24px;background:#fff;border-radius:12px}form{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:14px}label{display:grid;gap:5px}input,select,button{font:inherit;padding:8px;border:1px solid #c9dced;border-radius:8px;min-width:0}button{background:#0b7285;color:#fff;cursor:pointer}[role=alert]{color:#9a1b14}</style>
<style><?php require __DIR__ . '/assets/honorario-navigation.css'; ?></style>
    <link rel="stylesheet" href="assets/honorario-pdf-picker.css">
    <script defer src="assets/honorario-pdf-picker.js"></script>
<?php require __DIR__ . '/src/honorario_topbar.php'; ?>
<div class="honorario-layout">
<?php $honorarioActivePage = 'convenios.php'; require __DIR__ . '/src/honorario_navigation.php'; ?>
<main><h1>Editar convenio</h1>
<?php if ($error !== ''): ?><p role="alert"><?=$escape($error)?></p><?php endif; ?>
<form method="post" enctype="multipart/form-data">
<input type="hidden" name="csrf" value="<?=$escape($_SESSION['edit_agreement_csrf'])?>">
<?php foreach ($labels as $field=>$label): ?>
<label><?=$escape($label)?><input name="<?=$field?>" type="<?=str_ends_with($field, '_date') ? 'date' : 'text'?>" required value="<?=$escape($value($field))?>"></label>
<?php endforeach; ?>
<label>Número de cuotas o pagos <input type="number" name="installments_total" min="1" max="2147483647" step="1" inputmode="numeric" aria-describedby="edit-payment-help" value="<?=$escape($value('installments_total'))?>"><small id="edit-payment-help">Una cuota por cada mes de vigencia corresponde a pago mensual. Si el convenio contempla otra cantidad de pagos, indica el total pactado. Si es un solo pago, ingresa 1.</small></label>
<label>Dirección o unidad de supervisión <select name="supervision_unit">
<?php foreach (array_unique(array_merge($directions, [(string) $agreement['supervision_unit']])) as $name): ?><option <?=$name === $value('supervision_unit') ? 'selected' : ''?> value="<?=$escape($name)?>"><?=$escape($name)?></option><?php endforeach; ?>
</select></label>
<label>Decreto <select name="decree_id"><option value="">Sin decreto</option>
<?php foreach ($decrees as $decreeId=>$number): ?><option <?=(int) $decreeId === (int) $value('decree_id') ? 'selected' : ''?> value="<?=(int) $decreeId?>"><?=$escape($number)?></option><?php endforeach; ?>
</select></label>
<div><label for="edit-agreement-pdf">Convenio PDF firmado</label><input type="file" id="edit-agreement-pdf" name="agreement_pdf" accept="application/pdf" data-pdf-picker <?=empty($agreement['pdf_path']) ? 'required' : ''?>><?php if (!empty($agreement['pdf_path'])): ?><small>Si no eliges otro archivo, se conserva el PDF actual.</small><?php endif; ?></div>
<div><button type="submit">Guardar cambios</button> <a href="convenios.php">Cancelar</a></div>
</form></main></div>
<script>
const start = document.querySelector('[name="start_date"]');
const end = document.querySelector('[name="end_date"]');
const total = document.querySelector('[name="installments_total"]');
const monthlyCount = () => {
    if (!start.value || !end.value || end.valueAsNumber < start.valueAsNumber) return null;
    const [y1, m1] = start.value.split('-').map(Number);
    const [y2, m2] = end.value.split('-').map(Number);
    return (y2 - y1) * 12 + m2 - m1 + 1;
};
let manual = total.value !== '' && total.valueAsNumber !== monthlyCount();
const refreshTotal = () => {
    if (!manual) total.value = monthlyCount() ?? '';
};
for (const date of [start, end]) date.addEventListener('input', refreshTotal);
total.addEventListener('input', () => {
    manual = total.validity.badInput || (total.value !== '' && total.valueAsNumber !== monthlyCount());
});
total.addEventListener('blur', refreshTotal);
refreshTotal();
</script>
</html>
