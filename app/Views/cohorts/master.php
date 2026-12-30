<?php
use App\Core\Auth;

/** @var array<int, array<string, mixed>> $cohorts */
$cohorts = isset($cohorts) && is_array($cohorts) ? $cohorts : [];
$filters = isset($filters) && is_array($filters) ? $filters : [];
$activeFilters = isset($activeFilters) && is_array($activeFilters) ? $activeFilters : [];
$bootcampTypes = isset($bootcampTypes) && is_array($bootcampTypes) ? $bootcampTypes : [];
$projectNames = isset($projectNames) && is_array($projectNames) ? $projectNames : [];
// Applied filters, carried by Ver finanzas, CSV and XLSX.
$querySuffix = !empty($activeFilters) ? ('?' . http_build_query($activeFilters)) : '';
// DET-006: origin and filters carried by the links to the detail and edit pages.
$originQuery = htmlspecialchars(\App\Services\CohortService::originQuery('plan-maestro', $activeFilters));

$totalRows = (int) ($totalRows ?? 0);
$totalAdmissionsTarget = max(0, (int) ($totalAdmissionsTarget ?? 0));
$totalAdmissionsActual = max(0, (int) ($totalAdmissionsActual ?? 0));
$totalRevenueTarget = max(0.0, (float) ($totalRevenueTarget ?? 0));
$totalRevenueActual = max(0.0, (float) ($totalRevenueActual ?? 0));
$atRiskAdmissionsCount = max(0, (int) ($atRiskAdmissionsCount ?? 0));

// DATA-003: same formula and 1 decimal as the Dashboard (CohortService::admissionPct).
$admissionsPct = (float) ($admissionsPct ?? \App\Services\CohortService::admissionPct($totalAdmissionsActual, $totalAdmissionsTarget));
$revenuePct = $totalRevenueTarget > 0 ? min(100, (int) round(($totalRevenueActual / $totalRevenueTarget) * 100)) : 0;

if (!function_exists('masterDate')) {
    function masterDate(?string $date): string
    {
        return $date ? date('d/m/Y', strtotime($date)) : '—';
    }
}

if (!function_exists('masterCurrency')) {
    function masterCurrency(float $value): string
    {
        return '$' . number_format($value, 2);
    }
}

if (!function_exists('masterStatusLabel')) {
    function masterStatusLabel(?string $status): string
    {
        return \App\Services\CohortStatus::label($status);
    }
}

if (!function_exists('masterStatusTone')) {
    function masterStatusTone(?string $status): string
    {
        return \App\Services\CohortStatus::tone($status);
    }
}
?>

<section class="cohorts-hero mb-4">
    <div>
        <div class="dashboard-eyebrow">
            <i class="bi bi-grid-1x2"></i>
            Vision integral
        </div>
        <h2 class="cohorts-hero__title">Plan Maestro Cohort</h2>
        <p class="cohorts-hero__copy">Tablero unificado para monitorear admisiones, finanzas, calendario y responsables por cohorte.</p>
    </div>
    <div class="cohorts-hero__actions">
        <a href="/cohorts/finance<?= htmlspecialchars($querySuffix) ?>" class="btn btn-light">
            <i class="bi bi-cash-coin me-1"></i> Ver finanzas
        </a>
    </div>
</section>

<?php if ($msg = Auth::getFlash('success')): ?>
    <div class="alert alert-success alert-dismissible fade show" role="alert">
        <?= htmlspecialchars($msg) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>
