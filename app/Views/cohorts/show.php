<!-- Cohort Show View -->
<?php
use App\Core\Auth;

/** @var array<string, mixed> $cohort */
$cohort = isset($cohort) && is_array($cohort) ? $cohort : [];

/** @var array<int, array<string, mixed>> $comments */
$comments = isset($comments) && is_array($comments) ? $comments : [];

$workflowTransitions = isset($workflowTransitions) && is_array($workflowTransitions) ? $workflowTransitions : [];
$isAdmin = (bool) ($isAdmin ?? false);
$canManageStatus = (bool) ($canManageStatus ?? false);

if (!function_exists('cohortDetailStatus')) {
    /** Status of the cohort, from the single rule (DATA-001). */
    function cohortDetailStatus(array $cohort): string
    {
        return (string) ($cohort['effective_status'] ?? \App\Services\CohortStatus::forRow($cohort));
    }
}

$ts = cohortDetailStatus($cohort);
$badgeTone = \App\Services\CohortStatus::tone($ts);
$badgeLabel = \App\Services\CohortStatus::label($ts);
$badgeIcon = \App\Services\CohortStatus::icon($ts);

if (!function_exists('cohortDetailDate')) {
    function cohortDetailDate(?string $date): string
    {
        return $date ? date('d M Y', strtotime($date)) : 'Sin fecha';
    }
}

if (!function_exists('cohortDetailValue')) {
    function cohortDetailValue(?string $value): string
    {
        $value = trim((string) $value);
        return $value !== '' ? $value : 'Sin dato';
    }
}

$totalTarget = max(0, (int) ($cohort['total_admission_target'] ?? 0));
$b2bTarget = max(0, (int) ($cohort['b2b_admission_target'] ?? 0));
$b2cTarget = max(0, (int) ($cohort['b2c_admission_target'] ?? 0));
$b2bAdmissions = max(0, (int) ($cohort['b2b_admissions'] ?? 0));
$b2cAdmissions = max(0, (int) ($cohort['b2c_admissions'] ?? 0));
$actualAdmissions = $b2bAdmissions + $b2cAdmissions;
$admissionPct = $totalTarget > 0 ? min(100, (int) round(($actualAdmissions / $totalTarget) * 100)) : 0;
$targetRevenue = max(0.0, (float) ($cohort['financial_target_revenue'] ?? 0));
$actualRevenue = max(0.0, (float) ($cohort['financial_actual_revenue'] ?? 0));
// P4 (EDIT-004): the real % (exceeding the target is valid); only the bar is capped at 100.
$revenuePct = $targetRevenue > 0 ? (int) round(($actualRevenue / $targetRevenue) * 100) : 0;
$revenueBarPct = min(100, $revenuePct);
// EDIT-004: B2B / B2C parts; "Sin desglose" while the historical total is not split.
$revenueParts = [];
foreach (\App\Services\CohortService::REVENUE_BREAKDOWN as $revenueTotalField => $revenuePartFields) {
    $revenuePending = \App\Services\CohortService::revenueBreakdownPending($cohort, $revenueTotalField);
    foreach ($revenuePartFields as $revenuePartField) {
        $revenuePartValue = $cohort[$revenuePartField] ?? null;
        $revenueParts[$revenuePartField] = $revenuePending
            ? 'Sin desglose'
            : ($revenuePartValue === null ? 'Sin dato' : '$' . number_format((float) $revenuePartValue, 2));
    }
}

// DET-001: progress by dates in the status layer, recalculated on every request.
$trainingProgressLabel = \App\Services\CohortStatus::trainingProgressLabel(
    $cohort['start_date'] ?? null,
    $cohort['end_date'] ?? null,
);

$classDaysLabel = trim((string) ($cohort['class_days'] ?? ''));
$classDaysLabel = $classDaysLabel !== '' ? $classDaysLabel : 'Sin definir';
$classTimeLabel = trim((string) ($cohort['class_time'] ?? ''));
$classTimeLabel = $classTimeLabel !== '' ? $classTimeLabel : 'Sin definir';
$commentCount = count($comments ?? []);
$riskCount = 0;
foreach (($comments ?? []) as $comment) {
    if (($comment['category'] ?? '') === 'risk') {
        $riskCount++;
    }
}

