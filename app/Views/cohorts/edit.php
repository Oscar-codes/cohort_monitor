<!-- Cohort Edit View with Role-Based Field Permissions -->
<?php
use App\Core\Auth;

// ── Access control: marketing role cannot edit cohorts ─────────────────────
$currentRole = Auth::role() ?? '';
$isMarketingBlocked = ($currentRole === 'marketing');

/** @var array<string, mixed> $cohort */
$cohort = isset($cohort) && is_array($cohort) ? $cohort : [];

/** @var string[] $editableFields */
$editableFields = isset($editableFields) && is_array($editableFields) ? $editableFields : [];

$canEdit = static fn(string $field): bool => false;
$disabled = static fn(string $field): string => 'disabled readonly';
$fieldClass = static fn(string $field): string => 'form-control bg-light text-muted';

// Helper functions (only needed when user has access)
if (!$isMarketingBlocked) {
    $canEdit    = fn(string $field): bool   => in_array($field, $editableFields, true);
    $disabled   = fn(string $field): string => $canEdit($field) ? '' : 'disabled readonly';
    $fieldClass = fn(string $field): string => $canEdit($field) ? 'form-control' : 'form-control bg-light text-muted';
}

// DATA-002: project and dates are required for whoever can edit them, except
// on cancelled cohorts (same rule as CohortService::updateCohortPartial).
$isCancelledCohort = \App\Services\CohortStatus::forRow($cohort) === \App\Services\CohortStatus::CANCELLED;
$isRequired = fn(string $field): bool => $canEdit($field) && !$isCancelledCohort;
?>

<?php if ($isMarketingBlocked): ?>
<!-- ── 403 Modal (marketing role) ───────────────────────────────────────── -->
<div class="modal fade" id="accessDeniedModal" tabindex="-1"
     aria-labelledby="accessDeniedModalLabel" aria-modal="true" role="dialog"
     data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">

            <div class="modal-header bg-danger text-white border-0">
                <h5 class="modal-title fw-bold" id="accessDeniedModalLabel">
                    <i class="bi bi-shield-x me-2"></i>403 – Acceso Denegado
                </h5>
            </div>

            <div class="modal-body py-4">
                <div class="d-flex align-items-start gap-3">
                    <i class="bi bi-exclamation-circle-fill text-danger fs-2 flex-shrink-0 mt-1"></i>
                    <div>
                        <p class="mb-1 fw-semibold text-dark">No tienes los permisos necesarios para acceder a esta sección.</p>
                        <p class="mb-0 text-muted small">Contacta al administrador si crees que deberías tener acceso.</p>
                    </div>
                </div>
            </div>

            <div class="modal-footer border-0 gap-2 justify-content-end">
                <a href="/cohorts" class="btn btn-outline-secondary">
                    <i class="bi bi-arrow-left me-1"></i>Volver
                </a>
                <a href="/" class="btn btn-primary">
                    <i class="bi bi-house me-1"></i>Ir al Inicio
                </a>
            </div>

        </div>
    </div>
</div>



<?php else: ?>

<?php $origin ??= \App\Services\CohortService::origin([]); // DET-006 ?>
<section class="form-page-hero mb-4">
    <div>
        <div class="dashboard-eyebrow">
            <i class="bi bi-pencil-square"></i>
            Edicion controlada
        </div>
        <h2 class="form-page-hero__title"><?= htmlspecialchars($cohort['cohort_code'] ?? 'Cohorte') ?></h2>
        <p class="form-page-hero__copy"><?= htmlspecialchars($cohort['name']) ?></p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="/cohorts/<?= $cohort['id'] ?><?= htmlspecialchars($origin['query']) ?>" class="btn btn-outline-light">
            <i class="bi bi-eye me-1"></i> Ver detalle
        </a>
        <a href="<?= htmlspecialchars($origin['url']) ?>" class="btn btn-light">
            <i class="bi bi-arrow-left me-1"></i> <?= htmlspecialchars($origin['label']) ?>
        </a>
    </div>
</section>

