<?php

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;
use App\Repositories\AuditRepository;
use App\Repositories\CohortRepository;
use DateTime;

/**
 * CohortService
 *
 * Business logic for cohort management.
 * Validates data and delegates persistence to the repository.
 * Computes calculated fields (50 % / 75 % training dates).
 */
class CohortService
{
    public const STATUS_NOT_STARTED = 'not_started';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';

    /** Single label set (DATA-001); kept here for existing callers. */
    public const STATUS_LABELS = CohortStatus::LABELS;

    /**
     * DATA-002: fields a cohort must have when it is created, edited by admin
     * or imported (field => label for the error message). bootcamp_type is
     * left out until the official bootcamp list exists.
     */
    public const REQUIRED_FIELDS = [
        'name'            => 'nombre',
        'related_project' => 'proyecto',
        'start_date'      => 'fecha de inicio',
        'end_date'        => 'fecha de fin',
    ];

    /** EDIT-001: admissions fields that only exist for INCAF projects (NULL = no data). */
    public const INCAF_FIELDS = ['incaf_enrolled', 'incaf_b2b', 'incaf_b2c'];

    /**
     * EDIT-004: each revenue total and its [B2B, B2C] parts (NULL = no data).
     * Totals never come from input: CohortRepository::prepareData() derives
     * them with revenueTotals().
     */
    public const REVENUE_BREAKDOWN = [
        'financial_target_revenue' => ['financial_target_revenue_b2b', 'financial_target_revenue_b2c'],
        'financial_actual_revenue' => ['financial_actual_revenue_b2b', 'financial_actual_revenue_b2c'],
    ];

    /** EDIT-004: the four editable revenue fields. */
    public const REVENUE_BREAKDOWN_FIELDS = [
        'financial_target_revenue_b2b',
        'financial_target_revenue_b2c',
        'financial_actual_revenue_b2b',
        'financial_actual_revenue_b2c',
    ];

    /** Largest DECIMAL(12,2) value: each part and their sum must fit. */
    public const REVENUE_MAX = 9999999999.99;

    /** Labels for messages and audit_log ("Meta B2B/B2C" are admission targets). */
    public const REVENUE_LABELS = [
        'financial_target_revenue'     => 'Meta ingresos',
        'financial_actual_revenue'     => 'Ingreso actual',
        'financial_target_revenue_b2b' => 'Meta ingresos B2B',
        'financial_target_revenue_b2c' => 'Meta ingresos B2C',
        'financial_actual_revenue_b2b' => 'Ingreso actual B2B',
        'financial_actual_revenue_b2c' => 'Ingreso actual B2C',
    ];

    private const LIST_FILTERS = ['search', 'bootcamp_type', 'related_project', 'start_date', 'end_date', 'business_model', 'cohort_status'];

    /**
     * DET-006: views that link to the cohort detail (?from=<key>). Closed list:
     * the way back is always one of these paths plus its own known filters.
     */
    public const ORIGINS = [
        'cohortes'     => ['path' => '/cohorts',        'label' => 'Cohortes',     'section' => 'cohorts',        'filters' => [...self::LIST_FILTERS, 'closed_year', 'upcoming_days']],
        'plan-maestro' => ['path' => '/cohorts/master', 'label' => 'Plan Maestro', 'section' => 'cohorts_master', 'filters' => [...self::LIST_FILTERS, 'closed_year', 'upcoming_days']],
        'dashboard'    => ['path' => '/',               'label' => 'Dashboard',    'section' => 'dashboard',      'filters' => ['year']],
        'alertas'      => ['path' => '/alerts',         'label' => 'Alertas',      'section' => 'alerts',         'filters' => []],
        'coaches'      => ['path' => '/coaches',        'label' => 'Coaches',      'section' => 'coaches',        'filters' => ['coach', 'bootcamp_type']],
        'reportes'     => ['path' => '/reports',        'label' => 'Reportes',     'section' => 'reports',        'filters' => ['area', 'date_from', 'date_to'], 'hidden' => true], // GLB-001
        'marketing'    => ['path' => '/marketing',      'label' => 'Marketing',    'section' => 'marketing',      'filters' => self::LIST_FILTERS],
    ];

    /** Reactivating a cancelled cohort: its status goes back to the date rule. */
    public const ACTION_REACTIVATE = 'reactivate';

    /**
     * Manual workflow (DATA-001 / D1): the only manual status is "cancelled".
     * Every other status comes from the dates, so there is no "start" or
     * "complete" action until EDIT-005.
     */
    private const WORKFLOW_TRANSITIONS = [
        CohortStatus::NOT_STARTED => [self::STATUS_CANCELLED],
        CohortStatus::IN_PROGRESS => [self::STATUS_CANCELLED],
        CohortStatus::NO_DATES    => [self::STATUS_CANCELLED],
        CohortStatus::COMPLETED   => [],
        CohortStatus::CANCELLED   => [self::ACTION_REACTIVATE],
    ];

