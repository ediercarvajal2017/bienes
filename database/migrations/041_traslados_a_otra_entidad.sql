-- Traslados a otra entidad (otro colegio, o una dependencia o un funcionario de la Alcaldía)
-- con el comprobante FO-ADMI-009 «Comprobante traslado y reintegro», casilla TRASLADO.
--
--   bienes.estado        + 'trasladado'        el bien salió del colegio por un traslado
--   movimientos.tipo     + 'traslado_externo'  ('traslado' sigue siendo el movimiento interno
--                                               entre espacios, personas o sedes)
--   lotes_reintegro      + tipo (reintegro | traslado) y los datos de quien recibe
--
-- Aditiva e idempotente: solo agrega valores a los ENUM y columnas nuevas. Los lotes que ya
-- existen quedan como 'reintegro' y ningún dato cambia.

ALTER TABLE bienes
    MODIFY COLUMN estado ENUM('activo','reintegrado','en_reparacion','dado_de_baja','trasladado') NOT NULL DEFAULT 'activo';

ALTER TABLE movimientos
    MODIFY COLUMN tipo ENUM('traslado','reintegro','reactivacion','traslado_externo') NOT NULL;

-- Un solo ALTER (atómico): o se agregan todas las columnas y el índice, o nada.
SET @col_existe := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lotes_reintegro' AND COLUMN_NAME = 'tipo');
SET @sql := IF(@col_existe = 0,
    'ALTER TABLE lotes_reintegro
        ADD COLUMN tipo ENUM(''reintegro'',''traslado'') NOT NULL DEFAULT ''reintegro'' AFTER institucion_id,
        ADD COLUMN recibe_nombre VARCHAR(150) NULL AFTER observaciones,
        ADD COLUMN recibe_dependencia VARCHAR(150) NULL AFTER recibe_nombre,
        ADD COLUMN recibe_documento VARCHAR(30) NULL AFTER recibe_dependencia,
        ADD INDEX idx_lotes_reintegro_tipo (institucion_id, tipo, estado, fecha)',
    'DO 0');
PREPARE stmt_col FROM @sql;
EXECUTE stmt_col;
DEALLOCATE PREPARE stmt_col;
