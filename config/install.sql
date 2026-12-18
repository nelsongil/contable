-- ============================================================
-- INSTALACIÓN — Libro Contable Autónomo
-- Ejecuta este script en phpMyAdmin de WebEmpresa
-- ============================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ─── Clientes ───────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS clientes (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    nombre      VARCHAR(150) NOT NULL,
    nif         VARCHAR(20),
    direccion   VARCHAR(200),
    ciudad      VARCHAR(100),
    cp          VARCHAR(10),
    provincia   VARCHAR(80),
    telefono    VARCHAR(20),
    email       VARCHAR(100),
    notas       TEXT,
    activo      TINYINT(1) DEFAULT 1,
    creado_en   TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── Proveedores ────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS proveedores (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    nombre      VARCHAR(150) NOT NULL,
    nif         VARCHAR(20),
    direccion   VARCHAR(200),
    ciudad      VARCHAR(100),
    cp          VARCHAR(10),
    provincia   VARCHAR(80),
    telefono    VARCHAR(20),
    email       VARCHAR(100),
    notas       TEXT,
    activo      TINYINT(1) DEFAULT 1,
    creado_en   TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── Facturas emitidas (ventas) ─────────────────────────────
CREATE TABLE IF NOT EXISTS facturas_emitidas (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    numero          VARCHAR(20) NULL UNIQUE,   -- NULL mientras es borrador
    fecha           DATE NOT NULL,
    fecha_vencimiento DATE,
    cliente_id      INT,
    cliente_nombre  VARCHAR(150),   -- copia por si el cliente cambia
    cliente_nif     VARCHAR(20),
    base_imponible  DECIMAL(12,2) DEFAULT 0.00,
    porcentaje_iva  DECIMAL(5,2)  DEFAULT 21.00,
    cuota_iva       DECIMAL(12,2) DEFAULT 0.00,
    porcentaje_irpf DECIMAL(5,2)  DEFAULT 0.00,
    cuota_irpf      DECIMAL(12,2) DEFAULT 0.00,
    total           DECIMAL(12,2) DEFAULT 0.00,
    liquido         DECIMAL(12,2) DEFAULT 0.00,
    notas           TEXT,
    estado          ENUM('borrador','emitida','pagada','cancelada') DEFAULT 'borrador',
    emitida_en      DATETIME NULL,
    tipo_factura    ENUM('normal','rectificativa','proforma') NOT NULL DEFAULT 'normal',
    rectifica_a     INT NULL,               -- id de la factura original
    motivo_rectificacion VARCHAR(300) NULL,
    proforma_origen_id INT NULL,            -- factura creada desde esta proforma
    INDEX idx_proforma_origen (proforma_origen_id),
    trimestre       TINYINT(1),
    trimestre_manual TINYINT(1) DEFAULT NULL,
    creado_en       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (cliente_id) REFERENCES clientes(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── Líneas de facturas emitidas ────────────────────────────
CREATE TABLE IF NOT EXISTS facturas_emitidas_lineas (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    factura_id  INT NOT NULL,
    orden       INT DEFAULT 0,
    cantidad    DECIMAL(10,3) DEFAULT 1.000,
    descripcion VARCHAR(300) NOT NULL,
    precio      DECIMAL(12,4) DEFAULT 0.0000,
    total       DECIMAL(12,2) DEFAULT 0.00,
    FOREIGN KEY (factura_id) REFERENCES facturas_emitidas(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── Facturas recibidas (compras) ───────────────────────────
CREATE TABLE IF NOT EXISTS facturas_recibidas (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    numero           VARCHAR(50)   NOT NULL,
    categoria        VARCHAR(50)   NOT NULL DEFAULT 'general',
    fecha            DATE          NOT NULL,
    proveedor_id     INT,
    proveedor_nombre VARCHAR(150),
    proveedor_nif    VARCHAR(20),
    base_imponible   DECIMAL(12,2) DEFAULT 0.00,
    porcentaje_iva   DECIMAL(5,2)  DEFAULT 21.00,
    cuota_iva        DECIMAL(12,2) DEFAULT 0.00,
    porcentaje_irpf  DECIMAL(5,2)  DEFAULT 0.00,
    cuota_irpf       DECIMAL(12,2) DEFAULT 0.00,
    total            DECIMAL(12,2) DEFAULT 0.00,
    descripcion      VARCHAR(300),
    notas            TEXT,
    origen           VARCHAR(20)   NOT NULL DEFAULT 'manual',
    confianza        DECIMAL(4,3)  NULL,
    modelo_ia        VARCHAR(100)  NULL,
    trimestre        TINYINT(1),
    trimestre_manual TINYINT(1) DEFAULT NULL,
    anio_fiscal      INT NULL,
    creado_en        TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_fr_prov_num (proveedor_nif, numero),
    INDEX idx_fr_anio_fiscal (anio_fiscal),
    FOREIGN KEY (proveedor_id) REFERENCES proveedores(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── Líneas de facturas recibidas (compras) ─────────────────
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

-- ─── Secuencia de numeración ────────────────────────────────
CREATE TABLE IF NOT EXISTS numeracion (
    anio        INT NOT NULL,
    ultimo      INT DEFAULT 0,
    PRIMARY KEY (anio)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Insertar año actual
INSERT IGNORE INTO numeracion (anio, ultimo) VALUES (YEAR(CURDATE()), 0);

-- ─── Secuencia de numeración de proformas (serie no fiscal) ──
CREATE TABLE IF NOT EXISTS numeracion_proforma (
    anio        INT NOT NULL,
    ultimo      INT DEFAULT 0,
    PRIMARY KEY (anio)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO numeracion_proforma (anio, ultimo) VALUES (YEAR(CURDATE()), 0);

-- ─── Configuración de la aplicación ─────────────────────────
CREATE TABLE IF NOT EXISTS configuracion (
    clave       VARCHAR(80) NOT NULL PRIMARY KEY,
    valor       TEXT,
    actualizado TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Valores por defecto
INSERT IGNORE INTO configuracion (clave, valor) VALUES
    ('empresa_irpf',          '15'),
    ('last_update_check',     '0'),
    ('factura_prefijo',       'F'),
    ('factura_ceros',         '4');

-- ─── Usuarios y roles ───────────────────────────────────────
CREATE TABLE IF NOT EXISTS usuarios (
    id                INT AUTO_INCREMENT PRIMARY KEY,
    nombre            VARCHAR(150) NOT NULL,
    email             VARCHAR(150) NOT NULL UNIQUE,
    password_hash     VARCHAR(255) NOT NULL,
    rol               ENUM('admin','colaborador') NOT NULL DEFAULT 'admin',
    estado            ENUM('activo','inactivo')   NOT NULL DEFAULT 'activo',
    ultimo_acceso     DATETIME,
    intentos_fallidos TINYINT UNSIGNED NOT NULL DEFAULT 0,
    bloqueado_hasta   DATETIME,
    creado_en         TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── Registro de migraciones aplicadas ──────────────────────
CREATE TABLE IF NOT EXISTS migration_log (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    archivo       VARCHAR(200) NOT NULL,
    version       VARCHAR(20)  NULL,
    ejecutada_en  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    estado        ENUM('ok','error') NOT NULL DEFAULT 'ok',
    error_detalle TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── Uso de la IA (escaneo de facturas) ─────────────────────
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

SET FOREIGN_KEY_CHECKS = 1;
