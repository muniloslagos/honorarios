-- Estados externos: el informe no debe aparecer en el buzón local de director.
ALTER TABLE monthly_reports
  MODIFY COLUMN status ENUM('BORRADOR','ENVIADO','OBSERVADO','APROBADO','RECHAZADO','APROBADO_PAGO','SGD_PENDIENTE','ENVIADO_SGD') NOT NULL DEFAULT 'BORRADOR';
