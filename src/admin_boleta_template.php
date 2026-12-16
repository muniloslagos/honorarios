<form method="post" class="smtp-form" id="boleta-template-form">
    <h2>Plantilla de boleta</h2>
    <?php if (!$boletaTemplate['available']): ?>
        <p>Aplica la migración 020 para configurar las zonas de lectura.</p>
    <?php else: ?>
        <input type="hidden" name="action" value="save_boleta_template">
        <input type="hidden" name="csrf" value="<?=htmlspecialchars($_SESSION['report_workflow_csrf'], ENT_QUOTES, 'UTF-8')?>">
        <label class="switch"><input type="checkbox" name="template_enabled" <?=$boletaTemplate['zones'] ? 'checked' : ''?>> Usar plantilla de lectura rápida</label>
        <p>Abre una boleta de ejemplo y dibuja un rectángulo por campo. Incluye el rótulo y el dato: N.º, Fecha y Total Honorarios (monto bruto, antes de la retención). El PDF de ejemplo no se guarda.</p>
        <label>Boleta de ejemplo <input type="file" accept="application/pdf" id="boleta-template-file"></label>
        <label>Zona para dibujar <select id="boleta-template-field">
            <option value="boleta_number">Número</option><option value="boleta_date">Fecha</option><option value="boleta_amount">Total Honorarios</option>
        </select></label>
        <p id="boleta-template-status" role="status"></p>
        <canvas id="boleta-template-preview" hidden style="max-width:100%;height:auto;touch-action:none;cursor:crosshair;border:1px solid #ccd9e3"></canvas>
        <?php foreach (['boleta_number'=>'Número', 'boleta_date'=>'Fecha', 'boleta_amount'=>'Total Honorarios'] as $field => $name): ?>
            <fieldset data-boleta-zone="<?=$field?>" style="margin:12px 0">
                <legend><button class="btn light" type="button" data-mark-zone="<?=$field?>" aria-pressed="false">Marcar <?=$name?></button> · coordenadas en %</legend>
                <div class="smtp-grid">
                    <?php foreach (['x'=>'Izquierda', 'y'=>'Arriba', 'w'=>'Ancho', 'h'=>'Alto'] as $coordinate => $label): ?>
                        <label><?=$label?><input type="number" min="0" max="100" step="0.01" name="zones[<?=$field?>][<?=$coordinate?>]" value="<?=htmlspecialchars((string) ($boletaTemplate['zones'][$field][$coordinate] ?? ''), ENT_QUOTES, 'UTF-8')?>"></label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
        <?php endforeach; ?>
        <div class="smtp-actions">
            <button class="btn" type="submit">Guardar plantilla</button>
            <button class="btn light" type="button" id="boleta-template-test" disabled>Probar lectura</button>
        </div>
        <p>La prueba usa la boleta de ejemplo y las zonas actuales, aunque aún no hayas guardado la plantilla.</p>
        <p id="boleta-template-test-status" role="status"></p>
        <dl id="boleta-template-test-results" hidden>
            <dt>Número de boleta</dt><dd data-test-result="boleta_number"></dd>
            <dt>Fecha de boleta</dt><dd data-test-result="boleta_date"></dd>
            <dt>Total Honorarios (monto bruto)</dt><dd data-test-result="boleta_amount"></dd>
        </dl>
        <script type="module" src="assets/admin-boleta-template.mjs?v=total-honorarios-fila"></script>
    <?php endif; ?>
</form>
