-- ============================================================
-- Migración: escaneo de facturas de compra con IA
-- Fecha: 2026-12-09
-- Idempotente: segura para ejecutar varias veces
-- ============================================================

-- ------------------------------------------------------------
-- 1. Líneas de facturas recibidas
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS facturas_recibidas_lineas (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    factura_id  INT NOT NULL,
    orden       INT DEFAULT 0,
    cantidad    DECIMAL(10,3) DEFAULT 1.000,
    descripcion VARCHAR(300) NOT NULL,
    precio      DECIMAL(12,4) DEFAULT 0.0000,
    total       DECIMAL(12,2) DEFAULT 0.00,
    INDEX idx_fr_lineas_factura (factura_id),
    CONSTRAINT fk_fr_lineas_factura FOREIGN KEY (factura_id)
        REFERENCES facturas_recibidas(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 2. Origen y metadatos de la extracción
-- ------------------------------------------------------------
ALTER TABLE facturas_recibidas
    ADD COLUMN IF NOT EXISTS origen VARCHAR(20) NOT NULL DEFAULT 'manual' AFTER notas,
    ADD COLUMN IF NOT EXISTS confianza DECIMAL(4,3) NULL AFTER origen,
    ADD COLUMN IF NOT EXISTS modelo_ia VARCHAR(100) NULL AFTER confianza;

-- Año fiscal efectivo: permite mover una factura a un trimestre de otro año.
-- NULL = usar YEAR(fecha) (comportamiento anterior).
ALTER TABLE facturas_recibidas
    ADD COLUMN IF NOT EXISTS anio_fiscal INT NULL AFTER trimestre_manual;

-- ------------------------------------------------------------
-- 3. Índices
-- ------------------------------------------------------------
CREATE INDEX IF NOT EXISTS idx_fr_prov_num
    ON facturas_recibidas (proveedor_nif, numero);

CREATE INDEX IF NOT EXISTS idx_fr_anio_fiscal
    ON facturas_recibidas (anio_fiscal);

-- ------------------------------------------------------------
-- 4. Registro de uso de la IA (sin datos del documento)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS ia_uso (
    id                BIGINT AUTO_INCREMENT PRIMARY KEY,
    usuario_id        INT NULL,
    modelo            VARCHAR(100) NOT NULL,
    latencia_ms       INT NULL,
    prompt_tokens     INT NULL,
    completion_tokens INT NULL,
    estado            VARCHAR(40) NOT NULL,
    creado_en         TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ia_uso_creado (creado_en),
    INDEX idx_ia_uso_usuario (usuario_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- Fin de la migración
-- ------------------------------------------------------------