<?php if ($msg = Auth::getFlash('info')): ?>
    <div class="alert alert-info alert-dismissible fade show" role="alert">
        <?= htmlspecialchars($msg) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<div class="row g-3 mb-4">
    <div class="col-6 col-xl-3">
        <article class="cohort-summary-card cohort-summary-card--primary h-100">
            <span><i class="bi bi-table"></i></span>
            <div>
                <strong><?= $totalRows ?></strong>
                <small>Cohortes filtradas</small>
            </div>
        </article>
    </div>
    <div class="col-6 col-xl-3">
        <article class="cohort-summary-card cohort-summary-card--info h-100">
            <span><i class="bi bi-people"></i></span>
            <div>
                <strong><?= $totalAdmissionsActual ?> / <?= $totalAdmissionsTarget ?></strong>
                <small>Inscritos (<?= number_format($admissionsPct, 1) ?>%)</small>
            </div>
        </article>
    </div>
    <div class="col-6 col-xl-3">
        <article class="cohort-summary-card cohort-summary-card--success h-100">
            <span><i class="bi bi-cash-stack"></i></span>
            <div>
                <strong><?= htmlspecialchars(masterCurrency($totalRevenueActual)) ?></strong>
                <small>Revenue (<?= $revenuePct ?>%)</small>
            </div>
        </article>
    </div>
    <div class="col-6 col-xl-3">
        <article class="cohort-summary-card cohort-summary-card--warning h-100">
            <span><i class="bi bi-exclamation-triangle"></i></span>
            <div>
                <strong><?= $atRiskAdmissionsCount ?></strong>
                <small>Cohortes con riesgo de admision</small>
            </div>
        </article>
    </div>
</div>

<div class="kodigo-card cohort-filter-panel mb-4" id="master-filters" data-elevation="1">
    <div class="kodigo-card__header">
        <div>
            <h3 class="kodigo-card__title"><i class="bi bi-funnel text-primary"></i> Filtros del plan maestro</h3>
            <p class="kodigo-card__subtitle">Filtra por busqueda, cohorte, proyecto, fechas, población y estado.</p>
        </div>
    </div>
    <div class="kodigo-card__body">
        <form method="GET" action="/cohorts/master" class="row g-3">
        <?php foreach (['closed_year', 'upcoming_days'] as $windowKey): ?>
            <?php if (($filters[$windowKey] ?? '') !== ''): ?>
            <input type="hidden" name="<?= $windowKey ?>" value="<?= htmlspecialchars((string) $filters[$windowKey]) ?>">
            <?php endif; ?>
        <?php endforeach; ?>
        <div class="col-12 col-xl-4">
            <label for="search" class="form-label">Busqueda</label>
            <input type="search" class="form-control" id="search" name="search" value="<?= htmlspecialchars((string) ($filters['search'] ?? '')) ?>" placeholder="Codigo, cohorte, coach, proyecto...">
        </div>
        <div class="col-12 col-md-6 col-xl-2">
            <label for="bootcamp_type" class="form-label">Bootcamp name</label>
            <select class="form-select" id="bootcamp_type" name="bootcamp_type">
                <option value="">Todos</option>
                <?php foreach (($bootcampTypes ?? []) as $type): ?>
                    <option value="<?= htmlspecialchars($type) ?>" <?= (($filters['bootcamp_type'] ?? '') === $type) ? 'selected' : '' ?>>
                        <?= htmlspecialchars($type) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-12 col-md-6 col-xl-2">
            <label for="related_project" class="form-label">Proyecto</label>
            <select class="form-select" id="related_project" name="related_project">
                <option value="">Todos</option>
                <?php foreach (($projectNames ?? []) as $project): ?>
                    <option value="<?= htmlspecialchars($project) ?>" <?= (($filters['related_project'] ?? '') === $project) ? 'selected' : '' ?>>
                        <?= htmlspecialchars($project) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-xl-2">
            <label for="start_date" class="form-label">Inicio desde</label>
            <input type="date" class="form-control" id="start_date" name="start_date" value="<?= htmlspecialchars((string) ($filters['start_date'] ?? '')) ?>">
        </div>
        <div class="col-6 col-xl-2">
            <label for="end_date" class="form-label">Inicio hasta</label>
            <input type="date" class="form-control" id="end_date" name="end_date" value="<?= htmlspecialchars((string) ($filters['end_date'] ?? '')) ?>">
        </div>
        <div class="col-6 col-xl-2">
            <label for="business_model" class="form-label">Población</label>
            <select class="form-select" id="business_model" name="business_model">
                <option value="">Todos</option>
                <option value="b2b" <?= (($filters['business_model'] ?? '') === 'b2b') ? 'selected' : '' ?>>B2B</option>
                <option value="b2c" <?= (($filters['business_model'] ?? '') === 'b2c') ? 'selected' : '' ?>>B2C</option>
            </select>
        </div>
        <div class="col-6 col-xl-2">
            <label for="cohort_status" class="form-label">Estado</label>
            <select class="form-select" id="cohort_status" name="cohort_status">
                <option value="">Todos</option>
                <?php foreach (\App\Services\CohortStatus::LABELS as $statusKey => $statusLabel): ?>
                <option value="<?= $statusKey ?>" <?= (($filters['cohort_status'] ?? '') === $statusKey) ? 'selected' : '' ?>><?= htmlspecialchars($statusLabel) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-12 d-flex flex-wrap gap-2">
            <button type="submit" class="btn btn-primary">
                <i class="bi bi-search me-1"></i> Aplicar filtros
            </button>
            <a href="/cohorts/master" class="btn btn-outline-secondary">Restablecer</a>
            <div class="d-flex flex-wrap flex-grow-1 flex-lg-grow-0 gap-2 ms-lg-auto" role="group" aria-label="Exportar">
                <a href="/cohorts/master/export/csv<?= htmlspecialchars($querySuffix) ?>" class="btn btn-outline-secondary">
                    <i class="bi bi-filetype-csv me-1" aria-hidden="true"></i> CSV
                </a>
                <a href="/cohorts/master/export/xlsx<?= htmlspecialchars($querySuffix) ?>" class="btn btn-outline-secondary">
                    <i class="bi bi-file-earmark-spreadsheet me-1" aria-hidden="true"></i> XLSX
                </a>
            </div>
        </div>
    </form>
    <?php $emptyFiltersText = 'Sin filtros: todas las cohortes'; ?>
    <?php require APP_ROOT . '/app/Views/partials/active-filters.php'; ?>
    </div>
