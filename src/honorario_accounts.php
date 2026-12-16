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
        sendSmtpMail($account['recovery_email'], $account['full_name'], 'Configura tu contraseña de Honorarios',
            '<p>Usa este enlace de un solo uso. Si solicitas otro, el enlace anterior dejará de funcionar.</p><p><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">Crear o restablecer contraseña</a></p>',
            "Enlace de un solo uso. Si solicitas otro, el enlace anterior dejará de funcionar:\n" . $url);
    } catch (Throwable $e) {
        db()->prepare('UPDATE honorario_accounts SET token_hash=NULL,expires_at=NULL WHERE user_id=? AND token_hash=?')->execute([$account['user_id'], $digest]);
        throw new RuntimeException('No se pudo enviar el correo. Revisa la configuración SMTP e intenta en cinco minutos.');
    }
}
