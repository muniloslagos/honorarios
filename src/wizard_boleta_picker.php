<input type="file" id="wizard-boleta-pdf" name="boleta_pdf" accept="application/pdf" data-pdf-picker
       data-saved-pdf-name="<?=htmlspecialchars((string) ($selectedBoletaFile['original_name'] ?? ''), ENT_QUOTES, 'UTF-8')?>"
       <?=$selectedIsConvenio && $selectedBoletaFile === null ? 'required' : ''?>>
<div>
    <button class="btn btn-ghost btn-sm" type="button" id="wizard-boleta-preview"
            data-saved-url="<?=$selectedBoletaFile === null ? '' : '?action=view_document_pdf&amp;type=BOLETA&amp;report_id=' . (int) $selectedReportId?>"
            <?=$selectedBoletaFile === null ? 'hidden' : ''?>>Vista previa</button>
</div>