$areaMap = ['academic' => 'Academic', 'marketing' => 'Marketing', 'admissions' => 'Admissions'];
$areaLabel = $areaMap[$cohort['area'] ?? ''] ?? 'Sin area';

// DET-002: state of the four milestones by the El Salvador date, recalculated on every request.
$milestones = [
    'start' => ['label' => 'Inicio', 'date' => $cohort['start_date'] ?? null, 'icon' => 'bi-flag'],
    'half' => ['label' => '50%', 'date' => $cohort['training_date_50'] ?? null, 'icon' => 'bi-signpost-2'],
    'three_quarters' => ['label' => '75%', 'date' => $cohort['training_date_75'] ?? null, 'icon' => 'bi-signpost-split'],
    'end' => ['label' => 'Fin', 'date' => $cohort['end_date'] ?? null, 'icon' => 'bi-trophy'],
];
$milestoneStates = \App\Services\CohortStatus::milestones(array_map(static fn(array $m): ?string => $m['date'], $milestones));
$hasMilestoneStates = !in_array($ts, [\App\Services\CohortStatus::CANCELLED, \App\Services\CohortStatus::NO_DATES], true);
$timelineProgress = $hasMilestoneStates
    ? \App\Services\CohortStatus::trainingProgress($cohort['start_date'] ?? null, $cohort['end_date'] ?? null)
    : null;

// DET-006: way back to the view the user came from.
$origin ??= \App\Services\CohortService::origin([]);
$originQuery = htmlspecialchars($origin['query']);

$catTones = [
    'risk'           => 'danger',
    'general'        => 'neutral',
    'change_request' => 'info',
];
$catLabels = [
    'risk' => 'Riesgo',
    'general' => 'General',
    'change_request' => 'Solicitud de cambio',
];
$canDeleteThisCohort = in_array($ts, \App\Services\CohortStatus::DELETABLE, true);
// Manual actions only (D1): cancel and reactivate. Start/complete come from the dates.
$workflowActionMap = [
    'cancelled' => [
        'title' => 'Cancelar cohorte',
        'description' => 'Usa esta acción cuando la cohorte no se ejecutará y debe quedar fuera del flujo activo.',
        'buttonClass' => 'btn-danger',
        'icon' => 'bi-x-circle',
        'requiresReason' => true,
        'reasonLabel' => 'Motivo de cancelación',
        'placeholder' => 'Ej. No alcanzó estudiantes mínimos o se pausó el proyecto.',
    ],
    'reactivate' => [
        'title' => 'Reactivar cohorte',
        'description' => 'Quita la cancelación; el estado vuelve a calcularse por las fechas de inicio y fin. Requiere fechas, coach y horario.',
        'buttonClass' => 'btn-secondary',
        'icon' => 'bi-arrow-counterclockwise',
        'requiresReason' => false,
        'reasonLabel' => '',
        'placeholder' => '',
    ],
];
?>

<div class="d-flex flex-wrap align-items-center gap-3 mb-3">
    <a href="<?= htmlspecialchars($origin['url']) ?>" class="btn btn-outline-secondary btn-sm" data-origin-back>
        <i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Regresar<span class="visually-hidden"> a <?= htmlspecialchars($origin['label']) ?></span>
    </a>
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb mb-0">
            <li class="breadcrumb-item"><a href="<?= htmlspecialchars($origin['url']) ?>" class="text-decoration-none"><?= htmlspecialchars($origin['label']) ?></a></li>
            <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($cohort['name']) ?></li>
        </ol>
    </nav>
</div>