    private CohortRepository $cohortRepo;
    private AuditRepository $auditRepo;

    public function __construct()
    {
        $this->cohortRepo = new CohortRepository();
        $this->auditRepo = new AuditRepository();
    }

    // ─── Reads ───────────────────────────────────────────

    /**
     * Get all cohorts with calculated milestone dates.
     */
    public function getAllCohorts(): array
    {
        $rows = $this->cohortRepo->findAll();
        return array_map(fn(array $row) => $this->enrichWithMilestones($row), $rows);
    }

    /**
     * Get cohorts using combinable filters.
     */
    public function getFilteredCohorts(array $filters): array
    {
        $normalizedFilters = $this->normalizeFilters($filters);
        $rows = $this->cohortRepo->findByFilters($normalizedFilters);

        return array_map(fn(array $row) => $this->enrichWithMilestones($row), $rows);
    }

    /**
     * DATA-003: totals (cohorts, admissions, target, revenue) for the same
     * filters getFilteredCohorts() applies, from one SQL query.
     */
    public function getTotals(array $filters = []): array
    {
        return $this->cohortRepo->getTotals($this->normalizeFilters($filters));
    }

    /**
     * DATA-003: admissions completion %, the one formula used by Dashboard
     * and Plan Maestro: 1 decimal, capped at 100, 0 when there is no target.
     */
    public static function admissionPct(int $actual, int $target): float
    {
        if ($target <= 0) {
            return 0.0;
        }

        return min(100.0, round(($actual / $target) * 100, 1));
    }

    /**
     * DASH-007: B2B / B2C / Pendiente as shares of the admissions target,
     * 1 decimal, always adding up to exactly 100.0 (largest remainder method,
     * computed in tenths of a percent with integer arithmetic).
     * Over-admission (admissions > target): Pendiente = 0 and the base is the
     * admissions, so the shares still add up to 100. Target 0: no shares
     * ('base' = 0), the view shows an empty state instead of dividing by zero.
     *
     * @return array{base: int, over_admitted: bool,
     *               counts: array{b2b: int, b2c: int, pending: int},
     *               pct: array{b2b: float, b2c: float, pending: float}}
     */
    public static function admissionShares(int $b2b, int $b2c, int $target): array
    {
        $b2b = max(0, $b2b);
        $b2c = max(0, $b2c);
        $target = max(0, $target);
        $admissions = $b2b + $b2c;
        $counts = ['b2b' => $b2b, 'b2c' => $b2c, 'pending' => max(0, $target - $admissions)];
        $base = $target > 0 ? max($target, $admissions) : 0;

        if ($base === 0) {
            return ['base' => 0, 'over_admitted' => false, 'counts' => $counts, 'pct' => ['b2b' => 0.0, 'b2c' => 0.0, 'pending' => 0.0]];
        }

        $tenths = [];
        $remainders = [];
        foreach ($counts as $key => $count) {
            $tenths[$key] = intdiv($count * 1000, $base);
            $remainders[$key] = ($count * 1000) % $base;
        }
        // Hand the missing tenths to the largest remainders (ties: display order).
        $order = array_keys($counts);
        uksort($remainders, static fn(string $a, string $b): int => [$remainders[$b], array_search($a, $order, true)] <=> [$remainders[$a], array_search($b, $order, true)]);
        $missing = 1000 - array_sum($tenths);
        foreach (array_slice(array_keys($remainders), 0, $missing) as $key) {
            $tenths[$key]++;
        }

        return [
            'base'          => $base,
            'over_admitted' => $admissions > $target,
            'counts'        => $counts,
            'pct'           => array_map(static fn(int $t): float => $t / 10, $tenths),
        ];
    }

    /**
     * Get all available bootcamp types for filter dropdown.
     *
     * @return string[]
     */
    public function getBootcampTypes(): array
    {
        return $this->cohortRepo->findBootcampTypes();
    }

    /**
     * Distinct project names for filtering.
     */
    public function getProjectNames(): array
    {
        return $this->cohortRepo->findProjectNames();
    }

    /**
     * Distinct months (YYYY-MM) for the finance month filter.
     *
     * @return string[]
     */
    public function getAvailableMonths(): array
    {
        return $this->cohortRepo->findAvailableMonths();
    }

    /**
     * Distinct calendar years (YYYY) available for the finance year filter.
     *
     * @return string[]
     */
    public function getAvailableYears(): array
    {
        return $this->cohortRepo->findAvailableYears();
    }

    /**
     * Financial aggregation by month (filtered).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getFinancialByMonth(array $filters = []): array
    {
        $normalizedFilters = $this->normalizeFilters($filters);
        return $this->cohortRepo->getFinancialByMonth($normalizedFilters);
    }

    /**
     * Financial aggregation by bootcamp (filtered).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getFinancialByBootcamp(array $filters = []): array
    {
        $normalizedFilters = $this->normalizeFilters($filters);
        return $this->cohortRepo->getFinancialByBootcamp($normalizedFilters);
    }

    /**
     * EDIT-004: "sin desglose" amounts and cohorts for the filtered cohorts.
     *
     * @return array{target_amount: float, target_cohorts: int, actual_amount: float, actual_cohorts: int}
     */
    public function getRevenueBreakdownPending(array $filters = []): array
    {
        return $this->cohortRepo->getRevenueBreakdownPending($this->normalizeFilters($filters));
    }