</div>

<section class="kodigo-card" data-elevation="1">
    <div class="kodigo-card__header">
        <div>
            <h3 class="kodigo-card__title"><i class="bi bi-table text-primary"></i> Matriz Cohort Plan</h3>
            <p class="kodigo-card__subtitle">Incluye cohort, admisiones, revenue, dias de clase, horario, coach y progreso.</p>
        </div>
    </div>
    <div class="kodigo-card__body">
    <?php if (empty($cohorts)): ?>
        <div class="kodigo-empty py-5">
            <i class="bi bi-funnel kodigo-empty__icon" aria-hidden="true"></i>
            <h5 class="kodigo-empty__title">Sin resultados</h5>
            <p class="kodigo-empty__text">No hay cohortes con los filtros actuales.</p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Cohort</th>
                        <th>Bootcamp name</th>
                        <th>Proyecto</th>
                        <th>Coach</th>
                        <th>Dias</th>
                        <th>Horario</th>
                        <th>Inscritos</th>
                        <th>Revenue</th>
                        <th>Semaforo</th>
                        <th>Estado</th>
                        <th>Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($cohorts as $cohort): ?>
                        <?php
                        $b2bTarget = max(0, (int) ($cohort['b2b_admission_target'] ?? 0));
                        $b2cTarget = max(0, (int) ($cohort['b2c_admission_target'] ?? 0));
                        $totalTarget = max(0, (int) ($cohort['total_admission_target'] ?? 0));
                        $b2bActual = max(0, (int) ($cohort['b2b_admissions'] ?? 0));
                        $b2cActual = max(0, (int) ($cohort['b2c_admissions'] ?? 0));
                        $totalActual = $b2bActual + $b2cActual;
                        $admissionProgress = $totalTarget > 0 ? min(100, (int) round(($totalActual / $totalTarget) * 100)) : 0;

                        $targetRevenue = max(0.0, (float) ($cohort['financial_target_revenue'] ?? 0));
                        $actualRevenue = max(0.0, (float) ($cohort['financial_actual_revenue'] ?? 0));
                        // P4 (EDIT-004): the real % (exceeding the target is valid); only the bar is capped at 100.
                        $revenueProgress = $targetRevenue > 0 ? (int) round(($actualRevenue / $targetRevenue) * 100) : 0;
                        $revenueBar = min(100, $revenueProgress);
                        $revenuePending = \App\Services\CohortService::revenueBreakdownPending($cohort, 'financial_target_revenue')
                            || \App\Services\CohortService::revenueBreakdownPending($cohort, 'financial_actual_revenue');

                        $semaphore = 'Alto riesgo';
                        $semaphoreTone = 'danger';
                        if ($admissionProgress >= 90 && $revenueProgress >= 90) {
                            $semaphore = 'Saludable';
                            $semaphoreTone = 'success';
                        } elseif ($admissionProgress >= 70 || $revenueProgress >= 70) {
                            $semaphore = 'Atencion';
                            $semaphoreTone = 'warning';
                        }
                        ?>
                        <tr>
                            <td>
                                <a href="/cohorts/<?= (int) $cohort['id'] ?><?= $originQuery ?>" class="text-decoration-none fw-semibold">
                                    <?= htmlspecialchars((string) ($cohort['cohort_code'] ?? 'N/A')) ?>
                                </a>
                                <div class="small text-muted"><?= htmlspecialchars((string) ($cohort['name'] ?? '—')) ?></div>
                            </td>
                            <td><?= htmlspecialchars((string) ($cohort['bootcamp_type'] ?? '—')) ?></td>
                            <td><?= htmlspecialchars((string) ($cohort['related_project'] ?? '—')) ?></td>
                            <td><?= htmlspecialchars((string) ($cohort['assigned_coach'] ?? '—')) ?></td>
                            <td><?= htmlspecialchars((string) ($cohort['class_days'] ?? '—')) ?></td>
                            <td>
                                <div><?= htmlspecialchars((string) ($cohort['class_time'] ?? '—')) ?></div>
                                <small class="text-muted"><?= htmlspecialchars((string) ($cohort['assigned_class_schedule'] ?? '—')) ?></small>
                            </td>
                            <td style="min-width: 220px;">
                                <div class="d-flex justify-content-between small mb-1">
                                    <span><?= $totalActual ?> / <?= $totalTarget ?></span>
                                    <span><?= $admissionProgress ?>%</span>
                                </div>
                                <div class="dashboard-mini-progress mb-1"><span data-style-width="<?= $admissionProgress ?>%"></span></div>
                                <small class="text-muted">Inscritos B2B <?= $b2bActual ?>/<?= $b2bTarget ?> | Inscritos B2C <?= $b2cActual ?>/<?= $b2cTarget ?></small>
                            </td>
                            <td style="min-width: 220px;">
                                <div class="d-flex justify-content-between small mb-1">
                                    <span><?= htmlspecialchars(masterCurrency($actualRevenue)) ?> / <?= htmlspecialchars(masterCurrency($targetRevenue)) ?></span>
                                    <span><?= $revenueProgress ?>%</span>
                                </div>
                                <div class="dashboard-mini-progress"><span data-style-width="<?= $revenueBar ?>%"></span></div>
                                <?php if ($revenuePending): ?>
                                <span class="kodigo-pill mt-1" data-tone="warning" data-revenue-pending><span class="kodigo-pill__dot" aria-hidden="true"></span>Sin desglose</span>
                                <?php endif; ?>
                            </td>
