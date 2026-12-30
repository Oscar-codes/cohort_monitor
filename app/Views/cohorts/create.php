<!-- Cohort Create View -->
<section class="form-page-hero mb-4">
    <div>
        <div class="dashboard-eyebrow">
            <i class="bi bi-plus-circle"></i>
            Nueva operación
        </div>
        <h2 class="form-page-hero__title">Nueva cohorte</h2>
        <p class="form-page-hero__copy">Registra información académica, admisiones, fechas y asignaciones en un solo flujo.</p>
    </div>
    <a href="/cohorts" class="btn btn-outline-light">
        <i class="bi bi-arrow-left me-1"></i> Volver
    </a>
</section>

<div class="row justify-content-center">
    <div class="col-lg-10 col-xl-8">
        <div class="kodigo-card form-workbench" data-elevation="1">
            <div class="form-workbench__header">
                <div>
                    <h3><i class="bi bi-pencil-square text-primary"></i> Datos de cohorte</h3>
                    <p>Los campos marcados con asterisco son obligatorios.</p>
                </div>
            </div>
            <div class="form-workbench__body">
                <form method="POST" action="/cohorts" class="needs-validation" novalidate>
                    <?= csrf_field() ?>

                    <!-- ─── Identificación ─────────────────────── -->
                    <div class="form-section">
                        <div class="form-section-title">
                            <i class="bi bi-tag"></i> Identificación
                        </div>
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label for="cohort_code" class="form-label">Código de Cohorte <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="cohort_code" name="cohort_code" required
                                       placeholder="ej. COH-2026-01">
                                <div class="invalid-feedback">El código es requerido.</div>
                            </div>
                            <div class="col-md-5">
                                <label for="name" class="form-label">Nombre de Cohorte <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="name" name="name" required
                                       placeholder="ej. Primavera 2026 — Full Stack Web Dev">
                                <div class="invalid-feedback">El nombre es requerido.</div>
                            </div>
                            <div class="col-md-3">
                                <label for="correlative_number" class="form-label">Número Correlativo</label>
                                <input type="number" class="form-control" id="correlative_number" name="correlative_number"
                                       min="0" value="0">
                            </div>
                        </div>
                    </div>

                    <!-- ─── Admisiones ─────────────────────────── -->
                    <div class="form-section">
                        <div class="form-section-title">
                            <i class="bi bi-people"></i> Admisiones
                        </div>
                        <div class="row g-3">
                            <div class="col-sm-6 col-md-3">
                                <label for="total_admission_target" class="form-label">Meta a inscribir</label>
                                <input type="number" class="form-control" id="total_admission_target" name="total_admission_target"
                                       min="0" value="0">
                            </div>
                            <div class="col-sm-6 col-md-3">
                                <label for="b2b_admission_target" class="form-label">Meta B2B</label>
                                <input type="number" class="form-control" id="b2b_admission_target" name="b2b_admission_target"
                                       min="0" value="0">
                            </div>
                            <div class="col-sm-6 col-md-3">
                                <label for="b2b_admissions" class="form-label">Inscritos B2B</label>
                                <input type="number" class="form-control" id="b2b_admissions" name="b2b_admissions"
                                       min="0" value="0">
                            </div>
                            <div class="col-sm-6 col-md-3">
                                <label for="b2c_admissions" class="form-label">Inscritos B2C</label>
                                <input type="number" class="form-control" id="b2c_admissions" name="b2c_admissions"
                                       min="0" value="0">
                            </div>
                        </div>
                        <?php // EDIT-001: INCAF fields only for INCAF projects; cohort-incaf-fields.js follows the project field. ?>
                        <div class="row g-3 mt-1" data-incaf-fields hidden>
                            <div class="col-sm-6 col-md-4">
                                <label for="incaf_enrolled" class="form-label">INCAF Inscritos</label>
                                <input type="number" class="form-control" id="incaf_enrolled" name="incaf_enrolled" min="0">
                            </div>
                            <div class="col-sm-6 col-md-4">
                                <label for="incaf_b2b" class="form-label">INCAF B2B</label>
                                <input type="number" class="form-control" id="incaf_b2b" name="incaf_b2b" min="0">
                            </div>
                            <div class="col-sm-6 col-md-4">
                                <label for="incaf_b2c" class="form-label">INCAF B2C</label>
                                <input type="number" class="form-control" id="incaf_b2c" name="incaf_b2c" min="0">
                            </div>
                        </div>
                        <?php require APP_ROOT . '/app/Views/partials/admissions-source-help.php'; ?>
                        <div class="row g-3 mt-1">
                            <div class="col-sm-6 col-md-4">
                                <?php $admissionDeadline = null; require APP_ROOT . '/app/Views/partials/admission-deadline-field.php'; ?>
                            </div>
                        </div>
                    </div>

                    <!-- ─── Ingresos ─────────────────────────────────────────── -->
                    <div class="form-section">
                        <div class="form-section-title">
                            <i class="bi bi-cash-coin"></i> Ingresos (USD)
                        </div>
                        <?php require APP_ROOT . '/app/Views/partials/revenue-rules.php'; ?>
                        <?php // EDIT-004: B2B / B2C are entered; totals are read-only (no name: never posted), cohort-revenue-totals.js previews them. ?>
                        <div class="row g-3">
                            <div class="col-sm-4">
                                <label for="financial_target_revenue_b2b" class="form-label">Meta ingresos B2B</label>
                                <input type="number" class="form-control" id="financial_target_revenue_b2b" name="financial_target_revenue_b2b"
                                       step="0.01" min="0" data-revenue-part="target">
                            </div>
                            <div class="col-sm-4">
                                <label for="financial_target_revenue_b2c" class="form-label">Meta ingresos B2C</label>
                                <input type="number" class="form-control" id="financial_target_revenue_b2c" name="financial_target_revenue_b2c"
                                       step="0.01" min="0" data-revenue-part="target">
                            </div>
                            <div class="col-sm-4">
                                <label for="financial_target_revenue" class="form-label">Meta de ingresos (B2B + B2C)</label>
                                <input type="text" class="form-control bg-light text-muted" id="financial_target_revenue"
                                       value="0.00" readonly tabindex="-1" data-revenue-total="target" data-legacy-total="0.00"
                                       aria-describedby="financial_target_help">
                            </div>
                            <div class="col-sm-4">
                                <label for="financial_actual_revenue_b2b" class="form-label">Ingreso actual B2B</label>
                                <input type="number" class="form-control" id="financial_actual_revenue_b2b" name="financial_actual_revenue_b2b"
                                       step="0.01" min="0" data-revenue-part="actual">
                            </div>
                            <div class="col-sm-4">
                                <label for="financial_actual_revenue_b2c" class="form-label">Ingreso actual B2C</label>
                                <input type="number" class="form-control" id="financial_actual_revenue_b2c" name="financial_actual_revenue_b2c"
                                       step="0.01" min="0" data-revenue-part="actual">
                            </div>
                            <div class="col-sm-4">
                                <label for="financial_actual_revenue" class="form-label">Ingreso actual (B2B + B2C)</label>
                                <input type="text" class="form-control bg-light text-muted" id="financial_actual_revenue"
                                       value="0.00" readonly tabindex="-1" data-revenue-total="actual" data-legacy-total="0.00"
                                       aria-describedby="financial_actual_help">
                            </div>
                        </div>
                        <div class="row g-3 mt-1">
                            <div class="col-12">
                                <div id="financial_target_help" class="form-text">Los totales se calculan como B2B + B2C (un campo vacío cuenta como 0); visibles en /cohorts/finance y Plan Maestro.</div>
                                <div id="financial_actual_help" class="form-text">Superar la meta es válido. Vacío = sin dato; usa 0 si no hay ingreso en ese canal.</div>
                            </div>
                        </div>
                    </div>

                    <!-- ─── Fechas de Entrenamiento ────────────── -->
                    <div class="form-section">
                        <div class="form-section-title">
                            <i class="bi bi-calendar-event"></i> Fechas de Entrenamiento
                        </div>
                        <div class="row g-3 mb-3">
                            <div class="col-sm-6">
                                <label for="start_date" class="form-label">Fecha de Inicio <span class="text-danger">*</span></label>
                                <input type="date" class="form-control" id="start_date" name="start_date" required>
                                <div class="invalid-feedback">La fecha de inicio es requerida.</div>
                            </div>
                            <div class="col-sm-6">
                                <label for="end_date" class="form-label">Fecha de Fin <span class="text-danger">*</span></label>
                                <input type="date" class="form-control" id="end_date" name="end_date" required>
                                <div class="invalid-feedback">La fecha de fin es requerida.</div>
                            </div>
                        </div>
                        <div class="alert alert-light border small mb-0">
                            <i class="bi bi-info-circle text-primary me-2"></i>
                            Las fechas de <strong>50%</strong> y <strong>75%</strong> del entrenamiento se calculan automáticamente.
                        </div>
                    </div>

                    <!-- ─── Asignaciones ───────────────────────── -->
                    <div class="form-section">
                        <div class="form-section-title">
                            <i class="bi bi-briefcase"></i> Asignaciones
                        </div>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="related_project" class="form-label">Proyecto Relacionado <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="related_project" name="related_project" required
                                       placeholder="ej. Proyecto Formación Tech 2026">
                                <div class="invalid-feedback">El proyecto es requerido.</div>
                            </div>
                            <div class="col-md-6">
                                <label for="assigned_coach" class="form-label">Coach Asignado</label>
                                <input type="text" class="form-control" id="assigned_coach" name="assigned_coach"
                                       placeholder="ej. María González">
                            </div>
                            <div class="col-md-6">
                                <label for="bootcamp_type" class="form-label">Bootcamp name</label>
                                <input type="text" class="form-control" id="bootcamp_type" name="bootcamp_type"
                                       placeholder="ej. Full Stack, Data Science, UX/UI">
                            </div>
                            <div class="col-md-6">
                                <label for="area" class="form-label">Área</label>
                                <select class="form-select" id="area" name="area">
                                    <option value="">Seleccionar área...</option>
                                    <option value="academic">Academic</option>
                                    <option value="marketing">Marketing</option>
                                    <option value="admissions">Admissions</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="assigned_class_schedule" class="form-label">Horario Asignado</label>
                                <input type="text" class="form-control" id="assigned_class_schedule" name="assigned_class_schedule"
                                       placeholder="ej. Lunes a Viernes 9:00-13:00">
                            </div>
                        </div>
                    </div>

                    <!-- ─── Estado ─────────────────────────────── -->
                    <div class="form-section">
                        <div class="form-section-title">
                            <i class="bi bi-flag"></i> Estado
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <label for="training_status" class="form-label">Estado de la cohorte</label>
                                <input type="text" class="form-control bg-light text-muted" id="training_status" value="Se calcula por las fechas" readonly>
                                <div class="form-text">No iniciado antes de la fecha de inicio, En progreso entre inicio y fin, Completado después del fin; Sin fechas si falta el inicio.</div>
                            </div>
                        </div>
                    </div>

                    <!-- ─── Botones ────────────────────────────── -->
                    <div class="d-flex flex-column flex-sm-row gap-2 pt-3 border-top">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg me-1"></i> Crear Cohorte
                        </button>
                        <a href="/cohorts" class="btn btn-outline-secondary">
                            <i class="bi bi-x-lg me-1"></i> Cancelar
                        </a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
