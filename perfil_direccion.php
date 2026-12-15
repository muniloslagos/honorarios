<?php
declare(strict_types=1);
require_once __DIR__ . '/src/auth.php';
require_once __DIR__ . '/src/honorario_data.php';

$auth = requireRole(ROLE_HONORARIO);
$user = ensureHonorarioDbUser($auth);
$pdo = db();
$directions = [];
$error = '';
$_SESSION['direction_csrf'] ??= bin2hex(random_bytes(32));
$available = "is_active=1 AND NULLIF(sgd_mailbox_id,'') IS NOT NULL AND NULLIF(sgd_document_type_id,'') IS NOT NULL";
try {
    $directions = $pdo->query("SELECT id,name FROM directions WHERE $available ORDER BY name")->fetchAll();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['direction_csrf'], (string) ($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('El formulario venció. Vuelve a abrirlo.');
        }
        $id = (int) ($_POST['direction_id'] ?? 0);
        $check = $pdo->prepare("SELECT id FROM directions WHERE id=? AND $available");
        $check->execute([$id]);
        if (!$check->fetchColumn()) throw new RuntimeException('Selecciona una dirección con buzón habilitado.');
        $pdo->prepare("UPDATE system_users SET direction_id=? WHERE id=? AND role='HONORARIO' AND is_active=1")
            ->execute([$id, (int)$user['id']]);
        redirectTo('perfil_direccion.php?saved=1');
    }
} catch (PDOException $e) {
    $error = ($e->errorInfo[1] ?? null) == 1054 ? 'Falta aplicar la migración 018.' : 'No fue posible consultar o guardar la dirección.';
} catch (RuntimeException $e) {
    $error = $e->getMessage();
}
?>
<!doctype html>
<html lang="es"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Mi perfil | Honorarios</title>
<style>body{font:16px system-ui;background:#f3f7fb;color:#17324a;margin:0}main{max-width:680px;margin:24px auto;background:#fff;padding:24px}label{display:block;margin:10px 0}button,select{font:inherit;padding:8px;max-width:100%}</style>
<link rel="stylesheet" href="assets/honorario-navigation.css">
<div class="honorario-layout">
<?php $honorarioActivePage = 'perfil_direccion.php'; require __DIR__ . '/src/honorario_navigation.php'; ?>
<main>
<?php require __DIR__ . '/src/municipal_brand.php'; ?>
<a href="dashboard.php">Volver</a>
<h1>Mi perfil</h1>
<?php if ($error !== ''): ?><p role="alert"><?=htmlspecialchars($error)?></p><?php elseif (isset($_GET['saved'])): ?><p role="status">Dirección guardada.</p><?php endif; ?>
<?php if ($directions): ?>
<form method="post">
<input type="hidden" name="csrf" value="<?=htmlspecialchars($_SESSION['direction_csrf'])?>">
<label for="direction_id">Mi dirección</label>
<select id="direction_id" name="direction_id" required><option value="">Seleccionar</option>
<?php foreach ($directions as $d): ?><option value="<?=(int)$d['id']?>" <?=(int)$d['id'] === (int)($user['direction_id'] ?? 0) ? 'selected' : ''?>><?=htmlspecialchars($d['name'])?></option><?php endforeach; ?>
</select>
<button>Guardar</button>
</form>
<?php elseif ($error === ''): ?><p>No hay direcciones activas con un buzón asignado. Comunícate con el administrador.</p><?php endif; ?>
</main></div></html>