<?php if (!($isAdmin ?? false)): ?>
<div class="alert alert-info d-flex align-items-center mb-4" role="alert">
    <i class="bi bi-info-circle me-2"></i>
    <div>
        <strong>Permisos limitados:</strong> Solo puedes editar los campos resaltados. Los demás campos están bloqueados para tu rol.
    </div>
</div>
<?php endif; ?>

<div class="row justify-content-center">
    <div class="col-lg-10 col-xl-8">
        <div class="kodigo-card form-workbench" data-elevation="1">
            <div class="form-workbench__header">
                <div>
                    <h3><i class="bi bi-sliders text-primary"></i> Campos editables</h3>
                    <p>La disponibilidad de campos depende del rol activo.</p>
                </div>
            </div>
            <div class="form-workbench__body">
                <form method="POST" action="/cohorts/<?= $cohort['id'] ?><?= htmlspecialchars($origin['query']) ?>" class="needs-validation" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="_method" value="PUT">

                    <!-- ─── Identificación ─────────────────────── -->
                    <div class="form-section">
                        <div class="form-section-title">
                            <i class="bi bi-tag"></i> Identificación
                            <?php if (!$canEdit('cohort_code') && !$canEdit('name')): ?>
                            <span class="kodigo-pill ms-2" data-tone="neutral">Solo lectura</span>
                            <?php endif; ?>
                        </div>
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label for="cohort_code" class="form-label">
                                    Código de Cohorte
                                    <?php if ($canEdit('cohort_code')): ?><span class="text-danger">*</span><?php endif; ?>
                                </label>
                                <input type="text" class="<?= $fieldClass('cohort_code') ?>" id="cohort_code" name="cohort_code"
                                       <?= $canEdit('cohort_code') ? 'required' : '' ?>
                                       <?= $disabled('cohort_code') ?>
                                       value="<?= htmlspecialchars($cohort['cohort_code'] ?? '') ?>">
                                <?php if ($canEdit('cohort_code')): ?>
                                <div class="invalid-feedback">El código es requerido.</div>
                                <?php endif; ?>
                            </div>
                            <div class="col-md-5">
                                <label for="name" class="form-label">
                                    Nombre de Cohorte
                                    <?php if ($canEdit('name')): ?><span class="text-danger">*</span><?php endif; ?>
                                </label>
                                <input type="text" class="<?= $fieldClass('name') ?>" id="name" name="name"
                                       <?= $canEdit('name') ? 'required' : '' ?>
                                       <?= $disabled('name') ?>
                                       value="<?= htmlspecialchars($cohort['name']) ?>">
                                <?php if ($canEdit('name')): ?>
                                <div class="invalid-feedback">El nombre es requerido.</div>
                                <?php endif; ?>
                            </div>
                            <div class="col-md-3">
                                <label for="correlative_number" class="form-label">Número Correlativo</label>
                                <input type="number" class="<?= $fieldClass('correlative_number') ?>" id="correlative_number" name="correlative_number"
                                       min="0" <?= $disabled('correlative_number') ?>
                                       value="<?= htmlspecialchars($cohort['correlative_number'] ?? 0) ?>">
                            </div>
                        </div>
                    </div>

                    <!-- ─── Admisiones ─────────────────────────── -->
                    <div class="form-section">
                        <div class="form-section-title">
                            <i class="bi bi-people"></i> Admisiones
                            <?php 
                            $admissionFields = ['total_admission_target', 'b2b_admission_target', 'b2c_admission_target', 'b2b_admissions', 'b2c_admissions', 'incaf_enrolled', 'incaf_b2b', 'incaf_b2c'];
                            $canEditAny = count(array_intersect($admissionFields, $editableFields ?? [])) > 0;
                            if (!$canEditAny): 
                            ?>
                            <span class="kodigo-pill ms-2" data-tone="neutral">Solo lectura</span>
                            <?php endif; ?>
                        </div>
                        <div class="row g-3">
                            <div class="col-sm-6 col-md-3">
                                <label for="total_admission_target" class="form-label">Meta a inscribir</label>
                                <input type="number" class="<?= $fieldClass('total_admission_target') ?>" id="total_admission_target" name="total_admission_target"
                                       min="0" <?= $disabled('total_admission_target') ?>
                                       value="<?= htmlspecialchars($cohort['total_admission_target'] ?? 0) ?>">
                            </div>
                            <div class="col-sm-6 col-md-3">
                                <label for="b2b_admission_target" class="form-label">Meta B2B</label>
                                <input type="number" class="<?= $fieldClass('b2b_admission_target') ?>" id="b2b_admission_target" name="b2b_admission_target"
                                       min="0" <?= $disabled('b2b_admission_target') ?>
                                       value="<?= htmlspecialchars($cohort['b2b_admission_target'] ?? 0) ?>">
                            </div>
                            <div class="col-sm-6 col-md-3">
                                <label for="b2c_admission_target" class="form-label">Meta B2C</label>
                                <input type="number" class="<?= $fieldClass('b2c_admission_target') ?>" id="b2c_admission_target" name="b2c_admission_target"
                                       min="0" <?= $disabled('b2c_admission_target') ?>
                                       value="<?= htmlspecialchars($cohort['b2c_admission_target'] ?? 0) ?>">
                            </div>
                            <div class="col-sm-6 col-md-3">
                                <label for="b2b_admissions" class="form-label">
                                    Inscritos B2B
                                    <?php if ($canEdit('b2b_admissions')): ?>
                                    <i class="bi bi-pencil-fill text-success small" title="Campo editable"></i>
                                    <?php endif; ?>
                                </label>
                                <input type="number" class="<?= $fieldClass('b2b_admissions') ?> <?= $canEdit('b2b_admissions') ? 'border-success' : '' ?>" 
                                       id="b2b_admissions" name="b2b_admissions"
                                       min="0" <?= $disabled('b2b_admissions') ?>
                                       value="<?= htmlspecialchars($cohort['b2b_admissions'] ?? 0) ?>">
                            </div>
                            <div class="col-sm-6 col-md-3">
                                <label for="b2c_admissions" class="form-label">
                                    Inscritos B2C
                                    <?php if ($canEdit('b2c_admissions')): ?>
                                    <i class="bi bi-pencil-fill text-success small" title="Campo editable"></i>
                                    <?php endif; ?>
                                </label>
                                <input type="number" class="<?= $fieldClass('b2c_admissions') ?> <?= $canEdit('b2c_admissions') ? 'border-success' : '' ?>" 
                                       id="b2c_admissions" name="b2c_admissions"
                                       min="0" <?= $disabled('b2c_admissions') ?>
                                       value="<?= htmlspecialchars($cohort['b2c_admissions'] ?? 0) ?>">
                            </div>
                        </div>
                        <?php // EDIT-001: INCAF fields only for INCAF projects; cohort-incaf-fields.js follows the project field. ?>
                        <div class="row g-3 mt-1" data-incaf-fields <?= \App\Services\CohortService::isIncafProject($cohort['related_project'] ?? null) ? '' : 'hidden' ?>>
                            <div class="col-sm-6 col-md-3">
                                <label for="incaf_enrolled" class="form-label">INCAF Inscritos</label>
                                <input type="number" class="<?= $fieldClass('incaf_enrolled') ?>" id="incaf_enrolled" name="incaf_enrolled"
                                       min="0" <?= $disabled('incaf_enrolled') ?>
                                       value="<?= htmlspecialchars((string) ($cohort['incaf_enrolled'] ?? '')) ?>">
                            </div>
                            <div class="col-sm-6 col-md-3">
                                <label for="incaf_b2b" class="form-label">INCAF B2B</label>
                                <input type="number" class="<?= $fieldClass('incaf_b2b') ?>" id="incaf_b2b" name="incaf_b2b"
                                       min="0" <?= $disabled('incaf_b2b') ?>
                                       value="<?= htmlspecialchars((string) ($cohort['incaf_b2b'] ?? '')) ?>">
                            </div>
                            <div class="col-sm-6 col-md-3">
                                <label for="incaf_b2c" class="form-label">INCAF B2C</label>
                                <input type="number" class="<?= $fieldClass('incaf_b2c') ?>" id="incaf_b2c" name="incaf_b2c"
                                       min="0" <?= $disabled('incaf_b2c') ?>
                                       value="<?= htmlspecialchars((string) ($cohort['incaf_b2c'] ?? '')) ?>">
                            </div>
                        </div>
                        <?php require APP_ROOT . '/app/Views/partials/admissions-source-help.php'; ?>
                        <div class="row g-3 mt-1">
                            <div class="col-sm-6 col-md-4">
                                <?php $admissionDeadline = $cohort['admission_deadline_date'] ?? null; require APP_ROOT . '/app/Views/partials/admission-deadline-field.php'; ?>
                            </div>
                        </div>
                    </div>

                    <!-- ─── Finanzas ─────────────────────────── -->
                    <div class="form-section">
                        <div class="form-section-title">
                            <i class="bi bi-cash-stack"></i> Finanzas
                            <?php
                            $financeFields = \App\Services\CohortService::REVENUE_BREAKDOWN_FIELDS;
                            $canEditFinance = count(array_intersect($financeFields, $editableFields ?? [])) > 0;
                            if (!$canEditFinance):
                            ?>
                            <span class="kodigo-pill ms-2" data-tone="neutral">Solo lectura</span>
                            <?php endif; ?>
                        </div>
                        <?php require APP_ROOT . '/app/Views/partials/revenue-rules.php'; ?>
                        <?php
                        // EDIT-004: B2B / B2C are entered; the totals are read-only (no name:
                        // never posted) and recalculated on save. cohort-revenue-totals.js
                        // previews them. "Sin desglose": historical total kept until both parts are saved.
                        $revenueMetrics = [
                            'target' => ['total' => 'financial_target_revenue', 'label' => 'Meta de ingresos', 'help' => 'Valor esperado de revenue para esta cohorte.'],
                            'actual' => ['total' => 'financial_actual_revenue', 'label' => 'Ingreso actual', 'help' => 'Revenue facturado o confirmado al mes en curso. Superar la meta es válido.'],
                        ];
                        foreach ($revenueMetrics as $revenueMetric => $revenueSpec):
                            $revenueTotalField = $revenueSpec['total'];
                            $revenuePending = \App\Services\CohortService::revenueBreakdownPending($cohort, $revenueTotalField);
                            $revenueTotalValue = number_format((float) ($cohort[$revenueTotalField] ?? 0), 2, '.', '');
                        ?>
                        <div class="row g-3 mb-2" data-revenue-metric="<?= $revenueMetric ?>">
                            <?php foreach (\App\Services\CohortService::REVENUE_BREAKDOWN[$revenueTotalField] as $revenuePart): ?>
                            <div class="col-md-4">
                                <label for="<?= $revenuePart ?>" class="form-label">
                                    <?= \App\Services\CohortService::REVENUE_LABELS[$revenuePart] ?> (USD)
                                    <?php if ($canEdit($revenuePart)): ?>
                                    <i class="bi bi-pencil-fill text-success small" title="Campo editable"></i>
                                    <?php endif; ?>
                                </label>
                                <input type="text" inputmode="decimal" pattern="^\d+(\.\d{1,2})?$"
                                       data-decimal-input data-revenue-part="<?= $revenueMetric ?>"
                                       class="<?= $fieldClass($revenuePart) ?> <?= $canEdit($revenuePart) ? 'border-success' : '' ?>"
                                       id="<?= $revenuePart ?>" name="<?= $revenuePart ?>"
                                       <?= $disabled($revenuePart) ?>
                                       <?= $revenuePending ? 'placeholder="Sin desglose"' : '' ?>
                                       value="<?= htmlspecialchars((string) ($cohort[$revenuePart] ?? '')) ?>">
                            </div>
                            <?php endforeach; ?>
                            <div class="col-md-4">
                                <label for="<?= $revenueTotalField ?>" class="form-label">
                                    <?= $revenueSpec['label'] ?> (B2B + B2C)
                                    <i class="bi bi-question-circle text-muted small" data-bs-toggle="tooltip" title="<?= htmlspecialchars($revenueSpec['help']) ?>"></i>
                                    <?php if ($revenuePending): ?>
                                    <span class="kodigo-pill ms-1" data-tone="warning" data-revenue-pending="<?= $revenueMetric ?>"><span class="kodigo-pill__dot" aria-hidden="true"></span>Sin desglose</span>
                                    <?php endif; ?>
                                </label>
                                <input type="text" class="form-control bg-light text-muted" id="<?= $revenueTotalField ?>"
                                       value="<?= $revenueTotalValue ?>" readonly tabindex="-1"
                                       data-revenue-total="<?= $revenueMetric ?>" data-legacy-total="<?= $revenuePending ? $revenueTotalValue : '0.00' ?>">
                                <?php if ($revenuePending): ?>
                                <div class="form-text">Total histórico sin separar por modelo. Completa B2B y B2C juntos (0 es válido).</div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>

                    <!-- ─── Fechas de Entrenamiento ────────────── -->
                    <div class="form-section">
                        <div class="form-section-title">
                            <i class="bi bi-calendar-event"></i> Fechas de Entrenamiento
                            <?php if (!$canEdit('start_date') && !$canEdit('end_date')): ?>
                            <span class="kodigo-pill ms-2" data-tone="neutral">Solo lectura</span>
                            <?php endif; ?>
                        </div>
                        <div class="row g-3 mb-3">
                            <div class="col-sm-6">
                                <label for="start_date" class="form-label">
                                    Fecha de Inicio
                                    <?php if ($isRequired('start_date')): ?><span class="text-danger">*</span><?php endif; ?>
                                </label>
                                <input type="date" class="<?= $fieldClass('start_date') ?>" id="start_date" name="start_date"
                                       <?= $isRequired('start_date') ? 'required' : '' ?>
                                       <?= $disabled('start_date') ?>
                                       value="<?= htmlspecialchars($cohort['start_date'] ?? '') ?>">
                                <?php if ($isRequired('start_date')): ?>
                                <div class="invalid-feedback">La fecha de inicio es requerida.</div>
                                <?php endif; ?>
                            </div>
                            <div class="col-sm-6">
                                <label for="end_date" class="form-label">
                                    Fecha de Fin
                                    <?php if ($isRequired('end_date')): ?><span class="text-danger">*</span><?php endif; ?>
                                </label>
                                <input type="date" class="<?= $fieldClass('end_date') ?>" id="end_date" name="end_date"
                                       <?= $isRequired('end_date') ? 'required' : '' ?>
                                       <?= $disabled('end_date') ?>
                                       value="<?= htmlspecialchars($cohort['end_date'] ?? '') ?>">
                                <?php if ($isRequired('end_date')): ?>
                                <div class="invalid-feedback">La fecha de fin es requerida.</div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php if (!empty($cohort['training_date_50']) || !empty($cohort['training_date_75'])): ?>
                        <div class="alert alert-light border small mb-0">
                            <i class="bi bi-calculator text-primary me-2"></i>
                            <strong>Fechas calculadas:</strong>
                            50% → <?= htmlspecialchars($cohort['training_date_50'] ?? '—') ?> |
                            75% → <?= htmlspecialchars($cohort['training_date_75'] ?? '—') ?>
                        </div>
                        <?php endif; ?>
                    </div>

                    <!-- ─── Asignaciones ───────────────────────── -->
                    <div class="form-section">
                        <div class="form-section-title">
                            <i class="bi bi-briefcase"></i> Asignaciones
                            <?php 
                            $assignFields = ['related_project', 'assigned_coach', 'bootcamp_type', 'assigned_class_schedule'];
                            $canEditAssign = count(array_intersect($assignFields, $editableFields ?? [])) > 0;
                            if (!$canEditAssign): 
                            ?>
                            <span class="kodigo-pill ms-2" data-tone="neutral">Solo lectura</span>
                            <?php endif; ?>
                        </div>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="related_project" class="form-label">
                                    Proyecto Relacionado
                                    <?php if ($isRequired('related_project')): ?><span class="text-danger">*</span><?php endif; ?>
                                </label>
                                <input type="text" class="<?= $fieldClass('related_project') ?>" id="related_project" name="related_project"
                                       <?= $isRequired('related_project') ? 'required' : '' ?>
                                       <?= $disabled('related_project') ?>
                                       value="<?= htmlspecialchars($cohort['related_project'] ?? '') ?>">
                                <?php if ($isRequired('related_project')): ?>
                                <div class="invalid-feedback">El proyecto es requerido.</div>
                                <?php endif; ?>
                            </div>
                            <div class="col-md-6">
                                <label for="assigned_coach" class="form-label">Coach Asignado</label>
                                <input type="text" class="<?= $fieldClass('assigned_coach') ?>" id="assigned_coach" name="assigned_coach"
                                       <?= $disabled('assigned_coach') ?>
                                       value="<?= htmlspecialchars($cohort['assigned_coach'] ?? '') ?>">
                            </div>
                            <div class="col-md-6">
                                <label for="bootcamp_type" class="form-label">Bootcamp name</label>
                                <input type="text" class="<?= $fieldClass('bootcamp_type') ?>" id="bootcamp_type" name="bootcamp_type"
                                       <?= $disabled('bootcamp_type') ?>
                                       value="<?= htmlspecialchars($cohort['bootcamp_type'] ?? '') ?>">
                            </div>
                            <div class="col-md-6">
                                <label for="area" class="form-label">Área</label>
                                <select class="<?= $fieldClass('area') ?>" id="area" name="area" <?= $disabled('area') ?>>
                                    <option value="">Seleccionar área...</option>
                                    <option value="academic" <?= ($cohort['area'] ?? '') === 'academic' ? 'selected' : '' ?>>Academic</option>
                                    <option value="marketing" <?= ($cohort['area'] ?? '') === 'marketing' ? 'selected' : '' ?>>Marketing</option>
                                    <option value="admissions" <?= ($cohort['area'] ?? '') === 'admissions' ? 'selected' : '' ?>>Admissions</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="assigned_class_schedule" class="form-label">Horario Asignado</label>
                                <input type="text" class="<?= $fieldClass('assigned_class_schedule') ?>" id="assigned_class_schedule" name="assigned_class_schedule"
                                       <?= $disabled('assigned_class_schedule') ?>
                                       value="<?= htmlspecialchars($cohort['assigned_class_schedule'] ?? '') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Dias de clase</label>
                                <input type="text" class="form-control bg-light text-muted" disabled readonly
                                       value="<?= htmlspecialchars($cohort['class_days'] ?? '—') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Horario puntual</label>
                                <input type="text" class="form-control bg-light text-muted" disabled readonly
                                       value="<?= htmlspecialchars($cohort['class_time'] ?? '—') ?>">
                            </div>
                        </div>
                    </div>

                    <!-- ─── Estado ─────────────────────────────── -->
                    <div class="form-section">
                        <div class="form-section-title">
                            <i class="bi bi-flag"></i> Estado
                            <span class="kodigo-pill ms-2" data-tone="neutral">Solo lectura</span>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <label for="training_status" class="form-label">Estado de la cohorte</label>
                                <?php $editStatus = (string) ($cohort['effective_status'] ?? \App\Services\CohortStatus::forRow($cohort)); ?>
                                <input type="text" class="form-control bg-light text-muted" id="training_status"
                                       value="<?= htmlspecialchars(\App\Services\CohortStatus::label($editStatus)) ?>" readonly>
                                <div class="form-text">El estado se calcula por las fechas de inicio y fin. Cancelar o reactivar se hace desde el detalle de la cohorte.</div>
                            </div>
                        </div>
                    </div>

                    <!-- ─── Botones ────────────────────────────── -->
                    <div class="d-flex flex-column flex-sm-row gap-2 pt-3 border-top">
                        <?php if (count($editableFields ?? []) > 0): ?>
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg me-1"></i> Actualizar Cohorte
                        </button>
                        <?php else: ?>
                        <button type="button" class="btn btn-secondary" disabled>
                            <i class="bi bi-lock me-1"></i> Sin permisos para editar
                        </button>
                        <?php endif; ?>
                        <a href="/cohorts/<?= $cohort['id'] ?><?= htmlspecialchars($origin['query']) ?>" class="btn btn-outline-secondary">
                            <i class="bi bi-x-lg me-1"></i> Cancelar
                        </a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>


<?php endif; // end marketing access block ?>
