<?php
declare(strict_types=1);
require_once __DIR__ . '/src/auth.php';
require_once __DIR__ . '/src/db.php';
require_once __DIR__ . '/src/admin_navigation.php';
requireRole(ROLE_ADMIN);
header('Cache-Control: private, no-store');

$pdo = db();
$get = static fn(string $key, string $default = ''): string => is_string($_GET[$key] ?? null) ? trim($_GET[$key]) : $default;
$esc = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$search = $get('usuario');
$unit = $get('unidad');
$period = $get('periodo', date('Y-m'));
$units = $pdo->query('SELECT id,name FROM directions ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
$error = '';
$users = $reports = $profileFiles = $attachments = [];
$query = static function (string $sql, array $params) use ($pdo): array {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
};
$where = "u.role='HONORARIO'";
$params = [];
if ($search !== '') {
    $where .= ' AND (LOCATE(LOWER(?),LOWER(u.full_name))>0 OR LOCATE(?,REPLACE(u.run,\'.\',\'\'))>0)';
    array_push($params, $search, str_replace('.', '', $search));
}
if ($unit !== '') {
    if (!ctype_digit($unit) || !isset($units[(int) $unit])) $error = 'Selecciona una unidad válida.';
    $where .= ' AND u.direction_id=?';
    $params[] = (int) $unit;
}
if (!preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D', $period)) $error = 'Selecciona un período válido.';

if ($error === '') {
    $users = $query("SELECT u.id,u.run,u.full_name,u.is_active,d.name AS unit_name
        FROM system_users u LEFT JOIN directions d ON d.id=u.direction_id
        WHERE $where ORDER BY u.full_name,u.id", $params);
    $periodParams = [...$params, (int) substr($period, 0, 4), (int) substr($period, 5, 2)];
    $periodWhere = "$where AND r.report_year=? AND r.report_month=?";
    foreach ($query("SELECT r.id,r.honorario_user_id,r.status,r.installment_number,r.director_signed_at,a.agreement_number,
        EXISTS(SELECT 1 FROM signature_requests s WHERE s.report_id=r.id AND s.status='PENDIENTE') AS pending_signature
        FROM monthly_reports r JOIN system_users u ON u.id=r.honorario_user_id
        LEFT JOIN agreements a ON a.id=r.agreement_id WHERE $periodWhere ORDER BY r.id DESC", $periodParams) as $row) {
        $reports[$row['honorario_user_id']][] = $row;
    }
    foreach ($query("SELECT f.report_id,f.file_type,f.original_name,
        (f.file_type='RESPALDO' AND f.stored_path LIKE 'uploads/paper_archive/%') AS signed_package
        FROM monthly_report_files f JOIN monthly_reports r ON r.id=f.report_id
        JOIN system_users u ON u.id=r.honorario_user_id
        WHERE $periodWhere AND f.file_type<>'HISTORICO' ORDER BY f.id", $periodParams) as $row) {
        $attachments[$row['report_id']][] = $row;
    }
    foreach (['Convenio' => ['agreements','agreement_number'], 'Decreto' => ['decrees','decree_number']] as $kind => [$table,$number]) {
        foreach ($query("SELECT f.honorario_user_id,f.$number AS document_number,(COALESCE(f.pdf_path,'')<>'') AS has_pdf
            FROM $table f JOIN system_users u ON u.id=f.honorario_user_id WHERE $where ORDER BY f.id DESC", $params) as $row) {
            $profileFiles[$row['honorario_user_id']][$kind][] = $row;
        }
    }
}
$done = static fn(array $r): bool => in_array($r['status'], ['APROBADO','APROBADO_PAGO'], true)
    || (!empty($r['director_signed_at']) && $r['status'] === 'ENVIADO');
$statusLabel = static function (array $r) use ($done): string {
    if ($done($r)) return $r['status'] === 'APROBADO_PAGO' ? 'Finalizado · Aprobado para pago' : 'Finalizado';
    if ($r['pending_signature'] && $r['status'] === 'BORRADOR') return 'Pendiente de firma';
    return match ($r['status']) {
        'BORRADOR' => 'Borrador', 'ENVIADO' => 'Enviado a revisión o firma',
        'OBSERVADO' => 'Observado', 'RECHAZADO' => 'Rechazado',
        'SGD_PENDIENTE' => 'Pendiente de envío al SGD', 'ENVIADO_SGD' => 'Enviado al SGD',
        default => $r['status'],
    };
};
$types = ['RESPALDO'=>'Informe', 'CERTIFICADO'=>'Certificado de pago', 'BOLETA'=>'Boleta',
    'DECRETO'=>'Decreto', 'CONVENIO_FIRMADO'=>'Convenio', 'OTRO'=>'Anexo'];
?>
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Seguimiento de Honorarios | Administración</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f3f7fb;color:#17324a;font:16px/1.45 system-ui,sans-serif}
.shell{display:grid;grid-template-columns:245px minmax(0,1fr);min-height:100vh}aside{padding:20px;background:#fff;border-right:1px solid #dce8f3}
.admin-menu a,.admin-menu summary{display:block;color:inherit;text-decoration:none;border-radius:8px;padding:9px;cursor:pointer}
.admin-menu .active{background:#e8f4f6;color:#086374;font-weight:700}.submenu{margin-left:12px}
main{padding:clamp(16px,3vw,36px)}h1{margin:0}.muted{color:#49647a}
.card{background:#fff;border:1px solid #dce8f3;border-radius:12px;padding:16px;margin:14px 0}
.filters{display:flex;flex-wrap:wrap;align-items:end;gap:12px}.filters label{display:grid;gap:4px;max-width:100%}
input,select,button{font:inherit;padding:8px;border:1px solid #b8cddd;border-radius:8px;max-width:100%}button{cursor:pointer;background:#086779;color:#fff}
summary{cursor:pointer}.person{display:flex;flex-wrap:wrap;justify-content:space-between;gap:8px 16px}.table-wrap{overflow:auto}table{border-collapse:collapse;width:100%}
th,td{text-align:left;vertical-align:top;padding:9px;border-bottom:1px solid #dce8f3}td{overflow-wrap:anywhere}.done{color:#166534;font-weight:700}
@media(max-width:760px){.shell{grid-template-columns:1fr}}
</style></head><body><div class="shell">
<aside><h2>Sistema Honorarios</h2><?php renderAdminNavigation('tracking'); ?></aside>
<main>
<h1>Seguimiento de Honorarios</h1>
<p class="muted">Consulta los informes del período seleccionado. Los convenios y decretos del perfil se muestran sin filtro de período.</p>
<form method="get" class="card filters">
    <label>Usuario<input name="usuario" value="<?=$esc($search)?>" placeholder="Nombre o RUN"></label>
    <label>Dirección o departamento<select name="unidad">
        <option value="">Todas las unidades</option>
        <?php foreach ($units as $id => $name): ?><option value="<?=(int)$id?>" <?=$unit === (string)$id ? 'selected' : ''?>><?=$esc($name)?></option><?php endforeach; ?>
    </select></label>
    <label>Período<input type="month" name="periodo" value="<?=$esc($period)?>" required></label>
    <button>Filtrar</button><a href="admin_seguimiento.php">Limpiar filtros</a>
</form>
<?php if ($error !== ''): ?><p role="alert"><?=$esc($error)?></p>
<?php elseif (!$users): ?><p>No hay prestadores que coincidan con los filtros.</p><?php endif; ?>
<?php foreach ($users as $user):
    $id = $user['id'];
    $items = $reports[$id] ?? [];
    $finished = count(array_filter($items, $done));
    $files = $profileFiles[$id] ?? [];
?>
<details class="card">
    <summary><span class="person">
        <span><strong><?=$esc($user['full_name'])?></strong> · <?=$esc($user['run'])?> · <?=$esc($user['unit_name'] ?? 'Sin unidad')?><?=$user['is_active'] ? '' : ' · Deshabilitado'?></span>
        <span><?=count($files['Convenio'] ?? [])?> convenios · <?=count($files['Decreto'] ?? [])?> decretos · <?=count($items)-$finished?> en proceso · <?=$finished?> finalizados</span>
    </span></summary>
    <h3>Documentos del perfil</h3>
    <?php if (!$files): ?><p>Sin convenios ni decretos registrados.</p><?php else: ?><ul>
        <?php foreach ($files as $kind => $entries): foreach ($entries as $entry): ?>
            <li><?=$esc($kind)?>: <?=$esc($entry['document_number'])?> · <?=$entry['has_pdf'] ? 'PDF cargado' : 'Sin PDF'?></li>
        <?php endforeach; endforeach; ?>
    </ul><?php endif; ?>
    <h3>Informes del período <?=$esc($period)?></h3>
    <?php if (!$items): ?><p>Sin informe registrado para este período.</p><?php else: ?>
    <div class="table-wrap"><table>
        <thead><tr><th>Informe</th><th>Cuota</th><th>Estado</th><th>Documentos cargados</th></tr></thead>
        <tbody><?php foreach ($items as $r): ?>
        <tr><td>#<?=(int)$r['id']?> · <?=$esc($r['agreement_number'] ?? 'Manual')?></td>
            <td><?=$esc($r['installment_number'] ?? '—')?></td>
            <td class="<?=$done($r) ? 'done' : ''?>"><?=$esc($statusLabel($r))?></td>
            <td><?php $docs = $attachments[$r['id']] ?? []; ?>
                <?php if (!$docs): ?>Sin adjuntos<?php else: ?><ul>
                <?php foreach ($docs as $doc): ?><li><?=$esc($doc['signed_package'] ? 'Informe y certificado firmados' : ($types[$doc['file_type']] ?? $doc['file_type']))?>: <?=$esc($doc['original_name'])?></li><?php endforeach; ?>
                </ul><?php endif; ?>
            </td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</details>
<?php endforeach; ?>
</main></div></body></html>
