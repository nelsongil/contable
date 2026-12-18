-- Migración: facturas rectificativas
-- Fecha: 2026-12-18
-- Propósito: registrar facturas rectificativas por diferencias. La factura
-- original se conserva y sigue contando en su periodo; la rectificativa
-- lleva su propio número y recoge el delta (puede ser negativo), de modo
-- que la suma de ambas da el importe correcto.
-- Idempotente: segura para ejecutar varias veces.

ALTER TABLE facturas_emitidas
ADD COLUMN IF NOT EXISTS tipo_factura ENUM('normal','rectificativa') NOT NULL DEFAULT 'normal' AFTER estado;

ALTER TABLE facturas_emitidas
ADD COLUMN IF NOT EXISTS rectifica_a INT NULL DEFAULT NULL AFTER tipo_factura;

ALTER TABLE facturas_emitidas
ADD COLUMN IF NOT EXISTS motivo_rectificacion VARCHAR(300) NULL DEFAULT NULL AFTER rectifica_a;
