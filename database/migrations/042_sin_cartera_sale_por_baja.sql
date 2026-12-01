-- Corrección de datos autorizada por el usuario el 2026-11-30.
--
-- Un bien «Sin cartera» (donación, compra propia) no está en la cartera de la Alcaldía: no
-- tiene valor en la cartera del rector y sale de MIA solo por BAJA, nunca por reintegro ni
-- traslado. Esa regla existe desde el 2026-09-26, pero los bienes «Sin cartera» que se
-- reintegraron antes seguían «Reintegrado». Los que estaban en un lote sin entregar salían
-- en su comprobante FO-ADMI-009, y al marcar el lote se confirmaban como reintegrados.
--
--   - Los bienes «Sin cartera» reintegrados o trasladados pasan a «Dado de baja», sin
--     asignación, como cuando se aprueba una baja.
--   - Cada uno queda con un reporte de baja APROBADO que explica la corrección, a nombre de
--     quien registró su salida. Si ya tenía uno pendiente, se aprueba ese.
--   - Salen de los lotes PENDIENTES (sin entregar), y el lote que queda sin bienes se
--     elimina. Un lote ya entregado no cambia: su comprobante es lo que se entregó ese día.
--   - El reintegro sigue en el historial del bien.
--   - Cada cambio queda en la auditoría («Corrección de datos»).
--
-- Idempotente: si se vuelve a ejecutar, no encuentra nada que corregir.
--
-- humo-puede-borrar: lotes_reintegro

CREATE TEMPORARY TABLE tmp_042_bienes AS
SELECT b.id AS bien_id, b.institucion_id, b.estado,
       s.id AS movimiento_id, s.fecha AS fecha_salida, s.lote_reintegro_id, l.estado AS estado_lote,
       COALESCE(s.responsable_id, b.created_by) AS responsable_id
  FROM bienes b
  JOIN categorias_bienes c ON c.id = b.categoria_id AND c.nombre = 'Sin cartera'
  LEFT JOIN movimientos s ON s.id = (SELECT MAX(m.id) FROM movimientos m WHERE m.bien_id = b.id AND m.tipo IN ('reintegro', 'traslado_externo'))
  LEFT JOIN lotes_reintegro l ON l.id = s.lote_reintegro_id
 WHERE b.estado IN ('reintegrado', 'trasladado');

CREATE TEMPORARY TABLE tmp_042_lotes AS
SELECT DISTINCT m.lote_reintegro_id AS lote_id
  FROM movimientos m
  JOIN tmp_042_bienes t ON t.bien_id = m.bien_id
  JOIN lotes_reintegro l ON l.id = m.lote_reintegro_id AND l.estado = 'pendiente'
 WHERE m.tipo IN ('reintegro', 'traslado_externo');

INSERT INTO auditoria (usuario_id, institucion_id, accion, entidad, entidad_id, datos_antes, datos_despues)
SELECT NULL, t.institucion_id, 'correccion_datos', 'bien', t.bien_id,
       JSON_OBJECT('estado', t.estado, 'movimiento_salida_id', t.movimiento_id, 'lote_reintegro_id', t.lote_reintegro_id, 'estado_del_lote', t.estado_lote),
       JSON_OBJECT('estado', 'dado_de_baja',
                   'lote_reintegro_id', IF(t.estado_lote = 'pendiente', NULL, t.lote_reintegro_id),
                   'motivo', 'Corrección 042: un bien «Sin cartera» no se reintegra ni se traslada, sale por baja; si su lote no se había entregado, sale del lote')
  FROM tmp_042_bienes t;

INSERT INTO auditoria (usuario_id, institucion_id, accion, entidad, entidad_id, datos_antes, datos_despues)
SELECT NULL, t.institucion_id, 'correccion_datos', 'baja', bb.id,
       JSON_OBJECT('estado', 'pendiente'),
       JSON_OBJECT('estado', 'aprobada', 'bien_id', t.bien_id,
                   'motivo', 'Corrección 042: el bien «Sin cartera» estaba reintegrado; su reporte de baja pendiente se aprueba')
  FROM bajas_bienes bb
  JOIN tmp_042_bienes t ON t.bien_id = bb.bien_id
 WHERE bb.estado = 'pendiente';

UPDATE bajas_bienes bb
  JOIN tmp_042_bienes t ON t.bien_id = bb.bien_id
   SET bb.estado = 'aprobada', bb.aprobada = 1, bb.resuelta_en = NOW()
 WHERE bb.estado = 'pendiente';

INSERT INTO bajas_bienes (bien_id, estado_reportado, ubicacion, responsable_id, descripcion, aprobada, estado, resuelta_en)
SELECT t.bien_id, 'Corrección de datos', NULL, t.responsable_id,
       CONCAT('Corrección 042: el bien es «Sin cartera» (no está en la cartera de la Alcaldía) y figuraba como ',
              IF(t.estado = 'trasladado', 'trasladado', 'reintegrado'),
              IF(t.fecha_salida IS NULL, '', CONCAT(' desde el ', DATE_FORMAT(t.fecha_salida, '%d/%m/%Y'))),
              '. Un bien «Sin cartera» no se reintegra ni se traslada: sale por baja.'),
       1, 'aprobada', NOW()
  FROM tmp_042_bienes t
 WHERE t.responsable_id IS NOT NULL
   AND NOT EXISTS (SELECT 1 FROM bajas_bienes bb WHERE bb.bien_id = t.bien_id AND bb.estado = 'aprobada');

UPDATE movimientos m
  JOIN tmp_042_bienes t ON t.bien_id = m.bien_id
  JOIN lotes_reintegro l ON l.id = m.lote_reintegro_id AND l.estado = 'pendiente'
   SET m.lote_reintegro_id = NULL
 WHERE m.tipo IN ('reintegro', 'traslado_externo');

INSERT INTO auditoria (usuario_id, institucion_id, accion, entidad, entidad_id, datos_antes, datos_despues)
SELECT NULL, l.institucion_id, 'correccion_datos', 'lote_reintegro', l.id,
       JSON_OBJECT('fecha', l.fecha, 'destino', l.destino_texto, 'observaciones', l.observaciones, 'estado', l.estado),
       JSON_OBJECT('motivo', 'Corrección 042: quedó sin bienes al sacar los «Sin cartera»; se eliminó')
  FROM lotes_reintegro l
  JOIN tmp_042_lotes t ON t.lote_id = l.id
 WHERE l.estado = 'pendiente'
   AND NOT EXISTS (SELECT 1 FROM movimientos m WHERE m.lote_reintegro_id = l.id);

DELETE l FROM lotes_reintegro l
  JOIN tmp_042_lotes t ON t.lote_id = l.id
 WHERE l.estado = 'pendiente'
   AND NOT EXISTS (SELECT 1 FROM movimientos m WHERE m.lote_reintegro_id = l.id);

UPDATE asignaciones a
  JOIN tmp_042_bienes t ON t.bien_id = a.bien_id
   SET a.activa = 0
 WHERE a.activa = 1;

UPDATE bienes b
  JOIN tmp_042_bienes t ON t.bien_id = b.id
   SET b.estado = 'dado_de_baja';

DROP TEMPORARY TABLE tmp_042_lotes;

DROP TEMPORARY TABLE tmp_042_bienes;
