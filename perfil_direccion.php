<?php
declare(strict_types=1);
require_once __DIR__ . '/src/auth.php';
require_once __DIR__ . '/src/honorario_data.php';

$auth = requireRole(ROLE_HONORARIO);
$user = ensureHonorarioDbUser($auth);
$pdo = db();
$directions = [];
$error = '';
$fields = [
    'first_names' => ['Nombres', 120, 'given-name'],
    'last_names' => ['Apellidos', 120, 'family-name'],
    'email' => ['Correo electrónico', 180, 'email'],
    'phone' => ['Teléfono', 30, 'tel'],
    'profession_experience' => ['Profesión, oficio o experiencia', 255, ''],
];
$profileStmt = $pdo->prepare("SELECT first_names,last_names,full_name,email,phone,profession_experience,direction_id FROM system_users WHERE id=? AND role='HONORARIO' AND is_active=1");
$profileStmt->execute([(int)$user['id']]);
$profile = $profileStmt->fetch();
if (!$profile) {
    http_response_code(403);
    exit('El perfil no está disponible.');
}
$profile['first_names'] = $profile['first_names'] ?: ($profile['last_names'] ? '' : $profile['full_name']);
$selectedDirection = (int) ($profile['direction_id'] ?? 0);
$_SESSION['direction_csrf'] ??= bin2hex(random_bytes(32));
$available = "is_active=1 AND NULLIF(sgd_mailbox_id,'') IS NOT NULL AND NULLIF(sgd_document_type_id,'') IS NOT NULL";
try {
    $directions = $pdo->query("SELECT id,name FROM directions WHERE $available ORDER BY name")->fetchAll();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['direction_csrf'], (string) ($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('El formulario venció. Vuelve a abrirlo.');
        }
        foreach ($fields as $key => [$label, $limit]) {
            $profile[$key] = is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
        }
        $changeDirection = isset($_POST['direction_id']) && $_POST['direction_id'] !== '';
        if ($changeDirection) {
            $selectedDirection = (int) $_POST['direction_id'];
        }
        foreach ($fields as $key => [$label, $limit]) {
            if (mb_strlen($profile[$key], 'UTF-8') > $limit) {
                throw new RuntimeException("$label admite hasta $limit caracteres.");
            }
        }
        $fullName = trim($profile['first_names'] . ' ' . $profile['last_names']);
        if ($profile['first_names'] === '' || mb_strlen($fullName, 'UTF-8') > 180) {
            throw new RuntimeException('Ingresa tus nombres. Nombres y apellidos no pueden superar los 180 caracteres en total.');
        }
        if ($profile['email'] !== '' && !filter_var($profile['email'], FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Ingresa un correo electrónico válido.');
        }
        if ($changeDirection) {
            $check = $pdo->prepare("SELECT id FROM directions WHERE id=? AND $available");
            $check->execute([$selectedDirection]);
            if (!$check->fetchColumn()) throw new RuntimeException('Selecciona una dirección con buzón habilitado.');
        }
        $pdo->prepare("UPDATE system_users SET first_names=?,last_names=?,full_name=?,email=?,phone=?,profession_experience=?,direction_id=? WHERE id=? AND role='HONORARIO' AND is_active=1")
            ->execute([$profile['first_names'], $profile['last_names'], $fullName, $profile['email'] ?: null,
                $profile['phone'] ?: null, $profile['profession_experience'] ?: null, $selectedDirection ?: null, (int)$user['id']]);
        redirectTo('perfil_direccion.php?saved=1');
    }
} catch (PDOException $e) {
    $error = ($e->errorInfo[1] ?? null) == 1054 ? 'Falta aplicar la migración 018.' : 'No fue posible consultar o guardar el perfil.';
} catch (RuntimeException $e) {
    $error = $e->getMessage();
}
?>
<!doctype html>
<html lang="es"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Mi perfil | Honorarios</title>
<style>
body{font:16px/1.5 system-ui,sans-serif;background:#f3f7fb;color:#17324a;margin:0}
.honorario-layout > .profile{box-sizing:border-box;max-width:900px;margin:0 auto;padding:clamp(16px,4vw,40px)}
.profile h1{margin:0;font-size:2rem}.profile p{margin:.35rem 0 0;color:#49647a}
.profile form{margin-top:20px;background:#fff;border:1px solid #dce8f3;border-radius:16px;padding:clamp(16px,3vw,28px);box-shadow:0 8px 24px #17324a0c}
.profile fieldset{border:0;padding:0;margin:0 0 24px;min-width:0}.profile legend{font-weight:750;margin-bottom:12px;padding:0}
.profile .identity{margin:0 0 16px;padding:10px 14px;background:#f0f6fa;border-radius:8px}
.profile-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px 18px}.profile-wide{grid-column:1/-1}
.profile label{display:block;margin-bottom:5px;font-size:.9rem;font-weight:650}
.profile input,.profile select,.profile button{font:inherit;box-sizing:border-box;border:1px solid #b8cddd;border-radius:8px;padding:9px 12px}
.profile input,.profile select{width:100%;min-width:0;background:#fff;color:inherit}
.profile :is(input,select,button):focus-visible{outline:2px solid #0b7285;outline-offset:2px}
.profile .actions{display:flex;justify-content:flex-end;border-top:1px solid #dce8f3;padding-top:16px}
.profile button{background:#086779;color:#fff;border-color:#086779;font-weight:700;cursor:pointer}.profile button:hover{background:#075565}
.profile [role="alert"],.profile [role="status"]{margin-top:14px;padding:10px 14px;border-radius:8px}
.profile [role="alert"]{background:#fff0ef;color:#8c2420}.profile [role="status"]{background:#eaf8ef;color:#17613b}
@media(max-width:600px){.profile-grid{grid-template-columns:minmax(0,1fr)}.profile .actions button{width:100%}}
</style>
<style><?php require __DIR__ . '/assets/honorario-navigation.css'; ?></style>
<?php require __DIR__ . '/src/honorario_topbar.php'; ?>
<div class="honorario-layout">
<?php $honorarioActivePage = 'perfil_direccion.php'; require __DIR__ . '/src/honorario_navigation.php'; ?>
<main class="profile">
<h1>Mi perfil</h1>
<p>Actualiza tus datos de contacto y la dirección a la que perteneces.</p>
<?php if ($error !== ''): ?><p role="alert"><?=htmlspecialchars($error)?></p><?php elseif (isset($_GET['saved'])): ?><p role="status">Perfil guardado.</p><?php endif; ?>
<form method="post">
<input type="hidden" name="csrf" value="<?=htmlspecialchars($_SESSION['direction_csrf'])?>">
<fieldset>
<legend>Datos personales</legend>
<p class="identity"><strong>RUN:</strong> <?=htmlspecialchars($user['run'])?> · Identificador de tu cuenta, no editable.</p>
<div class="profile-grid">
<?php foreach ($fields as $key => [$label, $limit, $autocomplete]): ?>
<div<?=$key === 'profession_experience' ? ' class="profile-wide"' : ''?>>
<label for="<?=$key?>"><?=htmlspecialchars($label)?></label>
<input id="<?=$key?>" name="<?=$key?>" type="<?=in_array($key, ['email', 'phone'], true) ? $autocomplete : 'text'?>" maxlength="<?=$limit?>" value="<?=htmlspecialchars((string) $profile[$key])?>" autocomplete="<?=$autocomplete ?: 'off'?>" <?=$key === 'first_names' ? 'required' : ''?>>
</div>
<?php endforeach; ?>
</div>
</fieldset>
<fieldset>
<legend>Dirección de pertenencia</legend>
<?php if ($directions): ?>
<label for="direction_id">Mi dirección</label>
<select id="direction_id" name="direction_id"><option value="">Mantener mi dirección actual</option>
<?php foreach ($directions as $d): ?><option value="<?=(int)$d['id']?>" <?=(int)$d['id'] === $selectedDirection ? 'selected' : ''?>><?=htmlspecialchars($d['name'])?></option><?php endforeach; ?>
</select>
<?php else: ?><p>No hay direcciones disponibles para seleccionar. Puedes guardar tus datos personales sin cambiar tu dirección.</p><?php endif; ?>
</fieldset>
<div class="actions"><button type="submit">Guardar perfil</button></div>
</form>
<p><a href="cuenta_honorarios.php?modo=cambiar">Cambiar contraseña</a></p>
</main></div></html>
