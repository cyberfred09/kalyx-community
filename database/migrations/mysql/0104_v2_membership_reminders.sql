-- KALYX CMS - Schema v2 · 0104: membresías (CO-d) · aviso de caducidad enviado · MySQL 8.0+ / MariaDB 10.6+
-- Marca cuándo se avisó de que la membresía caduca en 7 días, para no repetir el correo.
-- Al alargarla (renovación o alta manual) se vuelve a NULL.
ALTER TABLE user_memberships ADD COLUMN reminded_at BIGINT NULL;
