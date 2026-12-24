-- Migración: libro de facturación Veri*Factu (fundaciones)
-- Fecha: 2027-01-15
-- Propósito: preparar el registro append-only de facturación y eventos, la
-- secuencia de huellas y la inmutabilidad de los datos fiscales emitidos.
-- La generación de la huella, el XML y el QR se implementa contra la
-- especificación oficial (ver docs/verifactu/spec/).
-- Idempotente: segura para ejecutar varias veces.

-- Sellado de la factura con su registro de alta.
ALTER TABLE facturas_emitidas
ADD COLUMN IF NOT EXISTS huella CHAR(64) NULL DEFAULT NULL;

ALTER TABLE facturas_emitidas
ADD COLUMN IF NOT EXISTS registro_alta_id BIGINT NULL DEFAULT NULL;

-- Snapshot fiscal del cliente en el momento de la emisión. El nombre y el
-- NIF ya se copiaban; la dirección se leía del cliente actual y podía
-- cambiar una factura antigua. Ahora queda congelada con la factura.
ALTER TABLE facturas_emitidas
ADD COLUMN IF NOT EXISTS cliente_direccion VARCHAR(255) NULL DEFAULT NULL AFTER cliente_nif;

ALTER TABLE facturas_emitidas
ADD COLUMN IF NOT EXISTS cliente_cp VARCHAR(10) NULL DEFAULT NULL AFTER cliente_direccion;

ALTER TABLE facturas_emitidas
ADD COLUMN IF NOT EXISTS cliente_ciudad VARCHAR(100) NULL DEFAULT NULL AFTER cliente_cp;

ALTER TABLE facturas_emitidas
ADD COLUMN IF NOT EXISTS cliente_provincia VARCHAR(100) NULL DEFAULT NULL AFTER cliente_ciudad;

-- Rellenar las facturas existentes con los datos actuales del cliente.
-- Mejor esfuerzo: no es un snapshot histórico, pero congela el PDF desde
-- ahora y evita que editar el cliente altere facturas ya emitidas.
UPDATE facturas_emitidas fe
JOIN clientes c ON c.id = fe.cliente_id
SET fe.cliente_direccion = COALESCE(fe.cliente_direccion, c.direccion),
    fe.cliente_cp        = COALESCE(fe.cliente_cp, c.cp),
    fe.cliente_ciudad    = COALESCE(fe.cliente_ciudad, c.ciudad),
    fe.cliente_provincia = COALESCE(fe.cliente_provincia, c.provincia)
WHERE fe.cliente_id IS NOT NULL
  AND (fe.cliente_direccion IS NULL OR fe.cliente_cp IS NULL
       OR fe.cliente_ciudad IS NULL OR fe.cliente_provincia IS NULL);

