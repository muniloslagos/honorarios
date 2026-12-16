<?php
declare(strict_types=1);
require_once __DIR__ . '/src/auth.php';
require_once __DIR__ . '/src/honorario_accounts.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
$mode = isset($_GET['token']) ? 'token' : ($_GET['modo'] ?? 'recuperar');
if (!in_array($mode, ['token', 'recuperar', 'cambiar', 'alta'], true)) {
    http_response_code(404);
    exit;
}
$actor = null;
if ($mode === 'cambiar') $actor = requireRole(ROLE_HONORARIO);
if ($mode === 'alta') {
    $actor = requireLogin();
    if (!in_array($actor['role'] ?? '', [ROLE_ADMIN, ROLE_RRHH], true)) {
        http_response_code(403);
        exit('No tienes permisos.');
    }
}
$_SESSION['honorario_account_csrf'] ??= bin2hex(random_bytes(32));
$esc = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$value = static fn(string $field): string => is_string($_POST[$field] ?? null) ? $_POST[$field] : '';
$token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
$message = '';
$error = '';
$completed = false;
$tokenAccount = null;
$activation = false;
$directions = [];
$directionFilter = "is_active=1 AND NULLIF(sgd_mailbox_id,'') IS NOT NULL AND NULLIF(sgd_document_type_id,'') IS NOT NULL";
if ($mode === 'token') {
    try {
        if (preg_match('/^[a-f0-9]{64}$/D', $token)) {
            $lookup = db()->prepare("SELECT a.recovery_email,a.password_hash,u.run,u.first_names,u.last_names,u.email,u.phone,u.profession_experience,u.direction_id
                FROM honorario_accounts a JOIN system_users u ON u.id=a.user_id
                WHERE a.token_hash=? AND (a.expires_at IS NULL OR a.expires_at>UTC_TIMESTAMP()) AND u.is_active=1 AND u.role='HONORARIO'");
            $lookup->execute([hash('sha256', $token)]);
            $tokenAccount = $lookup->fetch() ?: null;
        }
        if (!$tokenAccount) {
            $error = 'El enlace ya no es válido. Solicita uno nuevo.';
        } elseif ($activation = ($tokenAccount['password_hash'] === null)) {
            $directions = db()->query("SELECT id,name,mailbox_type FROM directions WHERE $directionFilter ORDER BY name")->fetchAll();
            if (!$directions) $error = 'No hay direcciones habilitadas. Contacta a Administración para completar tu registro.';
        }
    } catch (PDOException $e) {
        $error = 'No se pudo abrir el formulario. Contacta a Administración.';
    }
}
$activationFields = [
    'first_names' => ['Nombres', 120, 'text', 'given-name'],
    'last_names' => ['Apellidos', 120, 'text', 'family-name'],
    'email' => ['Correo de contacto', 180, 'email', 'email'],
    'phone' => ['Teléfono', 30, 'tel', 'tel'],
    'profession_experience' => ['Profesión, oficio o experiencia', 255, 'text', 'organization-title'],
];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $error === '') {
    try {
        if (!hash_equals($_SESSION['honorario_account_csrf'], $value('csrf'))) {
            throw new RuntimeException('La sesión del formulario venció. Vuelve a abrirlo.');
        }
        $pdo = db();
        $run = honorarioAccountRun($value('run'));
        if ($mode === 'recuperar') {
            $message = 'Si existe una cuenta habilitada, recibirás un enlace en su correo registrado.';
            if (time() - (int)($_SESSION['honorario_recovery_at'] ?? 0) >= 30) {
                $_SESSION['honorario_recovery_at'] = time();
                $account = honorarioAccountFindByEmail($value('email'));
                if ($account && (int)$account['is_active'] === 1) honorarioAccountSend($account);
            }
        } elseif ($mode === 'alta') {
            $name = trim($value('name'));
            $email = trim($value('email'));
            if ($run === '' || $name === '' || mb_strlen($name, 'UTF-8') > 180 || strlen($email) > 180 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Ingresa un RUN con guion, nombre completo y correo válido.');
            }
            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO system_users (run,full_name,email,role,is_active) VALUES (?,?,?,'HONORARIO',1) ON DUPLICATE KEY UPDATE id=id")->execute([$run,$name,$email]);
            $stmt = $pdo->prepare("SELECT id,is_active FROM system_users WHERE run=? AND role='HONORARIO' FOR UPDATE");
            $stmt->execute([$run]);
            $user = $stmt->fetch();
            if (!$user || (int)$user['is_active'] !== 1) throw new RuntimeException('La cuenta de Honorarios no está activa.');
            $duplicateEmail = $pdo->prepare('SELECT 1 FROM honorario_accounts WHERE LOWER(recovery_email)=LOWER(?) AND user_id<>? LIMIT 1');
            $duplicateEmail->execute([$email, $user['id']]);
            if ($duplicateEmail->fetchColumn()) throw new RuntimeException('Ese correo ya está registrado para otra cuenta de Honorarios.');
            $pdo->prepare('INSERT INTO honorario_accounts (user_id,recovery_email) VALUES (?,?) ON DUPLICATE KEY UPDATE user_id=user_id')->execute([$user['id'],$email]);
            $account = honorarioAccountFind($run);
            if (!$account || strcasecmp($account['recovery_email'], $email) !== 0 || $account['password_hash'] !== null) {
                throw new RuntimeException('La cuenta ya tiene credenciales o un correo de activación registrado.');
            }
            $pdo->commit();
            honorarioAccountSend($account);
            $message = 'Invitación registrada. Si ya se envió recientemente, espera cinco minutos antes de reenviarla.';
        } else {
            $password = $value('password');
            if ($password === '' || strlen($password) > 72 || str_contains($password, "\0") || $password !== $value('confirm')) {
                throw new RuntimeException('Ingresa una contraseña de hasta 72 bytes y confirma que coincida.');
            }
            $hash = password_hash($password, PASSWORD_DEFAULT);
            if ($mode === 'token') {
                $validToken = "a.token_hash=? AND (a.expires_at IS NULL OR a.expires_at>UTC_TIMESTAMP()) AND u.is_active=1 AND u.role='HONORARIO'";
                if ($activation) {
                    $profile = [];
                    foreach ($activationFields as $key => [$label, $max]) {
                        $profile[$key] = trim($value($key));
                        if ($profile[$key] === '' || mb_strlen($profile[$key], 'UTF-8') > $max) {
                            throw new RuntimeException("Completa el campo $label (máximo $max caracteres).");
                        }
                    }
                    $fullName = $profile['first_names'] . ' ' . $profile['last_names'];
                    if (mb_strlen($fullName, 'UTF-8') > 180 || !filter_var($profile['email'], FILTER_VALIDATE_EMAIL)) {
                        throw new RuntimeException('Ingresa un correo válido y un nombre completo de hasta 180 caracteres.');
                    }
                    $directionId = (int) $value('direction_id');
                    if (!in_array($directionId, array_map('intval', array_column($directions, 'id')), true)) {
                        throw new RuntimeException('Selecciona una dirección habilitada.');
                    }
                    $stmt = $pdo->prepare("UPDATE honorario_accounts a JOIN system_users u ON u.id=a.user_id
                        JOIN (SELECT id FROM directions WHERE $directionFilter) d ON d.id=?
                        SET a.password_hash=?,a.token_hash=NULL,a.expires_at=NULL,u.first_names=?,u.last_names=?,u.full_name=?,u.email=?,u.phone=?,u.profession_experience=?,u.direction_id=d.id
                        WHERE $validToken AND a.password_hash IS NULL");
                    $stmt->execute([$directionId, $hash, $profile['first_names'], $profile['last_names'], $fullName, $profile['email'], $profile['phone'], $profile['profession_experience'], hash('sha256', $token)]);
                } else {
                    $stmt = $pdo->prepare("UPDATE honorario_accounts a JOIN system_users u ON u.id=a.user_id SET a.password_hash=?,a.token_hash=NULL,a.expires_at=NULL WHERE $validToken AND a.password_hash IS NOT NULL");
                    $stmt->execute([$hash, hash('sha256', $token)]);
                }
                if (!$stmt->rowCount()) throw new RuntimeException('El enlace ya no es válido. Solicita uno nuevo.');
            } else {
                $account = honorarioAccountFind((string)$actor['run']);
                if (!$account || (int)$account['is_active'] !== 1 || !password_verify($value('current'), (string)$account['password_hash'])) {
                    throw new RuntimeException('La contraseña actual no coincide o tu cuenta individual aún no está activada.');
                }
                $stmt = $pdo->prepare('UPDATE honorario_accounts SET password_hash=?,token_hash=NULL,expires_at=NULL WHERE user_id=? AND BINARY password_hash=?');
                $stmt->execute([$hash, $account['user_id'], $account['password_hash']]);
                if (!$stmt->rowCount()) throw new RuntimeException('La contraseña cambió. Vuelve a intentarlo.');
            }
            $message = $activation
                ? 'Registro completado. Ya puedes iniciar sesión con tu correo registrado y la contraseña que acabas de crear.'
                : 'Contraseña actualizada. Ya puedes iniciar sesión con tu correo registrado y la nueva contraseña.';
            $completed = true;
        }
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        if ($mode !== 'recuperar') {
            $error = get_class($e) === RuntimeException::class ? $e->getMessage() : 'No fue posible completar la operación. Verifica que se haya aplicado la migración 021.';
        }
    }
}
$title = ['alta'=>'Activar acceso a Honorarios','recuperar'=>'Recuperar contraseña','cambiar'=>'Cambiar contraseña','token'=>$activation ? 'Completa tu registro' : 'Crear nueva contraseña'][$mode];
?>
<!doctype html>
<html lang="es">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=$esc($title)?></title>
<style>
body{margin:0;background:#f3f7fb;color:#17324a;font:16px system-ui}main{max-width:520px;margin:36px auto;padding:24px;background:#fff;border:1px solid #dce8f3;border-radius:16px}form{display:grid;gap:12px}label{display:grid;gap:5px;font-weight:600}input,button{font:inherit;padding:10px;border:1px solid #b8cddd;border-radius:8px;min-width:0}button{background:#086779;color:#fff;cursor:pointer}[role=alert]{color:#8c2420}
form select {
    box-sizing: border-box;
    width: 100%;
    min-width: 0;
    min-height: 43px;
    font: inherit;
    padding: 10px;
    border: 1px solid #b8cddd;
    border-radius: 8px;
    background: #fff;
    color: inherit;
}
</style>
<main>
<h1><?=$esc($activation && $completed ? 'Registro completado' : $title)?></h1>
<?php if ($error !== ''): ?><p role="alert"><?=$esc($error)?></p><?php endif; ?>
<?php if ($message !== ''): ?><p role="status"><?=$esc($message)?></p><?php endif; ?>
<?php if (!$completed && ($mode !== 'token' || ($tokenAccount && (!$activation || $directions)))): ?>
<form method="post">
<input type="hidden" name="csrf" value="<?=$esc($_SESSION['honorario_account_csrf'])?>">
<?php if ($mode === 'alta'): ?>
<label>RUN con guion<input name="run" maxlength="12" autocomplete="username" required></label>
<?php elseif ($mode === 'recuperar'): ?>
<label>Correo registrado<input name="email" type="email" maxlength="180" autocomplete="email" required></label>
<?php endif; ?>
<?php if ($mode === 'alta'): ?>
<label>Nombre completo<input name="name" maxlength="180" required></label>
<label>Correo de activación y recuperación<input name="email" type="email" maxlength="180" required></label>
<?php elseif (in_array($mode, ['cambiar','token'], true)): ?>
<?php if ($activation): ?>
<p><strong>RUN:</strong> <?=$esc($tokenAccount['run'])?><br><strong>Correo de acceso:</strong> <?=$esc($tokenAccount['recovery_email'])?></p>
<?php foreach ($activationFields as $key => [$label, $max, $type, $autocomplete]): ?>
<label><?=$esc($label)?><input name="<?=$key?>" type="<?=$type?>" maxlength="<?=$max?>" autocomplete="<?=$autocomplete?>" required value="<?=$esc($_SERVER['REQUEST_METHOD'] === 'POST' ? $value($key) : (string)($tokenAccount[$key] ?? ($key === 'email' ? $tokenAccount['recovery_email'] : '')))?>"></label>
<?php endforeach; ?>
<label>Dirección o Departamento
<select name="direction_id" required>
<option value="">Selecciona tu dirección o departamento</option>
<?php foreach (['Direcciones' => false, 'Departamentos' => true] as $group => $isDepartment): ?>
<?php $options = array_filter($directions, static fn(array $direction): bool => (($direction['mailbox_type'] ?? '') === 'DEPARTAMENTO') === $isDepartment); ?>
<?php if ($options): ?>
<optgroup label="<?=$esc($group)?>">
<?php foreach ($options as $direction): ?>
<option value="<?=(int)$direction['id']?>" <?=(int)$direction['id'] === (int)($_SERVER['REQUEST_METHOD'] === 'POST' ? $value('direction_id') : $tokenAccount['direction_id']) ? 'selected' : ''?>><?=$esc($direction['name'])?></option>
<?php endforeach; ?>
</optgroup>
<?php endif; ?>
<?php endforeach; ?>
</select></label>
<?php endif; ?>
<?php if ($mode === 'cambiar'): ?><label>Contraseña actual<input type="password" name="current" autocomplete="current-password" required></label><?php endif; ?>
<label>Nueva contraseña<input type="password" name="password" autocomplete="new-password" required></label>
<label>Confirmar contraseña<input type="password" name="confirm" autocomplete="new-password" required></label>
<?php endif; ?>
<button type="submit"><?=in_array($mode,['alta','recuperar'],true) ? 'Enviar enlace' : 'Guardar contraseña'?></button>
</form>
<?php endif; ?>
<?php if ($mode === 'token' && $completed): ?>
<p><a href="login.php">Ir a iniciar sesión</a></p>
<?php else: ?>
<p><a href="<?=$mode === 'cambiar' ? 'perfil_direccion.php' : ($mode === 'alta' ? homePathForRole((string)$actor['role']) : 'login.php')?>">Volver</a></p>
<?php endif; ?>
</main>
</html>