<?php if ($msg = Auth::getFlash('success')): ?>
    <div class="alert alert-success alert-dismissible fade show" role="alert">
        <?= htmlspecialchars($msg) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<?php if ($msg = Auth::getFlash('error')): ?>
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
        <?= htmlspecialchars($msg) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<section class="cohort-detail-hero mb-4">
    <div class="cohort-detail-hero__content">
        <span class="dashboard-hero__eyebrow">
            <i class="bi bi-collection"></i>
            <?= htmlspecialchars($cohort['cohort_code'] ?? 'N/A') ?>
        </span>
        <h1><?= htmlspecialchars($cohort['name']) ?></h1>
        <div class="cohort-detail-hero__meta">
            <span><i class="bi bi-mortarboard"></i><?= htmlspecialchars(cohortDetailValue($cohort['bootcamp_type'] ?? null)) ?></span>
            <span><i class="bi bi-briefcase"></i><?= htmlspecialchars(cohortDetailValue($cohort['related_project'] ?? null)) ?></span>
            <span><i class="bi bi-person-workspace"></i><?= htmlspecialchars(cohortDetailValue($cohort['assigned_coach'] ?? null)) ?></span>
        </div>
    </div>
    <div class="cohort-detail-hero__actions">
        <span class="kodigo-pill" data-tone="<?= htmlspecialchars($badgeTone) ?>">
            <span class="kodigo-pill__dot" aria-hidden="true"></span>
            <i class="bi <?= htmlspecialchars($badgeIcon) ?> me-1" aria-hidden="true"></i><?= htmlspecialchars($badgeLabel) ?>
        </span>
        <div class="d-flex flex-wrap gap-2 justify-content-end">
            <?php /* Oculto temporalmente: MarketingStageRepository roto, pendiente de fix.
            <a href="/cohorts/<?= (int) $cohort['id'] ?>/marketing" class="btn btn-light btn-sm">
                <i class="bi bi-megaphone me-1"></i> Marketing
            </a>
            */ ?>
            <?php if ($canEdit ?? false): ?>
                <a href="/cohorts/<?= (int) $cohort['id'] ?>/edit<?= $originQuery ?>" class="btn btn-outline-light btn-sm">
                    <i class="bi bi-pencil me-1"></i> Editar
                </a>
            <?php endif; ?>
            <?php if (($canDelete ?? false) && $canDeleteThisCohort): ?>
                <form method="POST" action="/cohorts/<?= (int) $cohort['id'] ?><?= $originQuery ?>"
                      data-confirm="Esta acción elimina la cohorte de forma permanente."
                      data-confirm-title="Eliminar cohorte"
                      data-confirm-tone="danger"
                      data-confirm-button="Eliminar"
                      data-confirm-code="<?= htmlspecialchars((string) ($cohort['cohort_code'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="_method" value="DELETE">
                    <input type="hidden" name="confirm_code" value="">
                    <button type="submit" class="btn btn-outline-light btn-sm">
                        <i class="bi bi-trash me-1" aria-hidden="true"></i> Eliminar
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</section>

<div class="cohort-detail-summary mb-4">
    <article class="cohort-detail-kpi">
        <span class="cohort-detail-kpi__icon is-primary"><i class="bi bi-people"></i></span>
        <div>
            <p>Admisiones</p>
            <strong><?= $actualAdmissions ?> / <?= $totalTarget ?></strong>
            <small><?= $admissionPct ?>% de avance</small>
        </div>
    </article>
    <article class="cohort-detail-kpi">
        <span class="cohort-detail-kpi__icon is-info"><i class="bi bi-building"></i></span>
        <div>
            <p>Inscritos B2B/B2C</p>
            <strong><?= $b2bAdmissions ?> / <?= $b2cAdmissions ?></strong>
            <small>Meta <?= $b2bTarget ?> / <?= $b2cTarget ?></small>
        </div>
    </article>
    <article class="cohort-detail-kpi">
        <span class="cohort-detail-kpi__icon is-success"><i class="bi bi-calendar-check"></i></span>
        <div>
            <p>Progreso training</p>
            <strong data-training-progress><?= htmlspecialchars($trainingProgressLabel) ?></strong>
            <small><?= htmlspecialchars($classDaysLabel) ?> | <?= htmlspecialchars($classTimeLabel) ?></small>
        </div>
    </article>
    <article class="cohort-detail-kpi">
        <span class="cohort-detail-kpi__icon is-danger"><i class="bi bi-exclamation-triangle"></i></span>
        <div>
            <p>Revenue</p>
            <strong>$<?= number_format($actualRevenue, 2) ?> / $<?= number_format($targetRevenue, 2) ?></strong>
            <small><?= $revenuePct ?>% de cumplimiento</small>
        </div>
    </article>
