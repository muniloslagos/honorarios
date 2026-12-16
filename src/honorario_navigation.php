<?php
$honorarioNavigationItems = [
    ['dashboard.php', 'Inicio'],
    ['decretos.php', 'Mis decretos'],
    ['convenios.php', 'Mis convenios'],
    ['informe_mensual.php', 'Informes'],
    ['perfil_direccion.php', 'Mi perfil'],
    [null, 'Historial'],
];
?>
<aside class="honorario-sidebar">
    <img class="honorario-sidebar-logo" src="assets/logo2025.png" alt="Municipalidad de Los Lagos" width="400" height="219">
    <h2>Personal a Honorarios</h2>
    <p>Panel del perfil Honorario</p>
    <nav class="honorario-menu" aria-label="Menú principal de Honorarios">
        <?php foreach ($honorarioNavigationItems as [$path, $label]): ?>
            <?php if ($path !== null): ?>
                <a class="honorario-menu-link" href="<?= $path ?>"<?= $path === $honorarioActivePage ? ' aria-current="page"' : '' ?>>
            <?php else: ?>
                <span class="honorario-menu-link" aria-disabled="true">
            <?php endif; ?>
                <?= $label ?>
            <?= $path !== null ? '</a>' : '</span>' ?>
        <?php endforeach; ?>
    </nav>
</aside>