    /**
     * Get a single cohort by ID with calculated milestone dates.
     */
    public function getCohortById(int $id): ?array
    {
        $row = $this->cohortRepo->findById($id);
        return $row ? $this->enrichWithMilestones($row) : null;
    }

    /**
     * Get allowed workflow transitions for a cohort.
     *
     * @return string[]
     */
    public function getAllowedStatusTransitions(array $cohort): array
    {
        $currentStatus = $this->effectiveTrainingStatus($cohort);
        return self::WORKFLOW_TRANSITIONS[$currentStatus] ?? [];
    }

    // ─── INCAF fields (EDIT-001 / DET-003) ───────────────

    /**
     * The one "is INCAF" rule for create, edit, detail, import and the form
     * script (cohort-incaf-fields.js): the project name starts with "INCAF",
     * ignoring case and leading spaces ("INCAF", "INCAF 3", "INCAF 3.1", "incaf").
     */
    public static function isIncafProject(?string $project): bool
    {
        return preg_match('/^\s*incaf/iu', (string) $project) === 1;
    }

    /** INCAF fields set to NULL when the project is not INCAF; kept otherwise. */
    public static function applyIncafRule(array $data, ?string $project): array
    {
        if (!self::isIncafProject($project)) {
            foreach (self::INCAF_FIELDS as $field) {
                $data[$field] = null;
            }
        }

        return $data;
    }

    // ─── Revenue breakdown (EDIT-004) ────────────────────

    /** "Sin desglose": a total > 0 whose B2B and B2C parts are both NULL (historical total). */
    public static function revenueBreakdownPending(array $row, string $total): bool
    {
        [$b2b, $b2c] = self::REVENUE_BREAKDOWN[$total];
        return self::isBlankAmount($row[$b2b] ?? null)
            && self::isBlankAmount($row[$b2c] ?? null)
            && (float) ($row[$total] ?? 0) > 0;
    }

    /**
     * The totals of a row. With a B2B or B2C value: total = B2B + B2C (a
     * missing part counts as 0). With neither, the stored total is kept
     * ("sin desglose", or 0).
     *
     * @return array<string, float> total field => amount
     */
    public static function revenueTotals(array $row): array
    {
        $totals = [];
        foreach (self::REVENUE_BREAKDOWN as $total => [$b2b, $b2c]) {
            $partB2b = $row[$b2b] ?? null;
            $partB2c = $row[$b2c] ?? null;
            $totals[$total] = self::isBlankAmount($partB2b) && self::isBlankAmount($partB2c)
                ? round(max(0.0, (float) ($row[$total] ?? 0)), 2)
                : round(max(0.0, (float) $partB2b) + max(0.0, (float) $partB2c), 2);
        }

        return $totals;
    }

    private static function isBlankAmount(mixed $value): bool
    {
        return $value === null || trim((string) $value) === '';
    }

    /**
     * Revenue on save. Totals sent by the caller are ignored. For each total
     * whose parts are being saved:
     *  - "sin desglose": both parts or neither (0 is valid); one alone is
     *    rejected, so the historical total is never silently reduced;
     *  - otherwise one part is enough (the other counts as 0) and clearing
     *    both leaves the total at 0.
     * The resulting totals go into $data so the audit sees them.
     *
     * @throws \InvalidArgumentException
     */
    private function applyRevenueRules(array $old, array $data): array
    {
        foreach (array_keys(self::REVENUE_BREAKDOWN) as $total) {
            unset($data[$total]);
        }
        foreach (self::REVENUE_BREAKDOWN_FIELDS as $field) {
            if (array_key_exists($field, $data) && self::isBlankAmount($data[$field])) {
                $data[$field] = null;
            }
        }

        foreach (self::REVENUE_BREAKDOWN as $total => [$b2b, $b2c]) {
            if (!array_key_exists($b2b, $data) && !array_key_exists($b2c, $data)) {
                continue;
            }

            $merged = array_merge($old, $data);
            $hasB2b = !self::isBlankAmount($merged[$b2b] ?? null);
            $hasB2c = !self::isBlankAmount($merged[$b2c] ?? null);

            if (self::revenueBreakdownPending($old, $total)) {
                if ($hasB2b !== $hasB2c) {
                    throw new \InvalidArgumentException(sprintf(
                        '%s no tiene desglose (total histórico $%s): completa %s y %s juntos; 0 es válido.',
                        self::REVENUE_LABELS[$total],
                        number_format((float) $old[$total], 2),
                        self::REVENUE_LABELS[$b2b],
                        self::REVENUE_LABELS[$b2c]
                    ));
                }
            } elseif (!$hasB2b && !$hasB2c) {
                $data[$total] = 0.0;
            }

            if ((float) ($merged[$b2b] ?? 0) + (float) ($merged[$b2c] ?? 0) > self::REVENUE_MAX) {
                throw new \InvalidArgumentException(sprintf(
                    '%s (B2B + B2C) no puede superar $%s.',
                    self::REVENUE_LABELS[$total],
                    number_format(self::REVENUE_MAX, 2)
                ));
            }

            $data[$total] = self::revenueTotals(array_merge($old, $data))[$total];
        }

        return $data;
    }