-- Secuencia global de huellas. La primera huella anterior la define la
-- especificación oficial; se deja NULL hasta implementar la Tarea 3.
CREATE TABLE IF NOT EXISTS verifactu_secuencia (
    id                 TINYINT NOT NULL PRIMARY KEY,
    ultima_huella      CHAR(64) NULL DEFAULT NULL,
    ultimo_registro_id BIGINT NULL DEFAULT NULL,
    ultima_huella_evento CHAR(64) NULL DEFAULT NULL,
    ultimo_evento_id     BIGINT NULL DEFAULT NULL,
    actualizado_en     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE verifactu_secuencia
    ADD COLUMN IF NOT EXISTS ultima_huella_evento CHAR(64) NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS ultimo_evento_id BIGINT NULL DEFAULT NULL;

INSERT IGNORE INTO verifactu_secuencia (id) VALUES (1);

-- Registros de facturación: alta, anulación y rectificación.
CREATE TABLE IF NOT EXISTS verifactu_registros (
    id              BIGINT AUTO_INCREMENT PRIMARY KEY,
    factura_id      INT NOT NULL,
    tipo            ENUM('alta','anulacion','rectificacion') NOT NULL,
    serie           VARCHAR(20) NOT NULL,
    numero          VARCHAR(60) NOT NULL,
    fecha           DATE NOT NULL,
    huella          CHAR(64) NOT NULL,
    huella_anterior CHAR(64) NOT NULL,
    xml             MEDIUMTEXT NOT NULL,
    estado_envio    ENUM('no_aplica','pendiente','enviado','error') NOT NULL DEFAULT 'no_aplica',
    enviado_en      DATETIME NULL DEFAULT NULL,
    error           TEXT NULL DEFAULT NULL,
    creado_en       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_verifactu_huella (huella),
    KEY idx_verifactu_factura (factura_id),
    KEY idx_verifactu_tipo (tipo),
    CONSTRAINT fk_verifactu_factura
        FOREIGN KEY (factura_id) REFERENCES facturas_emitidas(id)
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- El XML admite hasta 60 caracteres en NumSerieFactura. Se amplía también la
-- columna para que el RegistroAnterior de la cadena no se trunque.
ALTER TABLE verifactu_registros MODIFY COLUMN numero VARCHAR(60) NOT NULL;

-- Registro de eventos del sistema (exportaciones, anomalías, restauración).
CREATE TABLE IF NOT EXISTS verifactu_eventos (
    id              BIGINT AUTO_INCREMENT PRIMARY KEY,
    tipo            VARCHAR(50) NOT NULL,
    fecha_hora_huso VARCHAR(35) NULL DEFAULT NULL,
    huella          CHAR(64) NOT NULL,
    huella_anterior CHAR(64) NOT NULL,
    datos           MEDIUMTEXT NOT NULL,
    xml             MEDIUMTEXT NULL DEFAULT NULL,
    creado_en       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_verifactu_evento_huella (huella)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE verifactu_eventos
    ADD COLUMN IF NOT EXISTS fecha_hora_huso VARCHAR(35) NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS xml MEDIUMTEXT NULL DEFAULT NULL;

-- ─── Inmutabilidad ────────────────────────────────────────────
-- Una factura fiscal emitida solo puede cambiar de estado comercial
-- (emitida → pagada/cancelada). Sus datos fiscales quedan bloqueados.
-- Se permite el sellado inicial de huella y registro_alta_id (NULL → valor).
-- Los borradores y las proformas siguen siendo editables/eliminables.

CREATE OR REPLACE TRIGGER trg_facturas_emitidas_datos_fiscales
BEFORE UPDATE ON facturas_emitidas
FOR EACH ROW
BEGIN
    IF NOT (OLD.tipo_factura <=> 'proforma') THEN
        -- Una factura fiscal emitida no puede volver a borrador: si pudiera,
        -- el resto de comprobaciones se saltarían en el siguiente UPDATE y
        -- también el trigger de borrado.
        IF NOT (OLD.estado <=> 'borrador') AND (NEW.estado <=> 'borrador') THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Una factura emitida no puede volver a borrador';
        END IF;

        IF NOT (OLD.estado <=> 'borrador') THEN
        IF NOT (OLD.id <=> NEW.id)
           OR NOT (OLD.numero <=> NEW.numero)
           OR NOT (OLD.fecha <=> NEW.fecha)
           OR NOT (OLD.fecha_vencimiento <=> NEW.fecha_vencimiento)
           OR NOT (OLD.cliente_id <=> NEW.cliente_id)
           OR NOT (OLD.cliente_nombre <=> NEW.cliente_nombre)
           OR NOT (OLD.cliente_nif <=> NEW.cliente_nif)
           OR (OLD.cliente_direccion IS NOT NULL AND NOT (OLD.cliente_direccion <=> NEW.cliente_direccion))
           OR (OLD.cliente_cp IS NOT NULL AND NOT (OLD.cliente_cp <=> NEW.cliente_cp))
           OR (OLD.cliente_ciudad IS NOT NULL AND NOT (OLD.cliente_ciudad <=> NEW.cliente_ciudad))
           OR (OLD.cliente_provincia IS NOT NULL AND NOT (OLD.cliente_provincia <=> NEW.cliente_provincia))
           OR NOT (OLD.base_imponible <=> NEW.base_imponible)
           OR NOT (OLD.porcentaje_iva <=> NEW.porcentaje_iva)
           OR NOT (OLD.cuota_iva <=> NEW.cuota_iva)
           OR NOT (OLD.porcentaje_irpf <=> NEW.porcentaje_irpf)
           OR NOT (OLD.cuota_irpf <=> NEW.cuota_irpf)
           OR NOT (OLD.total <=> NEW.total)
           OR NOT (OLD.liquido <=> NEW.liquido)
           OR NOT (OLD.notas <=> NEW.notas)
           OR NOT (OLD.emitida_en <=> NEW.emitida_en)
           OR NOT (OLD.tipo_factura <=> NEW.tipo_factura)
           OR NOT (OLD.rectifica_a <=> NEW.rectifica_a)
           OR NOT (OLD.motivo_rectificacion <=> NEW.motivo_rectificacion)
           OR NOT (OLD.proforma_origen_id <=> NEW.proforma_origen_id)
           OR NOT (OLD.trimestre <=> NEW.trimestre)
           OR NOT (OLD.trimestre_manual <=> NEW.trimestre_manual)
           OR NOT (OLD.creado_en <=> NEW.creado_en)
           OR (OLD.huella IS NOT NULL AND NOT (OLD.huella <=> NEW.huella))
           OR (OLD.registro_alta_id IS NOT NULL AND NOT (OLD.registro_alta_id <=> NEW.registro_alta_id))
        THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'No se pueden modificar los datos fiscales de una factura emitida';
        END IF;
        END IF;
    END IF;
END;

CREATE OR REPLACE TRIGGER trg_facturas_emitidas_no_delete
BEFORE DELETE ON facturas_emitidas
FOR EACH ROW
BEGIN
    IF NOT (OLD.tipo_factura <=> 'proforma') AND NOT (OLD.estado <=> 'borrador') THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'No se puede eliminar una factura fiscal emitida';
    END IF;
END;

CREATE OR REPLACE TRIGGER trg_verifactu_registros_no_update
BEFORE UPDATE ON verifactu_registros
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los registros Veri*Factu son append-only';

CREATE OR REPLACE TRIGGER trg_verifactu_registros_no_delete
BEFORE DELETE ON verifactu_registros
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los registros Veri*Factu son append-only';

CREATE OR REPLACE TRIGGER trg_verifactu_eventos_no_update
BEFORE UPDATE ON verifactu_eventos
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los eventos Veri*Factu son append-only';

CREATE OR REPLACE TRIGGER trg_verifactu_eventos_no_delete
BEFORE DELETE ON verifactu_eventos
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los eventos Veri*Factu son append-only';
