<?php
$honorarioNavigationItems = [
    ['dashboard.php', 'Inicio', 'Home'],
    ['decretos.php', 'Mis decretos', 'Activo'],
    ['convenios.php', 'Mis convenios', 'Activo'],
    ['perfil_direccion.php', 'Mi perfil', ''],
    ['informe_mensual.php', 'Informe mensual', 'Prioridad'],
    [null, 'Carga PDF firmado', 'Prox.'],
    [null, 'Historial', 'Prox.'],
];
?>
<aside class="honorario-sidebar">
    <img class="honorario-sidebar-logo" src="assets/logo2025.png" alt="Municipalidad de Los Lagos" width="400" height="219">
    <h2>Personal a Honorarios</h2>
    <p>Panel del perfil Honorario</p>
    <nav class="honorario-menu" aria-label="Menú principal de Honorarios">
        <?php foreach ($honorarioNavigationItems as [$path, $label, $tag]): ?>
            <?php if ($path !== null): ?>
                <a class="honorario-menu-link" href="<?= $path ?>"<?= $path === $honorarioActivePage ? ' aria-current="page"' : '' ?>>
            <?php else: ?>
                <span class="honorario-menu-link" aria-disabled="true">
            <?php endif; ?>
                <?= $label ?><?php if ($tag !== ''): ?> <span class="honorario-menu-tag"><?= $tag ?></span><?php endif; ?>
            <?= $path !== null ? '</a>' : '</span>' ?>
        <?php endforeach; ?>
    </nav>
</aside>