    // ─── Writes ──────────────────────────────────────────

    /**
     * Create a new cohort after validation.
     */
    public function createCohort(array $data): int
    {
        $data = self::applyIncafRule($this->normalizeCohortData($data), $data['related_project'] ?? null);
        $data['training_status'] = self::STATUS_NOT_STARTED;
        $this->assertRequiredFields($data);
        $this->validate($data);
        $data = $this->applyRevenueRules([], $data);
        return $this->cohortRepo->create($data);
    }

    /**
     * Update an existing cohort.
     */
    public function updateCohort(int $id, array $data): bool
    {
        $this->assertStatusIsNotManuallyEditable($data);
        $data = self::applyIncafRule($this->normalizeCohortData($data), $data['related_project'] ?? null);
        $this->validate($data);
        $data = $this->applyRevenueRules($this->getCohortById($id) ?? [], $data);
        return $this->cohortRepo->update($id, $data);
    }

    /**
     * Update only specific fields of a cohort (partial update).
     * Used when non-admin users edit only their permitted fields.
     * Skips full validation since only specific fields are being updated.
     */
    public function updateCohortPartial(int $id, array $data): bool
    {
        $this->assertStatusIsNotManuallyEditable($data);

        $old = $this->getCohortById($id);

        // Validate only the fields that are being updated
        $data = $this->normalizeCohortData($data);
        $this->validatePartial($data);
        $data = $this->applyRevenueRules($old ?? [], $data);

        // DATA-002: an edit that sends a required field (the admin form) must
        // leave the cohort complete. Limited roles never send them. Cancelled
        // cohorts are exempt, except the name (NOT NULL in the table).
        if ($old !== null && array_intersect_key($data, self::REQUIRED_FIELDS) !== []) {
            $fields = $this->effectiveTrainingStatus($old) === CohortStatus::CANCELLED
                ? array_intersect_key(self::REQUIRED_FIELDS, ['name' => true])
                : self::REQUIRED_FIELDS;
            $this->assertRequiredFields(array_merge($old, $data), $fields);
        }

        // EDIT-001: the resulting project decides. Not INCAF: the three fields
        // go to NULL (whoever saves); values that existed are logged with
        // their column names so they can be restored.
        $project = array_key_exists('related_project', $data) ? $data['related_project'] : ($old['related_project'] ?? null);
        $clearedIncaf = [];
        if (!self::isIncafProject($project)) {
            foreach (self::INCAF_FIELDS as $field) {
                if (($old[$field] ?? null) !== null) {
                    $clearedIncaf[$field] = $old[$field];
                }
            }
            if ($clearedIncaf !== [] || array_intersect_key($data, array_flip(self::INCAF_FIELDS)) !== []) {
                $data = self::applyIncafRule($data, $project);
            }
        }

        if ($clearedIncaf === []) {
            $updated = $this->cohortRepo->updatePartial($id, $data);
            if ($updated && $old !== null) {
                $this->auditPartialChanges($old, $data);
            }
            return $updated;
        }

        // Clearing INCAF data: the update and its audit entry commit together.
        $db = Database::getInstance();
        $db->beginTransaction();
        try {
            $updated = $this->cohortRepo->updatePartial($id, $data);
            if ($updated) {
                $this->auditPartialChanges($old, $data);
                $this->auditRepo->log([
                    'user_id'     => Auth::id(),
                    'action'      => 'clear_incaf_fields',
                    'entity_type' => 'cohort',
                    'entity_id'   => $id,
                    'old_values'  => $clearedIncaf + ['related_project' => $old['related_project'] ?? null],
                    'new_values'  => array_fill_keys(array_keys($clearedIncaf), null) + ['related_project' => $project],
                ]);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        return $updated;
    }

    /**
     * Delete a cohort (physical delete).
     *
     * COH-009: the caller must send the cohort_code typed by the user; on
     * mismatch nothing is deleted. The DELETE and its audit_log entry (with
     * the full previous row) commit together, so no deletion goes unlogged.
     */
    public function deleteCohort(int $id, string $confirmCode): bool
    {
        $previous = $this->cohortRepo->findById($id);
        if (!$previous) {
            return false;
        }
        $cohort = $this->enrichWithMilestones($previous);

        // DATA-001: only the derived status counts (In progress / Completed are protected).
        if (!in_array($this->effectiveTrainingStatus($cohort), CohortStatus::DELETABLE, true)) {
            throw new \InvalidArgumentException('No se pueden eliminar cohortes en estado En progreso o Completado.');
        }

        $cohortCode = trim((string) ($previous['cohort_code'] ?? ''));
        if ($cohortCode === '' || !hash_equals($cohortCode, trim($confirmCode))) {
            throw new \InvalidArgumentException('El código escrito no coincide con el de la cohorte. No se eliminó.');
        }

        $db = Database::getInstance();
        $db->beginTransaction();
        try {
            if (!$this->cohortRepo->delete($id)) {
                $db->rollBack();
                return false;
            }

            $this->auditRepo->log([
                'user_id'     => Auth::id(),
                'action'      => 'delete_cohort',
                'entity_type' => 'cohort',
                'entity_id'   => $id,
                'old_values'  => $previous,
                'new_values'  => ['cohort_code' => $cohortCode, 'deleted' => true],
            ]);

            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        return true;
    }

    /**
     * Manual status action: cancel (reason required) or reactivate a
     * cancelled cohort. Returns the cohort's status after the action.
     */
    public function transitionCohortStatus(int $id, string $action, ?string $reason = null): string
    {
        $cohort = $this->getCohortById($id);
        if (!$cohort) {
            throw new \InvalidArgumentException('Cohorte no encontrada.');
        }

        $action = $action === self::ACTION_REACTIVATE ? $action : $this->normalizeTrainingStatus($action);
        $currentStatus = $this->effectiveTrainingStatus($cohort);
        $reason = trim((string) ($reason ?? ''));

        if (!in_array($action, [self::STATUS_CANCELLED, self::ACTION_REACTIVATE], true)) {
            throw new \InvalidArgumentException('El estado se calcula por las fechas de inicio y fin; ajústalas en Editar. Solo se puede cancelar o reactivar una cohorte.');
        }

        if (!in_array($action, $this->getAllowedStatusTransitions($cohort), true)) {
            throw new \InvalidArgumentException('La acción solicitada no está permitida para esta cohorte en estado ' . CohortStatus::label($currentStatus) . '.');
        }

        if ($action === self::STATUS_CANCELLED && $reason === '') {
            throw new \InvalidArgumentException('Debes ingresar un motivo para cancelar la cohorte.');
        }

        if ($action === self::ACTION_REACTIVATE) {
            $this->assertPlanningDataReadyForPlanned($cohort);
        }

        // Reactivation stores any non-cancelled value; the repository then
        // derives the stored status from the dates.
        $stored = $action === self::STATUS_CANCELLED ? self::STATUS_CANCELLED : self::STATUS_NOT_STARTED;
        if (!$this->cohortRepo->updatePartial($id, ['training_status' => $stored])) {
            throw new \InvalidArgumentException('No se pudo actualizar el estado de la cohorte.');
        }

        $after = $this->cohortRepo->findById($id) ?? [];
        $newStatus = CohortStatus::forRow($after);

        $this->auditRepo->log([
            'user_id'     => Auth::id(),
            'action'      => 'transition_cohort_status',
            'entity_type' => 'cohort',
            'entity_id'   => $id,
            'old_values'  => [
                'effective_status' => $currentStatus,
                'stored_status' => (string) ($cohort['training_status'] ?? ''),
            ],
            'new_values'  => [
                'action' => $action,
                'effective_status' => $newStatus,
                'training_status' => (string) ($after['training_status'] ?? ''),
                'reason' => $reason !== '' ? $reason : null,
            ],
        ]);

        return $newStatus;
    }

    /** Status shown everywhere: the single rule in CohortStatus. */
    public function effectiveTrainingStatus(array $cohort): string
    {
        return CohortStatus::forRow($cohort);
    }

    public function normalizeTrainingStatus(string $status): string
    {
        return match ($status) {
            'upcoming', 'planificado' => self::STATUS_NOT_STARTED,
            'in_progress', 'en progreso', 'en ejecucion', 'en ejecución' => self::STATUS_IN_PROGRESS,
            'completed', 'completado' => self::STATUS_COMPLETED,
            'cancelled', 'cancelado' => self::STATUS_CANCELLED,
            default => $status,
        };
    }

    // ─── Calculated fields ───────────────────────────────

    /**
     * Calculate the 50 % and 75 % milestone training dates.
     *
     * The calculation is based on the total calendar days
     * between start_date and end_date:
     *   • 50 % = start_date + 50 % of total days
     *   • 75 % = start_date + 75 % of total days
     *
     * @return array{training_date_50: string|null, training_date_75: string|null}
     */
    public function calculateTrainingMilestones(?string $startDate, ?string $endDate): array
    {
        if (empty($startDate) || empty($endDate)) {
            return ['training_date_50' => null, 'training_date_75' => null];
        }

        try {
            $start = new DateTime($startDate);
            $end   = new DateTime($endDate);
            $totalDays = (int) $start->diff($end)->days;

            if ($totalDays <= 0) {
                return ['training_date_50' => null, 'training_date_75' => null];
            }

            $days50 = (int) round($totalDays * 0.50);
            $days75 = (int) round($totalDays * 0.75);

            $date50 = (clone $start)->modify("+{$days50} days")->format('Y-m-d');
            $date75 = (clone $start)->modify("+{$days75} days")->format('Y-m-d');

            return [
                'training_date_50' => $date50,
                'training_date_75' => $date75,
            ];
        } catch (\Exception) {
            return ['training_date_50' => null, 'training_date_75' => null];
        }
    }

    /**
     * DET-006: query string for the links to the detail (and its edit form) from
     * a view, e.g. "?from=plan-maestro&back[search]=Data". The filters travel
     * inside "back" because the edit form has fields with the same names.
     */
    public static function originQuery(string $from, array $filters = []): string
    {
        $back = self::originFilters($from, $filters);

        return '?' . http_build_query(['from' => $from] + ($back === [] ? [] : ['back' => $back]));
    }

    /**
     * DET-006: way back read from the request. A missing or unknown origin, or a
     * view that is hidden or the user cannot open, falls back to Cohortes without filters.
     *
     * @param array $query $_GET
     * @return array{label: string, url: string, query: string} query: suffix that keeps the origin ('' if none)
     */
    public static function origin(array $query): array
    {
        $from = $query['from'] ?? null;
        if (!is_string($from) || !isset(self::ORIGINS[$from]) || !empty(self::ORIGINS[$from]['hidden']) || !Auth::canAccess(self::ORIGINS[$from]['section'])) {
            return ['label' => self::ORIGINS['cohortes']['label'], 'url' => self::ORIGINS['cohortes']['path'], 'query' => ''];
        }

        $back = self::originFilters($from, $query['back'] ?? null);

        return [
            'label' => self::ORIGINS[$from]['label'],
            'url'   => self::ORIGINS[$from]['path'] . ($back === [] ? '' : '?' . http_build_query($back)),
            'query' => self::originQuery($from, $back),
        ];
    }

    // ─── Private helpers ─────────────────────────────────

    /** DET-006: known, non-empty text filters of an origin; anything else is dropped. */
    private static function originFilters(string $from, mixed $filters): array
    {
        $known = [];
        foreach (self::ORIGINS[$from]['filters'] as $key) {
            $value = is_array($filters) ? ($filters[$key] ?? null) : null;
            if (is_string($value) && trim($value) !== '' && strlen($value) <= 255) {
                $known[$key] = $value;
            }
        }

        return $known;
    }

    /**
     * Enrich a cohort row with calculated milestone dates.
     */
    private function enrichWithMilestones(array $row): array
    {
        $milestones = $this->calculateTrainingMilestones(
            $row['start_date'] ?? null,
            $row['end_date'] ?? null,
        );

        $row = array_merge($row, $milestones);
        // Same value baseSelect() computes in SQL; derived here when absent.
        $row['effective_status'] ??= CohortStatus::forRow($row);
        // EDIT-003: screens show the deadline of the current start date, never a stale stored value.
        $row['admission_deadline_date'] = CohortStatus::admissionDeadline($row['start_date'] ?? null);

        return $row;
    }

    private function normalizeCohortData(array $data): array
    {
        if (array_key_exists('training_status', $data) && !empty($data['training_status'])) {
            $data['training_status'] = $this->normalizeTrainingStatus((string) $data['training_status']);
        }

        return $data;
    }

    /**
     * Validate cohort data before create / update.
     *
     * @throws \InvalidArgumentException
     */
    private function validate(array $data): void
    {
        if (empty($data['cohort_code'])) {
            throw new \InvalidArgumentException('El código de cohorte es obligatorio.');
        }

        if (empty($data['name'])) {
            throw new \InvalidArgumentException('El nombre de la cohorte es obligatorio.');
        }

        if (!empty($data['start_date']) && !empty($data['end_date'])) {
            if ($data['start_date'] > $data['end_date']) {
                throw new \InvalidArgumentException('La fecha de inicio debe ser anterior a la fecha de fin.');
            }
        }

        if (!empty($data['training_status'])) {
            $data['training_status'] = $this->normalizeTrainingStatus((string) $data['training_status']);
        }

        $validStatuses = array_keys(self::STATUS_LABELS);
        if (!empty($data['training_status']) && !in_array($data['training_status'], $validStatuses, true)) {
            throw new \InvalidArgumentException('Estado de entrenamiento no válido.');
        }

        $this->validatePartial($data);
    }

    /**
     * Validate partial cohort data (for role-limited updates).
     * Only validates the fields that are present in the data array.
     *
     * @throws \InvalidArgumentException
     */
    private function validatePartial(array $data): void
    {
        // Validate numeric admission fields if present
        $numericFields = [
            'total_admission_target',
            'b2b_admission_target',
            'b2c_admission_target',
            'b2b_admissions',
            'b2c_admissions',
            'correlative_number',
        ];

        foreach ($numericFields as $field) {
            if (array_key_exists($field, $data)) {
                if (!$this->isNonNegativeInteger($data[$field])) {
                    throw new \InvalidArgumentException("El campo {$field} debe ser un número positivo.");
                }
            }
        }

        // INCAF fields are optional: NULL means "no data", otherwise a non-negative integer
        foreach (['incaf_enrolled', 'incaf_b2b', 'incaf_b2c'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null) {
                if (!$this->isNonNegativeInteger($data[$field])) {
                    throw new \InvalidArgumentException("El campo {$field} debe ser un número positivo.");
                }
            }
        }

        // EDIT-004: revenue parts are optional (NULL = no data); otherwise a
        // non-negative amount with up to 2 decimals. Totals are not validated:
        // they are never taken from input.
        foreach (self::REVENUE_BREAKDOWN_FIELDS as $field) {
            if (!array_key_exists($field, $data) || self::isBlankAmount($data[$field])) {
                continue;
            }
            $label = self::REVENUE_LABELS[$field];
            if (!$this->isNonNegativeDecimal($data[$field])) {
                throw new \InvalidArgumentException("{$label} debe ser un monto positivo con hasta 2 decimales.");
            }
            if ((float) $data[$field] > self::REVENUE_MAX) {
                throw new \InvalidArgumentException("{$label} no puede superar $" . number_format(self::REVENUE_MAX, 2) . '.');
            }
        }

        // Validate date fields if present
        $dateFields = ['start_date', 'end_date'];
        foreach ($dateFields as $field) {
            if (!empty($data[$field])) {
                $date = DateTime::createFromFormat('Y-m-d', $data[$field]);
                if (!$date) {
                    throw new \InvalidArgumentException("El campo {$field} debe ser una fecha válida (YYYY-MM-DD).");
                }
            }
        }

        // Validate training status if present
        if (array_key_exists('training_status', $data) && !empty($data['training_status'])) {
            $status = $this->normalizeTrainingStatus((string) $data['training_status']);
            $validStatuses = array_keys(self::STATUS_LABELS);
            if (!in_array($status, $validStatuses, true)) {
                throw new \InvalidArgumentException('Estado de entrenamiento no válido.');
            }
        }
    }

    /**
     * Normalize and whitelist filter values accepted by repository queries.
     */
    private function normalizeFilters(array $filters): array
    {
        $normalized = [
            'search'          => null,
            'bootcamp_type'   => null,
            'related_project' => null,
            'start_date'      => null,
            'end_date'        => null,
            'business_model'  => null,
            'cohort_status'   => null,
            'month'           => null,
            'year'            => null,
            'target_min'      => null,
            'target_max'      => null,
            'closed_year'     => null,
            'upcoming_days'   => null,
        ];

        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            if ($search !== '') {
                $search = (string) preg_replace('/\s+/u', ' ', $search);
                $normalized['search'] = function_exists('mb_substr') ? mb_substr($search, 0, 80) : substr($search, 0, 80);
            }
        }

        if (!empty($filters['bootcamp_type'])) {
            $normalized['bootcamp_type'] = trim((string) $filters['bootcamp_type']);
        }

        if (!empty($filters['related_project'])) {
            $normalized['related_project'] = trim((string) $filters['related_project']);
        }

        if (!empty($filters['month'])) {
            $month = (string) $filters['month'];
            if (preg_match('/^\d{4}-\d{2}$/', $month) === 1) {
                $normalized['month'] = $month;
            }
        }

        if (!empty($filters['year'])) {
            $year = (string) $filters['year'];
            if (preg_match('/^\d{4}$/', $year) === 1) {
                $normalized['year'] = $year;
            }
        }

        if (isset($filters['target_min']) && $filters['target_min'] !== '' && $filters['target_min'] !== null) {
            $normalized['target_min'] = max(0.0, (float) $filters['target_min']);
        }

        if (isset($filters['target_max']) && $filters['target_max'] !== '' && $filters['target_max'] !== null) {
            $normalized['target_max'] = max(0.0, (float) $filters['target_max']);
        }

        // Validate date format (YYYY-MM-DD) before passing to repository
        if (!empty($filters['start_date'])) {
            $date = DateTime::createFromFormat('Y-m-d', (string) $filters['start_date']);
            if ($date && $date->format('Y-m-d') === (string) $filters['start_date']) {
                $normalized['start_date'] = (string) $filters['start_date'];
            }
        }

        if (!empty($filters['end_date'])) {
            $date = DateTime::createFromFormat('Y-m-d', (string) $filters['end_date']);
            if ($date && $date->format('Y-m-d') === (string) $filters['end_date']) {
                $normalized['end_date'] = (string) $filters['end_date'];
            }
        }

        // Cross-validate: if both dates are valid but start > end, swap them
        if ($normalized['start_date'] && $normalized['end_date'] && $normalized['start_date'] > $normalized['end_date']) {
            $temp = $normalized['start_date'];
            $normalized['start_date'] = $normalized['end_date'];
            $normalized['end_date'] = $temp;
        }

        $validBusinessModels = ['b2b', 'b2c'];
        if (!empty($filters['business_model']) && in_array($filters['business_model'], $validBusinessModels, true)) {
            $normalized['business_model'] = $filters['business_model'];
        }

        // DATA-001: the filter matches the derived status (CohortStatus keys).
        if (!empty($filters['cohort_status']) && CohortStatus::isValid((string) $filters['cohort_status'])) {
            $normalized['cohort_status'] = (string) $filters['cohort_status'];
        }

        // DASH-004 / DASH-012: Dashboard link filters, independent of the date range.
        if (!empty($filters['closed_year']) && CohortRepository::isValidClosedYear((string) $filters['closed_year'])) {
            $normalized['closed_year'] = (string) $filters['closed_year'];
        }
        if (!empty($filters['upcoming_days']) && CohortRepository::isValidUpcomingDays((string) $filters['upcoming_days'])) {
            $normalized['upcoming_days'] = (string) (int) $filters['upcoming_days'];
        }

        return $normalized;
    }

    private function assertStatusIsNotManuallyEditable(array $data): void
    {
        if (array_key_exists('training_status', $data)) {
            throw new \InvalidArgumentException('El estado de la cohorte no se puede editar libremente. Usa una acción controlada del workflow.');
        }
    }

    /**
     * Labels of the required fields that are empty in $row, keyed by field
     * (DATA-002). Shared with CohortImportService.
     *
     * @param array<string, string>|null $fields field => label, default REQUIRED_FIELDS
     * @return array<string, string>
     */
    public static function missingRequiredFields(array $row, ?array $fields = null): array
    {
        $missing = [];
        foreach ($fields ?? self::REQUIRED_FIELDS as $field => $label) {
            if (trim((string) ($row[$field] ?? '')) === '') {
                $missing[$field] = $label;
            }
        }

        return $missing;
    }

    /**
     * @param array<string, string>|null $fields field => label, default REQUIRED_FIELDS
     * @throws \InvalidArgumentException listing only the missing fields
     */
    private function assertRequiredFields(array $row, ?array $fields = null): void
    {
        $missing = self::missingRequiredFields($row, $fields);
        if ($missing !== []) {
            throw new \InvalidArgumentException('Faltan campos obligatorios: ' . implode(', ', $missing) . '.');
        }
    }

    private function assertPlanningDataReadyForPlanned(array $cohort): void
    {
        // DATA-002: everything required to create the cohort, plus planning data.
        $missing = self::missingRequiredFields($cohort, self::REQUIRED_FIELDS + [
            'assigned_coach' => 'coach asignado',
            'assigned_class_schedule' => 'horario asignado',
        ]);

        if ($missing !== []) {
            throw new \InvalidArgumentException('Antes de reactivar la cohorte debes completar: ' . implode(', ', $missing) . '.');
        }
    }

    private function isNonNegativeInteger(mixed $value): bool
    {
        $value = trim((string) $value);
        return $value !== '' && preg_match('/^\d+$/', $value) === 1;
    }

    private function isNonNegativeDecimal(mixed $value): bool
    {
        $value = trim((string) $value);
        return $value !== '' && preg_match('/^\d+(\.\d{1,2})?$/', $value) === 1;
    }

    private static function auditAmount(mixed $value): ?string
    {
        return self::isBlankAmount($value) ? null : number_format((float) $value, 2, '.', '');
    }

    private function auditPartialChanges(array $old, array $new): void
    {
        $fields = self::REVENUE_LABELS + [
            'b2b_admissions' => 'Inscritos B2B',
            'b2c_admissions' => 'Inscritos B2C',
            'b2b_admission_target' => 'Meta B2B',
            'b2c_admission_target' => 'Meta B2C',
            'total_admission_target' => 'Meta a inscribir',
            'incaf_enrolled' => 'INCAF Inscritos',
            'incaf_b2b' => 'INCAF B2B',
            'incaf_b2c' => 'INCAF B2C',
        ];

        $oldValues = [];
        $newValues = [];
        foreach ($fields as $key => $label) {
            if (!array_key_exists($key, $new)) {
                continue;
            }
            $before = $old[$key] ?? null;
            $after = $new[$key];
            // EDIT-004: amounts compared at 2 decimals ("1000.00" = "1000"); NULL stays NULL.
            if (isset(self::REVENUE_LABELS[$key])) {
                $before = self::auditAmount($before);
                $after = self::auditAmount($after);
                $changed = $before !== $after;
            } else {
                $changed = (string) ($before ?? '') !== (string) $after;
            }
            if ($changed) {
                $oldValues[$label] = $before;
                $newValues[$label] = $after;
            }
        }

        if ($oldValues === []) {
            return;
        }

        $this->auditRepo->log([
            'user_id'     => Auth::id(),
            'action'      => 'update_cohort_partial',
            'entity_type' => 'cohort',
            'entity_id'   => (int) ($old['id'] ?? 0),
            'old_values'  => $oldValues,
            'new_values'  => $newValues,
        ]);
    }
}
