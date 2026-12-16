<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';

function honorarioAccountRun(string $value): string
{
    $run = strtoupper(str_replace('.', '', trim($value)));
    return preg_match('/^[0-9]{1,8}-[0-9K]$/D', $run) ? $run : '';
}

function honorarioAccountFind(string $run): ?array
{
    $stmt = db()->prepare("SELECT a.*, u.run, u.full_name, u.profession_experience, u.is_active FROM honorario_accounts a JOIN system_users u ON u.id=a.user_id WHERE u.run=? AND u.role='HONORARIO'");
    $stmt->execute([$run]);
    return $stmt->fetch() ?: null;
}

function honorarioAccountFindByEmail(string $email): ?array
{
    $email = trim($email);
    if (strlen($email) > 180 || !filter_var($email, FILTER_VALIDATE_EMAIL)) return null;
    $stmt = db()->prepare("SELECT a.*,u.run,u.full_name,u.profession_experience,u.is_active
        FROM honorario_accounts a JOIN system_users u ON u.id=a.user_id
        WHERE LOWER(a.recovery_email)=LOWER(?) AND u.role='HONORARIO' LIMIT 2");
    $stmt->execute([$email]);
    $rows = $stmt->fetchAll();
    return count($rows) === 1 ? $rows[0] : null;
}

function honorarioAccountEmail(array $account, string $url): array
{
    $activation = $account['password_hash'] === null;
    $name = trim((string) ($account['full_name'] ?? ''));
    $greeting = $name !== '' ? 'Hola, ' . $name . ':' : 'Hola:';
    $subject = $activation
        ? 'Bienvenida al Sistema de Honorarios | Activa tu cuenta'
        : 'Recupera tu contraseña del Sistema de Honorarios';
    $action = $activation ? 'Activar mi cuenta' : 'Restablecer mi contraseña';
    $intro = $activation
        ? 'Te damos la bienvenida al Sistema de Honorarios de la Municipalidad de Los Lagos. En esta plataforma podrás registrar tus convenios y decretos, preparar tus informes mensuales de actividades y consultar los documentos asociados.'
        : 'Recibimos una solicitud para restablecer tu contraseña del Sistema de Honorarios.';
    $instruction = $activation
        ? 'Para comenzar, completa tus datos y crea tu contraseña.'
        : 'Abre el enlace para crear una nueva contraseña. Si no solicitaste el cambio, puedes ignorar este correo.';
    $after = $activation ? 'Una vez activada tu cuenta, podrás ingresar con tu correo registrado y la contraseña que creaste. ' : '';
    $notice = $after . 'El enlace es personal y de un solo uso. Si solicitas uno nuevo, el anterior dejará de funcionar.';
    $esc = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = '<p>' . $esc($greeting) . '</p><p>' . $esc($intro) . '</p><p>' . $esc($instruction)
        . '</p><p><a href="' . $esc($url) . '">' . $esc($action) . '</a></p><p>' . $esc($notice)
        . '</p><p>Saludos,<br><strong>Municipalidad de Los Lagos</strong><br>Sistema de Honorarios</p>';
    $text = implode("\n\n", [$greeting, $intro, $instruction, $action . ': ' . $url, $notice,
        "Saludos,\nMunicipalidad de Los Lagos\nSistema de Honorarios"]);
    return [$subject, $html, $text];
}

function honorarioAccountSend(array $account): void
{
    require_once __DIR__ . '/mailer.php';
    $base = rtrim((string)envValue('APP_URL', ''), '/');
    if (!filter_var($base, FILTER_VALIDATE_URL) || parse_url($base, PHP_URL_SCHEME) !== 'https') {
        throw new RuntimeException('El envío requiere configurar APP_URL con HTTPS.');
    }
    $token = bin2hex(random_bytes(32));
    $digest = hash('sha256', $token);
    $stmt = db()->prepare('UPDATE honorario_accounts SET token_hash=?, expires_at=NULL, requested_at=UTC_TIMESTAMP() WHERE user_id=? AND (requested_at IS NULL OR requested_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE))');
    $stmt->execute([$digest, $account['user_id']]);
    if (!$stmt->rowCount()) return;
    $url = $base . '/cuenta_honorarios.php?token=' . $token;
    try {
        [$subject, $html, $text] = honorarioAccountEmail($account, $url);
        sendSmtpMail($account['recovery_email'], $account['full_name'], $subject, $html, $text);
    } catch (Throwable $e) {
        db()->prepare('UPDATE honorario_accounts SET token_hash=NULL,expires_at=NULL WHERE user_id=? AND token_hash=?')->execute([$account['user_id'], $digest]);
        throw new RuntimeException('No se pudo enviar el correo. Revisa la configuración SMTP e intenta en cinco minutos.');
    }
}
