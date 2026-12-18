-- Migración: facturas proforma
-- Fecha: 2026-12-18
-- Propósito: añadir documentos proforma, que no son facturas fiscales. No
-- consumen número de la serie fiscal, no computan en libros ni modelos y
-- se pueden convertir en un borrador de factura conservando el histórico.
-- Idempotente y autosuficiente: no depende del orden respecto a la
-- migración de rectificativas.

-- Columna de tipo de documento. Se crea con el enum completo si aún no
-- existe (instalaciones antiguas) y se amplía si ya existía.
ALTER TABLE facturas_emitidas
ADD COLUMN IF NOT EXISTS tipo_factura ENUM('normal','rectificativa','proforma') NOT NULL DEFAULT 'normal' AFTER estado;

ALTER TABLE facturas_emitidas
MODIFY COLUMN tipo_factura ENUM('normal','rectificativa','proforma') NOT NULL DEFAULT 'normal';

-- Factura creada a partir de una proforma (NULL si no procede).
ALTER TABLE facturas_emitidas
ADD COLUMN IF NOT EXISTS proforma_origen_id INT NULL DEFAULT NULL;

CREATE INDEX IF NOT EXISTS idx_proforma_origen ON facturas_emitidas (proforma_origen_id);

-- Serie de numeración independiente para proformas.
CREATE TABLE IF NOT EXISTS numeracion_proforma (
    anio        INT NOT NULL,
    ultimo      INT DEFAULT 0,
    PRIMARY KEY (anio)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO numeracion_proforma (anio, ultimo) VALUES (YEAR(CURDATE()), 0);