<td>
                                <span class="kodigo-pill" data-tone="<?= htmlspecialchars($semaphoreTone) ?>"><span class="kodigo-pill__dot" aria-hidden="true"></span><?= htmlspecialchars($semaphore) ?></span>
                                <div class="small text-muted mt-1">Adm <?= $admissionProgress ?>% | Rev <?= $revenueProgress ?>%</div>
                            </td>
                            <td>
                                <span class="kodigo-pill" data-tone="<?= htmlspecialchars(masterStatusTone($cohort['effective_status'] ?? null)) ?>"><span class="kodigo-pill__dot" aria-hidden="true"></span><?= htmlspecialchars(masterStatusLabel($cohort['effective_status'] ?? null)) ?></span>
                                <div class="small text-muted mt-1"><?= htmlspecialchars(masterDate($cohort['start_date'] ?? null)) ?> - <?= htmlspecialchars(masterDate($cohort['end_date'] ?? null)) ?></div>
                            </td>
                            <td>
                                <div class="d-flex gap-1">
                                    <a href="/cohorts/<?= (int) $cohort['id'] ?><?= $originQuery ?>" class="btn btn-sm btn-outline-primary" title="Ver detalle">
                                        <i class="bi bi-eye"></i>
                                    </a>
                                    <?php if ($canEdit ?? false): ?>
                                        <a href="/cohorts/<?= (int) $cohort['id'] ?>/edit<?= $originQuery ?>" class="btn btn-sm btn-outline-warning" title="Editar">
                                            <i class="bi bi-pencil"></i>
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    </div>
</section>