</div>

<div class="row g-4">
    <div class="col-xl-8">
        <section class="kodigo-card cohort-detail-panel mb-4" data-elevation="1">
            <div class="kodigo-card__header">
                <div>
                    <h2 class="kodigo-card__title"><i class="bi bi-calendar-range"></i> Timeline de entrenamiento</h2>
                    <p class="kodigo-card__subtitle">Hitos principales para seguimiento academico y operativo.</p>
                </div>
            </div>
            <div class="kodigo-card__body">
                <?php if ($ts === \App\Services\CohortStatus::CANCELLED): ?>
                    <p class="small text-muted mb-3" data-timeline-note><i class="bi bi-info-circle me-1" aria-hidden="true"></i>Cohorte cancelada: los hitos se muestran sin estado ni avance.</p>
                <?php elseif ($timelineProgress !== null): ?>
                    <div class="mb-3" data-timeline-progress>
                        <div class="d-flex justify-content-between small mb-1">
                            <span class="text-muted">Avance de entrenamiento</span>
                            <strong><?= htmlspecialchars($trainingProgressLabel) ?></strong>
                        </div>
                        <div class="dashboard-progress" role="progressbar" aria-label="Avance de entrenamiento" aria-valuenow="<?= $timelineProgress ?>" aria-valuemin="0" aria-valuemax="100">
                            <span data-style-width="<?= $timelineProgress ?>%"></span>
                        </div>
                    </div>
                <?php endif; ?>
                <div class="cohort-timeline">
                    <?php // EDIT-003: reference date computed from the start date; not one of the four milestones. ?>
                    <article class="cohort-timeline__item">
                        <span class="cohort-timeline__icon"><i class="bi bi-hourglass-bottom" aria-hidden="true"></i></span>
                        <div>
                            <strong>Límite de admisión</strong>
                            <span><?= htmlspecialchars(!empty($cohort['admission_deadline_date']) ? cohortDetailDate($cohort['admission_deadline_date']) : 'Sin fecha de inicio') ?></span>
                        </div>
                    </article>
                    <?php foreach ($milestones as $key => $item): ?>
                        <?php
                        ['state' => $state, 'days' => $daysLeft] = $milestoneStates[$key];
                        $state = $hasMilestoneStates ? $state : 'none';
                        $stateText = match ($state) {
                            'reached' => 'Alcanzado',
                            'next'    => 'Próximo: ' . ($daysLeft === 1 ? 'falta 1 día' : "faltan {$daysLeft} días"),
                            'pending' => 'Pendiente',
                            default   => '',
                        };
                        $dateText = $ts === \App\Services\CohortStatus::NO_DATES ? 'Sin fechas' : cohortDetailDate($item['date']);
                        ?>
                        <article class="cohort-timeline__item is-<?= $state ?>" data-milestone="<?= $key ?>" data-milestone-state="<?= $state ?>">
                            <span class="cohort-timeline__icon"><i class="bi <?= $state === 'reached' ? 'bi-check-lg' : $item['icon'] ?>" aria-hidden="true"></i></span>
                            <div>
                                <strong><?= htmlspecialchars($item['label']) ?></strong>
                                <span><?= htmlspecialchars($dateText) ?></span>
                                <?php if ($stateText !== ''): ?>
                                <span class="cohort-timeline__state"><?= htmlspecialchars($stateText) ?></span>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>

        <section class="kodigo-card cohort-detail-panel mb-4" data-elevation="1">
            <div class="kodigo-card__header">
                <div>
                    <h2 class="kodigo-card__title"><i class="bi bi-kanban"></i> Asignaciones operativas</h2>
                    <p class="kodigo-card__subtitle">Responsables, horario y contexto para coordinar la cohorte.</p>
                </div>
            </div>
            <div class="kodigo-card__body">
                <div class="cohort-info-grid">
                <div>
                    <span>Proyecto relacionado</span>
                    <strong><?= htmlspecialchars(cohortDetailValue($cohort['related_project'] ?? null)) ?></strong>
                </div>
                <div>
                    <span>Coach asignado</span>
                    <strong><?= htmlspecialchars(cohortDetailValue($cohort['assigned_coach'] ?? null)) ?></strong>
                </div>
                <div>
                    <span>Dias de clase</span>
                    <strong><?= htmlspecialchars($classDaysLabel) ?></strong>
                </div>
                <div>
                    <span>Horario puntual</span>
                    <strong><?= htmlspecialchars($classTimeLabel) ?></strong>
                </div>
                <div>
                    <span>Bootcamp name</span>
                    <strong><?= htmlspecialchars(cohortDetailValue($cohort['bootcamp_type'] ?? null)) ?></strong>
                </div>
                <div>
                    <span>Area</span>
                    <strong><?= htmlspecialchars($areaLabel) ?></strong>
                </div>
                <div class="cohort-info-grid__wide">
                    <span>Patron de horario</span>
                    <strong><?= htmlspecialchars(cohortDetailValue($cohort['assigned_class_schedule'] ?? null)) ?></strong>
                </div>
            </div>
            </div>
        </section>
    </div>

    <div class="col-xl-4">
        <?php if ($canManageStatus): ?>
            <section class="kodigo-card cohort-detail-panel mb-4" data-status-workflow data-elevation="1">
                <div class="kodigo-card__header">
                    <div>
                        <h2 class="kodigo-card__title"><i class="bi bi-arrow-repeat"></i> Workflow de estado</h2>
                        <p class="kodigo-card__subtitle">El estado se calcula por las fechas de inicio y fin. Aquí solo se puede cancelar o reactivar la cohorte.</p>
                    </div>
                </div>

                <div class="kodigo-card__body">
                <div class="mb-3 p-3 rounded border bg-light-subtle">
                    <div class="small text-uppercase text-muted fw-semibold mb-1">Estado actual</div>
                    <span class="kodigo-pill" data-tone="<?= htmlspecialchars($badgeTone) ?>">
                        <span class="kodigo-pill__dot" aria-hidden="true"></span>
                        <i class="bi <?= htmlspecialchars($badgeIcon) ?> me-1" aria-hidden="true"></i><?= htmlspecialchars($badgeLabel) ?>
                    </span>
                </div>

                <?php if ($workflowTransitions === []): ?>
                    <div class="alert alert-secondary mb-0" role="alert">
                        No hay acciones de workflow disponibles para esta cohorte en su estado actual.
                    </div>
                <?php else: ?>
                    <div class="d-grid gap-3">
                        <?php foreach ($workflowTransitions as $targetStatus): ?>
                            <?php $action = $workflowActionMap[$targetStatus] ?? null; ?>
                            <?php if (!$action): ?>
                                <?php continue; ?>
                            <?php endif; ?>
                            <form method="POST" action="/cohorts/<?= (int) $cohort['id'] ?>/status<?= $originQuery ?>" class="border rounded p-3 bg-body-tertiary">
                                <?= csrf_field() ?>
                                <input type="hidden" name="target_status" value="<?= htmlspecialchars($targetStatus) ?>">
                                <div class="d-flex flex-column gap-2">
                                    <div>
                                        <div class="fw-semibold"><?= htmlspecialchars($action['title']) ?></div>
                                        <div class="small text-muted"><?= htmlspecialchars($action['description']) ?></div>
                                    </div>
                                    <?php if ($action['requiresReason']): ?>
                                        <div>
                                            <label class="form-label"><?= htmlspecialchars($action['reasonLabel']) ?></label>
                                            <textarea name="status_reason" class="form-control" rows="2" required placeholder="<?= htmlspecialchars($action['placeholder']) ?>"></textarea>
                                        </div>
                                    <?php endif; ?>
                                    <div>
                                        <button type="submit" class="btn <?= htmlspecialchars($action['buttonClass']) ?> btn-sm">
                                            <i class="bi <?= htmlspecialchars($action['icon']) ?> me-1"></i><?= htmlspecialchars($action['title']) ?>
                                        </button>
                                    </div>
                                </div>
                            </form>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <section class="kodigo-card cohort-detail-panel mb-4" data-elevation="1">
            <div class="kodigo-card__header">
                <div>
                    <h2 class="kodigo-card__title"><i class="bi bi-graph-up-arrow"></i> Admisiones</h2>
                    <p class="kodigo-card__subtitle">Progreso acumulado B2B y B2C.</p>
                </div>
            </div>
            <div class="kodigo-card__body">
                <div class="cohort-admission-meter">
                <div class="cohort-admission-meter__top">
                    <strong><?= $admissionPct ?>%</strong>
                    <span><?= $actualAdmissions ?> de <?= $totalTarget ?></span>
                </div>
                <div class="dashboard-progress">
                    <span data-style-width="<?= $admissionPct ?>%"></span>
                </div>
            </div>
            <div class="cohort-admission-breakdown">
                <div>
                    <span>Inscritos B2B</span>
                    <strong><?= $b2bAdmissions ?></strong>
                </div>
                <div>
                    <span>Inscritos B2C</span>
                    <strong><?= $b2cAdmissions ?></strong>
                </div>
                <div>
                    <span>Meta B2B</span>
                    <strong><?= $b2bTarget ?></strong>
                </div>
                <div>
                    <span>Meta B2C</span>
                    <strong><?= $b2cTarget ?></strong>
                </div>
                <div>
                    <span>Meta total</span>
                    <strong><?= $totalTarget ?></strong>
                </div>
                <?php // DET-003: INCAF data only for INCAF projects (nothing rendered otherwise). ?>
                <?php if (\App\Services\CohortService::isIncafProject($cohort['related_project'] ?? null)): ?>
                    <?php foreach (['incaf_enrolled' => 'INCAF Inscritos', 'incaf_b2b' => 'INCAF B2B', 'incaf_b2c' => 'INCAF B2C'] as $incafField => $incafLabel): ?>
                    <div data-incaf-detail="<?= $incafField ?>">
                        <span><?= $incafLabel ?></span>
                        <strong><?= ($cohort[$incafField] ?? null) === null ? 'Sin dato' : (int) $cohort[$incafField] ?></strong>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
            </div>
        </section>

        <section class="kodigo-card cohort-detail-panel mb-4" data-elevation="1">
            <div class="kodigo-card__header">
                <div>
                    <h2 class="kodigo-card__title"><i class="bi bi-currency-dollar"></i> Finanzas</h2>
                    <p class="kodigo-card__subtitle">Seguimiento de ingresos vs meta por cohorte.</p>
                </div>
            </div>
            <div class="kodigo-card__body">
            <div class="cohort-admission-meter">
                <div class="cohort-admission-meter__top">
                    <strong><?= $revenuePct ?>%</strong>
                    <span>$<?= number_format($actualRevenue, 2) ?> de $<?= number_format($targetRevenue, 2) ?></span>
                </div>
                <div class="dashboard-progress">
                    <span data-style-width="<?= $revenueBarPct ?>%"></span>
                </div>
            </div>
            <div class="cohort-admission-breakdown">
                <div>
                    <span>Meta ingresos</span>
                    <strong>$<?= number_format($targetRevenue, 2) ?></strong>
                </div>
                <div>
                    <span>Ingresos actuales</span>
                    <strong>$<?= number_format($actualRevenue, 2) ?></strong>
                </div>
                <div>
                    <span>Brecha</span>
                    <strong>$<?= number_format(max(0, $targetRevenue - $actualRevenue), 2) ?></strong>
                </div>
                <div>
                    <span>Cumplimiento</span>
                    <strong><?= $revenuePct ?>%</strong>
                </div>
                <?php foreach ($revenueParts as $revenuePartField => $revenuePartLabel): ?>
                <div data-revenue-detail="<?= $revenuePartField ?>">
                    <span><?= \App\Services\CohortService::REVENUE_LABELS[$revenuePartField] ?></span>
                    <strong><?= htmlspecialchars($revenuePartLabel) ?></strong>
                </div>
                <?php endforeach; ?>
            </div>
            </div>
        </section>

        <section class="kodigo-card cohort-detail-panel" data-elevation="1">
            <div class="kodigo-card__header">
                <div>
                    <h2 class="kodigo-card__title"><i class="bi bi-info-circle"></i> Informacion</h2>
                    <p class="kodigo-card__subtitle">Datos de auditoria y trazabilidad.</p>
                </div>
            </div>
            <div class="kodigo-card__body">
            <dl class="cohort-meta-list">
                <div>
                    <dt>ID</dt>
                    <dd>#<?= htmlspecialchars((string) $cohort['id']) ?></dd>
                </div>
                <div>
                    <dt>Correlativo</dt>
                    <dd><?= htmlspecialchars((string) ($cohort['correlative_number'] ?? 0)) ?></dd>
                </div>
                <div>
                    <dt>Riesgos</dt>
                    <dd><?= $riskCount ?> (<?= $commentCount ?> comentarios)</dd>
                </div>
                <div>
                    <dt>Creado</dt>
                    <dd><?= htmlspecialchars(date('d/m/Y H:i', strtotime($cohort['created_at'] ?? 'now'))) ?></dd>
                </div>
                <div>
                    <dt>Actualizado</dt>
                    <dd><?= htmlspecialchars(date('d/m/Y H:i', strtotime($cohort['updated_at'] ?? 'now'))) ?></dd>
                </div>
            </dl>
            </div>
        </section>
    </div>
