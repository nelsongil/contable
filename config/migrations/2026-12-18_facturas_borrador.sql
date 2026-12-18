-- Migración: borradores de factura
-- Fecha: 2026-12-18
-- Propósito: permitir preparar facturas sin emitirlas. Un borrador no es
-- una factura: no consume número, no computa en libros ni modelos y se
-- puede editar o eliminar. Al emitir se asigna el número definitivo y la
-- factura queda bloqueada.
-- Idempotente: segura para ejecutar varias veces.

-- El número solo existe a partir de la emisión (MariaDB permite varios NULL
-- en un índice UNIQUE, así que la serie sigue siendo única).
ALTER TABLE facturas_emitidas MODIFY COLUMN numero VARCHAR(20) NULL;

-- Momento exacto de la emisión (NULL mientras es borrador).
ALTER TABLE facturas_emitidas
ADD COLUMN IF NOT EXISTS emitida_en DATETIME NULL DEFAULT NULL AFTER estado;

-- Estado por defecto: un registro sin estado explícito es un borrador.
ALTER TABLE facturas_emitidas
MODIFY COLUMN estado ENUM('borrador','emitida','pagada','cancelada') DEFAULT 'borrador';
