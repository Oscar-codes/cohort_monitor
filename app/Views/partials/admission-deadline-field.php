<?php
/**
 * EDIT-003: admission deadline, read-only (no name: never posted). The value
 * comes from CohortStatus::admissionDeadline(); cohort-admission-deadline.js
 * previews it while the start date changes. The server recalculates on save.
 *
 * @var string|null $admissionDeadline Y-m-d or null (no start date)
 */
$admissionDeadlineLabel = !empty($admissionDeadline) ? date('d/m/Y', strtotime((string) $admissionDeadline)) : 'Sin fecha de inicio';
$admissionDeadlineDays = \App\Services\CohortStatus::ADMISSION_DEADLINE_BUSINESS_DAYS;
?>
<label for="admission_deadline_date" class="form-label">Límite Admisión</label>
<input type="text" class="form-control bg-light text-muted" id="admission_deadline_date"
       value="<?= htmlspecialchars($admissionDeadlineLabel) ?>" readonly tabindex="-1"
       aria-describedby="admission_deadline_help" data-admission-deadline>
<div id="admission_deadline_help" class="form-text">Se calcula: <?= $admissionDeadlineDays ?> días hábiles antes del inicio (no considera feriados).</div>