</div>

<section class="kodigo-card cohort-comments mt-4" data-elevation="1">
    <div class="kodigo-card__header">
        <div>
            <h2 class="kodigo-card__title"><i class="bi bi-chat-left-text"></i> Comentarios y riesgos</h2>
            <p class="kodigo-card__subtitle">Registro compartido para decisiones, alertas y seguimiento.</p>
        </div>
        <button class="btn btn-primary btn-sm" data-bs-toggle="collapse" data-bs-target="#commentForm">
            <i class="bi bi-plus-lg me-1"></i> Nuevo comentario
        </button>
    </div>

    <div class="kodigo-card__body">
        <div class="collapse" id="commentForm">
            <div class="cohort-comment-form">
                <form method="POST" action="/cohorts/<?= (int) $cohort['id'] ?>/comments<?= $originQuery ?>">
                    <?= csrf_field() ?>
                    <div class="row g-3">
                        <div class="col-sm-6 col-lg-3">
                            <label class="form-label">Categoria</label>
                            <select name="category" class="form-select" required>
                                <option value="general">General</option>
                                <option value="risk">Riesgo</option>
                            </select>
                        </div>
                        <div class="col-sm-6 col-lg-7">
                            <label class="form-label">Comentario</label>
                            <textarea name="body" class="form-control" rows="2" required placeholder="Escribe el comentario operativo..."></textarea>
                        </div>
                        <div class="col-lg-2 d-flex align-items-end">
                            <button type="submit" class="btn btn-primary w-100">
                                <i class="bi bi-send me-1"></i> Enviar
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <?php if (empty($comments ?? [])): ?>
            <div class="kodigo-empty py-5">
                <i class="bi bi-chat kodigo-empty__icon" aria-hidden="true"></i>
                <h5 class="kodigo-empty__title">Sin comentarios</h5>
                <p class="kodigo-empty__text">Todavia no hay notas registradas para esta cohorte.</p>
            </div>
        <?php else: ?>
            <div class="cohort-comment-list">
                <?php foreach ($comments as $c): ?>
                    <article class="cohort-comment-item <?= (($c['category'] ?? '') === 'risk') ? 'is-risk' : '' ?>">
                        <div class="cohort-comment-item__body">
                            <span class="kodigo-pill" data-tone="<?= htmlspecialchars($catTones[$c['category']] ?? 'neutral') ?>">
                                <span class="kodigo-pill__dot" aria-hidden="true"></span>
                                <?= htmlspecialchars($catLabels[$c['category']] ?? $c['category']) ?>
                            </span>
                            <p><?= nl2br(htmlspecialchars($c['body'])) ?></p>
                        </div>
                        <div class="cohort-comment-item__meta">
                            <strong><?= htmlspecialchars($c['author_name'] ?? 'Sistema') ?></strong>
                            <span><?= htmlspecialchars(date('d/m/Y', strtotime($c['created_at']))) ?></span>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>
