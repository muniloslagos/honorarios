<?php
declare(strict_types=1);
require_once __DIR__ . '/src/auth.php';
require_once __DIR__ . '/src/admin_navigation.php';
require_once __DIR__ . '/src/mailer.php';

$admin = requireRole(ROLE_ADMIN);
$pdo = db();
$directions = $pdo->query('SELECT id,name FROM directions WHERE is_active=1 ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
$_SESSION['admin_messages_csrf'] ??= bin2hex(random_bytes(32));
$esc = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$post = static fn(string $key): string => is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
$audience = $post('audience');
$subject = $post('subject');
$message = $post('message');
$preview = null;
$error = '';
$result = $_SESSION['admin_messages_result'] ?? null;
unset($_SESSION['admin_messages_result']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($_SESSION['admin_messages_csrf'], $post('csrf'))) {
            throw new RuntimeException('El formulario venció. Vuelve a abrirlo.');
        }
        $all = $audience === 'all';
        $directionId = filter_var($audience, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$all && ($directionId === false || !isset($directions[$directionId]))) {
            throw new RuntimeException('Selecciona una dirección, departamento o todos los usuarios.');
        }
        if ($subject === '' || mb_strlen($subject, 'UTF-8') > 160 || preg_match('/[\r\n]/', $subject)
            || $message === '' || mb_strlen($message, 'UTF-8') > 5000) {
            throw new RuntimeException('Ingresa un asunto de hasta 160 caracteres y un mensaje de hasta 5.000.');
        }
        $stmt = $pdo->prepare("SELECT full_name,email FROM system_users WHERE is_active=1"
            . ($all ? '' : ' AND direction_id=?') . ' ORDER BY id');
        $stmt->execute($all ? [] : [$directionId]);
        $recipients = [];
        $skipped = 0;
        foreach ($stmt as $user) {
            $email = trim((string) $user['email']);
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                ++$skipped;
                continue;
            }
            $recipients[strtolower($email)] ??= [$email, $user['full_name']];
        }
        if (!$recipients) throw new RuntimeException('No hay destinatarios con correo válido para esta selección.');
        $fingerprint = hash('sha256', serialize([$admin['run'], $audience, $subject, $message, $recipients]));
        if ($post('action') === 'preview') {
            $token = bin2hex(random_bytes(32));
            $_SESSION['admin_messages_pending'] = ['token' => $token, 'fingerprint' => $fingerprint, 'expires' => time() + 600];
            $preview = ['token' => $token, 'count' => count($recipients), 'skipped' => $skipped,
                'audience' => $all ? 'Todos los usuarios habilitados' : $directions[$directionId]];
        } elseif ($post('action') === 'send') {
            $pending = $_SESSION['admin_messages_pending'] ?? [];
            if (($pending['expires'] ?? 0) < time()
                || !hash_equals($pending['token'] ?? '', $post('token'))
                || !hash_equals($pending['fingerprint'] ?? '', $fingerprint)) {
                throw new RuntimeException('La confirmación venció o cambió el mensaje o sus destinatarios. Revisa el envío nuevamente.');
            }
            $smtp = getSmtpSettings($pdo);
            if (!$smtp || (int) $smtp['is_enabled'] !== 1) {
                throw new RuntimeException('Habilita el envío en Configuración SMTP antes de continuar.');
            }
            unset($_SESSION['admin_messages_pending']);
            session_write_close();
            $sent = $failed = 0;
            $html = '<div>' . nl2br($esc($message), false) . '</div>';
            foreach ($recipients as [$email, $name]) {
                try {
                    sendSmtpMail($email, (string) $name, $subject, $html, $message);
                    ++$sent;
                } catch (Throwable $e) {
                    ++$failed;
                }
            }
            session_start();
            $_SESSION['admin_messages_result'] = ['sent' => $sent, 'failed' => $failed];
            redirectTo('admin_mensajes.php');
        } else {
            throw new RuntimeException('Acción no válida.');
        }
    } catch (PDOException $e) {
        $error = 'No fue posible consultar los destinatarios.';
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }
}
?>
<!doctype html>
<html lang="es"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Mensajes | Administración</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f3f7fb;color:#17324a;font:16px system-ui,sans-serif}
.shell{display:grid;grid-template-columns:240px minmax(0,1fr);min-height:100vh}
aside{background:#fff;border-right:1px solid #dce8f3;padding:20px}.admin-menu a,.admin-menu summary{display:block;padding:9px 10px;color:#17324a;text-decoration:none;border-radius:8px;cursor:pointer}
.admin-menu .active{background:#e8f4f6;color:#086374;font-weight:700}.submenu{margin-left:12px}
main{padding:clamp(16px,3vw,32px);max-width:950px}.card{background:#fff;border:1px solid #dce8f3;border-radius:14px;padding:20px;margin-bottom:16px}
label{display:grid;gap:6px;margin-bottom:16px;font-weight:650}input,textarea,select,button{font:inherit;padding:9px 12px;border:1px solid #b8cddd;border-radius:8px;min-width:0}
textarea{resize:vertical}button{background:#086779;color:#fff;cursor:pointer;font-weight:650}.message-body{white-space:pre-wrap;overflow-wrap:anywhere}
.muted{color:#49647a}.error{color:#8c2420}@media(max-width:700px){.shell{grid-template-columns:1fr}}
</style></head><body>
<div class="shell">
<aside><h2>Sistema Honorarios</h2><?php renderAdminNavigation('messages'); ?></aside>
<main>
<h1>Mensajes</h1>
<p class="muted">Envía un correo individual a cada usuario habilitado de una unidad o a todos los usuarios habilitados.</p>
<?php if ($error !== ''): ?><p class="card error" role="alert"><?=$esc($error)?></p><?php endif; ?>
<?php if ($result): ?><p class="card" role="status">Aceptados por SMTP: <?=(int) $result['sent']?>. No enviados: <?=(int) $result['failed']?>.</p><?php endif; ?>
<form class="card" method="post">
    <input type="hidden" name="csrf" value="<?=$esc($_SESSION['admin_messages_csrf'])?>">
    <label>Destinatarios<select name="audience" required>
        <option value="">Selecciona los destinatarios</option>
        <option value="all" <?=$audience === 'all' ? 'selected' : ''?>>Todos los usuarios habilitados</option>
        <?php foreach ($directions as $id => $name): ?>
            <option value="<?=(int) $id?>" <?=$audience === (string) $id ? 'selected' : ''?>><?=$esc($name)?></option>
        <?php endforeach; ?>
    </select></label>
    <label>Asunto<input name="subject" maxlength="160" required value="<?=$esc($subject)?>"></label>
    <label>Mensaje<textarea name="message" rows="8" maxlength="5000" required><?=$esc($message)?></textarea></label>
    <button name="action" value="preview">Revisar envío</button>
</form>
<?php if ($preview): ?>
<section class="card">
    <h2>Confirmar envío</h2>
    <p><strong><?=$esc($preview['audience'])?></strong> · <?=(int) $preview['count']?> destinatarios únicos.</p>
    <?php if ($preview['skipped']): ?><p><?=(int) $preview['skipped']?> usuarios sin un correo válido quedarán fuera.</p><?php endif; ?>
    <p><strong>Asunto:</strong> <?=$esc($subject)?></p>
    <p class="message-body"><?=$esc($message)?></p>
    <form method="post">
        <?php foreach (['csrf'=>$_SESSION['admin_messages_csrf'], 'token'=>$preview['token'], 'audience'=>$audience, 'subject'=>$subject] as $key=>$value): ?>
        <input type="hidden" name="<?=$key?>" value="<?=$esc($value)?>">
        <?php endforeach; ?>
        <textarea name="message" hidden><?=$esc($message)?></textarea>
        <button name="action" value="send">Confirmar y enviar</button>
    </form>
</section>
<?php endif; ?>
</main></div></body></html>
