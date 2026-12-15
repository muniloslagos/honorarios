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
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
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
                $account = $run !== '' ? honorarioAccountFind($run) : null;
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
            if (strlen($password) > 72 || mb_strlen($password, 'UTF-8') < 12 || str_contains($password, "\0") || $password !== $value('confirm')) {
                throw new RuntimeException('Usa una contraseña de al menos 12 caracteres (máximo 72 bytes) y confirma que coincida.');
            }
            $hash = password_hash($password, PASSWORD_DEFAULT);
            if ($mode === 'token') {
                if (!preg_match('/^[a-f0-9]{64}$/D', $token)) throw new RuntimeException('El enlace no es válido o ya venció.');
                $stmt = $pdo->prepare("UPDATE honorario_accounts a JOIN system_users u ON u.id=a.user_id SET a.password_hash=?, a.token_hash=NULL,a.expires_at=NULL WHERE a.token_hash=? AND a.expires_at>UTC_TIMESTAMP() AND u.is_active=1 AND u.role='HONORARIO'");
                $stmt->execute([$hash, hash('sha256', $token)]);
                if (!$stmt->rowCount()) throw new RuntimeException('El enlace no es válido, ya se usó o venció.');
            } else {
                $account = honorarioAccountFind((string)$actor['run']);
                if (!$account || (int)$account['is_active'] !== 1 || !password_verify($value('current'), (string)$account['password_hash'])) {
                    throw new RuntimeException('La contraseña actual no coincide o tu cuenta individual aún no está activada.');
                }
                $stmt = $pdo->prepare('UPDATE honorario_accounts SET password_hash=?,token_hash=NULL,expires_at=NULL WHERE user_id=? AND BINARY password_hash=?');
                $stmt->execute([$hash, $account['user_id'], $account['password_hash']]);
                if (!$stmt->rowCount()) throw new RuntimeException('La contraseña cambió. Vuelve a intentarlo.');
            }
            $message = 'Contraseña actualizada. Ya puedes ingresar con tu RUN y la nueva contraseña.';
            $completed = true;
        }
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        if ($mode !== 'recuperar') {
            $error = get_class($e) === RuntimeException::class ? $e->getMessage() : 'No fue posible completar la operación. Verifica que se haya aplicado la migración 021.';
        }
    }
}
$title = ['alta'=>'Activar acceso a Honorarios','recuperar'=>'Recuperar contraseña','cambiar'=>'Cambiar contraseña','token'=>'Crear nueva contraseña'][$mode];
?>
<!doctype html>
<html lang="es">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=$esc($title)?></title>
<style>
body{margin:0;background:#f3f7fb;color:#17324a;font:16px system-ui}main{max-width:520px;margin:36px auto;padding:24px;background:#fff;border:1px solid #dce8f3;border-radius:16px}form{display:grid;gap:12px}label{display:grid;gap:5px;font-weight:600}input,button{font:inherit;padding:10px;border:1px solid #b8cddd;border-radius:8px;min-width:0}button{background:#086779;color:#fff;cursor:pointer}[role=alert]{color:#8c2420}
</style>
<main>
<h1><?=$esc($title)?></h1>
<?php if ($error !== ''): ?><p role="alert"><?=$esc($error)?></p><?php endif; ?>
<?php if ($message !== ''): ?><p role="status"><?=$esc($message)?></p><?php endif; ?>
<?php if (!$completed): ?>
<form method="post">
<input type="hidden" name="csrf" value="<?=$esc($_SESSION['honorario_account_csrf'])?>">
<?php if (in_array($mode, ['alta','recuperar'], true)): ?>
<label>RUN con guion<input name="run" maxlength="12" autocomplete="username" required></label>
<?php endif; ?>
<?php if ($mode === 'alta'): ?>
<label>Nombre completo<input name="name" maxlength="180" required></label>
<label>Correo de activación y recuperación<input name="email" type="email" maxlength="180" required></label>
<?php elseif (in_array($mode, ['cambiar','token'], true)): ?>
<?php if ($mode === 'cambiar'): ?><label>Contraseña actual<input type="password" name="current" autocomplete="current-password" required></label><?php endif; ?>
<label>Nueva contraseña (mínimo 12 caracteres)<input type="password" name="password" autocomplete="new-password" minlength="12" required></label>
<label>Confirmar contraseña<input type="password" name="confirm" autocomplete="new-password" minlength="12" required></label>
<?php endif; ?>
<button type="submit"><?=in_array($mode,['alta','recuperar'],true) ? 'Enviar enlace' : 'Guardar contraseña'?></button>
</form>
<?php endif; ?>
<p><a href="<?=$mode === 'cambiar' ? 'perfil_direccion.php' : ($mode === 'alta' ? homePathForRole((string)$actor['role']) : 'login.php')?>">Volver</a></p>
</main>
</html>
