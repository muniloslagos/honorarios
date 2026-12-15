<?php
$honorarioTopbarTitle = [
    'dashboard.php' => 'Inicio',
    'convenios.php' => 'Convenios',
    'editar_convenio.php' => 'Editar convenio',
    'decretos.php' => 'Decretos',
    'perfil_direccion.php' => 'Mi perfil',
    'informe_mensual.php' => 'Informe mensual',
][basename($_SERVER['SCRIPT_NAME'] ?? '')] ?? 'Honorarios';
?>
<header class="honorario-topbar">
    <span class="honorario-topbar-brand">
        <svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><path d="M9 22V12h6v10"/>
        </svg>
        <?= htmlspecialchars($honorarioTopbarTitle, ENT_QUOTES, 'UTF-8') ?>
    </span>
    <a class="honorario-topbar-logout" href="logout.php">Cerrar sesión</a>
</header>
