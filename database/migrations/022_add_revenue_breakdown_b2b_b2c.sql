-- =========================================================================
-- Migración 022: Desglose B2B / B2C de meta e ingreso (EDIT-004)
-- =========================================================================
-- Cuatro columnas nuevas, NULL = sin dato (igual que incaf_*):
--   financial_target_revenue_b2b, financial_target_revenue_b2c,
--   financial_actual_revenue_b2b, financial_actual_revenue_b2c
--
-- Los totales financial_target_revenue / financial_actual_revenue NO cambian
-- de nombre, tipo ni significado: la app los recalcula al guardar como
-- B2B + B2C (CohortRepository::prepareData). Pantallas y Power BI siguen
-- leyendo el mismo total.
--
-- Clasificación por modelo (la misma de la consulta de Finanzas):
--   ambos:    b2b_admission_target > 0 AND total_admission_target > b2b_admission_target
--   solo B2B: b2b_admission_target > 0 AND NOT (total_admission_target > b2b_admission_target)
--   solo B2C: b2b_admission_target = 0 AND total_admission_target > 0
--
-- Solo B2B / solo B2C: el total viejo pasa entero a ese lado y el otro queda 0.
-- Ambos: no se toca; el total histórico se conserva y la cohorte queda
-- "sin desglose" (total > 0 con B2B y B2C NULL) hasta que Finanzas complete
-- los dos lados. "Sin desglose" se calcula; no hay columna bandera.
--
-- Power BI: las columnas existentes no cambian; aparecen 4 columnas nuevas
-- que admiten NULL (refrescar el esquema si el modelo lo tiene fijo). En las
-- cohortes "sin desglose" B2B + B2C no suma el total: para montos usar los
-- totales; el desglose solo donde no sea NULL.
--
-- Reversión (los totales no se modifican aquí, así que es sin pérdida
-- respecto al estado previo; solo se pierde el desglose capturado después):
--   ALTER TABLE cohorts
--       DROP COLUMN financial_actual_revenue_b2c,
--       DROP COLUMN financial_actual_revenue_b2b,
--       DROP COLUMN financial_target_revenue_b2c,
--       DROP COLUMN financial_target_revenue_b2b;
-- =========================================================================

ALTER TABLE cohorts
    ADD COLUMN financial_target_revenue_b2b DECIMAL(12,2) NULL DEFAULT NULL AFTER financial_actual_revenue,
    ADD COLUMN financial_target_revenue_b2c DECIMAL(12,2) NULL DEFAULT NULL AFTER financial_target_revenue_b2b,
    ADD COLUMN financial_actual_revenue_b2b DECIMAL(12,2) NULL DEFAULT NULL AFTER financial_target_revenue_b2c,
    ADD COLUMN financial_actual_revenue_b2c DECIMAL(12,2) NULL DEFAULT NULL AFTER financial_actual_revenue_b2b;

-- Verificación previa (esperado: solo_b2b 47 / solo_b2c 24 / ambos 39)
SELECT
    SUM(b2b_admission_target > 0 AND NOT (total_admission_target > b2b_admission_target)) AS solo_b2b,
    SUM(b2b_admission_target = 0 AND total_admission_target > 0) AS solo_b2c,
    SUM(b2b_admission_target > 0 AND total_admission_target > b2b_admission_target) AS ambos
FROM cohorts;

-- Solo B2B: el total pasa entero a B2B, B2C = 0
UPDATE cohorts SET
    financial_target_revenue_b2b = financial_target_revenue,
    financial_target_revenue_b2c = 0.00,
    financial_actual_revenue_b2b = financial_actual_revenue,
    financial_actual_revenue_b2c = 0.00
WHERE b2b_admission_target > 0 AND NOT (total_admission_target > b2b_admission_target)
  AND financial_target_revenue_b2b IS NULL AND financial_target_revenue_b2c IS NULL
  AND financial_actual_revenue_b2b IS NULL AND financial_actual_revenue_b2c IS NULL;

-- Solo B2C: el total pasa entero a B2C, B2B = 0
UPDATE cohorts SET
    financial_target_revenue_b2b = 0.00,
    financial_target_revenue_b2c = financial_target_revenue,
    financial_actual_revenue_b2b = 0.00,
    financial_actual_revenue_b2c = financial_actual_revenue
WHERE b2b_admission_target = 0 AND total_admission_target > 0
  AND financial_target_revenue_b2b IS NULL AND financial_target_revenue_b2c IS NULL
  AND financial_actual_revenue_b2b IS NULL AND financial_actual_revenue_b2c IS NULL;

-- Ambos modelos: sin UPDATE (B2B y B2C quedan NULL, total histórico intacto).

-- Verificación posterior: los dos conteos deben dar 0
SELECT COUNT(*) AS descuadres_meta FROM cohorts
WHERE (financial_target_revenue_b2b IS NOT NULL OR financial_target_revenue_b2c IS NOT NULL)
  AND financial_target_revenue <> COALESCE(financial_target_revenue_b2b, 0) + COALESCE(financial_target_revenue_b2c, 0);
SELECT COUNT(*) AS descuadres_ingreso FROM cohorts
WHERE (financial_actual_revenue_b2b IS NOT NULL OR financial_actual_revenue_b2c IS NOT NULL)
  AND financial_actual_revenue <> COALESCE(financial_actual_revenue_b2b, 0) + COALESCE(financial_actual_revenue_b2c, 0);

-- Cohortes que quedan "sin desglose" (esperado: 35 en meta, 6 en ingreso)
SELECT
    SUM(financial_target_revenue > 0 AND financial_target_revenue_b2b IS NULL AND financial_target_revenue_b2c IS NULL) AS sin_desglose_meta,
    SUM(financial_actual_revenue > 0 AND financial_actual_revenue_b2b IS NULL AND financial_actual_revenue_b2c IS NULL) AS sin_desglose_ingreso
FROM cohorts;
