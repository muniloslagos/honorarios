-- Conserva el período de actividades y el firmante elegido por cada informe.
-- Los informes existentes conservan sus datos y sus PDF.
ALTER TABLE monthly_reports
  ADD COLUMN activity_period_start DATE NULL,
  ADD COLUMN activity_period_end DATE NULL,
  ADD COLUMN paper_signer_profile_id BIGINT UNSIGNED NULL;
