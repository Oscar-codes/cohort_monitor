<!-- Top Header Bar -->
<?php use App\Core\Auth; ?>
<?php
    $roleLabels = [
        'admin'           => 'Admin',
        'admissions_b2b'  => 'Admisiones B2B',
        'admissions_b2c'  => 'Admisiones B2C',
        'finance'         => 'Finanzas',
        'marketing'       => 'Marketing',
    ];
    $role = Auth::role();
    $label = $roleLabels[$role] ?? ucfirst($role ?? 'Usuario');
    $headerSearch = (string) ($_GET['search'] ?? '');
?>
<header class="header bg-white border-bottom sticky-top">
    <div class="header-content">
        <div class="header-left">
            <button type="button" class="btn btn-link text-dark d-lg-none me-2 p-0"
                    data-bs-toggle="offcanvas" data-bs-target="#sidebar"
                    aria-controls="sidebar" aria-label="Abrir menú">
                <i class="bi bi-list fs-4"></i>
            </button>

            <div class="header-title">
                <h1 class="h5 mb-0 fw-semibold"><?= htmlspecialchars($pageTitle ?? 'Dashboard') ?></h1>
                <?php if (isset($breadcrumb) && is_array($breadcrumb)): ?>
                <nav aria-label="breadcrumb" class="d-none d-sm-block">
                    <ol class="breadcrumb breadcrumb-sm mb-0">
                        <li class="breadcrumb-item"><a href="/" class="text-decoration-none">Inicio</a></li>
                        <?php foreach ($breadcrumb as $item): ?>
                            <?php if (isset($item['active']) && $item['active']): ?>
                                <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($item['label']) ?></li>
                            <?php else: ?>
                                <li class="breadcrumb-item"><a href="<?= htmlspecialchars($item['url'] ?? '#') ?>" class="text-decoration-none"><?= htmlspecialchars($item['label']) ?></a></li>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </ol>
                </nav>
                <?php endif; ?>
            </div>
        </div>

        <?php if (Auth::canAccess('cohorts')): ?>
        <form action="/cohorts" method="GET" class="header-search d-none d-xl-flex" role="search">
            <input type="search" name="search" value="<?= htmlspecialchars($headerSearch) ?>"
                   placeholder="Buscar cohorte, coach, proyecto..." aria-label="Buscar cohortes">
            <button type="submit" class="btn btn-sm btn-primary header-search__btn">
                <i class="bi bi-search me-1" aria-hidden="true"></i>Buscar
            </button>
        </form>
        <?php endif; ?>

        <div class="header-right">
            <?php if (Auth::canAccess('alerts')): ?>
            <a href="/alerts" class="header-icon-btn" aria-label="Ver alertas" data-bs-toggle="tooltip" title="Alertas">
                <i class="bi bi-bell"></i>
            </a>
            <?php endif; ?>

            <?php if (Auth::canAccess('cohorts')): ?>
            <button type="button" class="header-icon-btn d-xl-none" data-bs-toggle="collapse" data-bs-target="#headerMobileSearch" aria-controls="headerMobileSearch" aria-expanded="false" aria-label="Abrir búsqueda">
                <i class="bi bi-search" aria-hidden="true"></i>
            </button>
            <?php endif; ?>

            <div class="dropdown">
                <button class="btn btn-light btn-user dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                    <div class="user-avatar">
                        <i class="bi bi-person-fill"></i>
                    </div>
                    <span class="user-meta">
                        <span class="user-name"><?= e(Auth::user()['full_name'] ?? 'Usuario') ?></span>
                        <span class="user-role" data-user-role><?= e($label) ?></span>
                    </span>
                </button>
                <ul class="dropdown-menu dropdown-menu-end shadow-sm border-0">
                    <li class="dropdown-header">
                        <div class="fw-semibold"><?= e(Auth::user()['full_name'] ?? 'Usuario') ?></div>
                        <small class="text-muted"><?= e(Auth::user()['email'] ?? '') ?></small>
                    </li>
                    <li><hr class="dropdown-divider"></li>
                    <li>
                        <a class="dropdown-item d-flex align-items-center" href="/account">
                            <i class="bi bi-person-circle me-2"></i>
                            Mi cuenta
                        </a>
                    </li>
                    <?php /* GLB-001: Reportes oculto; se retomará después.
                    if (Auth::canAccess('reports')): ?>
                    <li>
                        <a class="dropdown-item d-flex align-items-center" href="/reports">
                            <i class="bi bi-bar-chart me-2"></i>
                            Reportes
                        </a>
                    </li>
                    <?php endif; */ ?>
                    <li><hr class="dropdown-divider"></li>
                    <li>
<form method="POST" action="/logout" class="m-0">
                            <?= csrf_field() ?>
                            <button type="submit" class="dropdown-item d-flex align-items-center text-danger border-0 bg-transparent w-100 text-start">
                                <i class="bi bi-box-arrow-right me-2"></i>
                                Cerrar sesión
                            </button>
                        </form>
                    </li>
                </ul>
            </div>
        </div>
    </div>

    <?php if (Auth::canAccess('cohorts')): ?>
    <div class="collapse header-mobile-search d-xl-none" id="headerMobileSearch">
        <form action="/cohorts" method="GET" class="header-search header-search--mobile" role="search">
            <input type="search" name="search" value="<?= htmlspecialchars($headerSearch) ?>"
                   placeholder="Buscar cohorte, coach, proyecto..." aria-label="Buscar cohortes">
            <button type="submit" class="btn btn-sm btn-primary header-search__btn">
                <i class="bi bi-search me-1" aria-hidden="true"></i>Buscar
            </button>
        </form>
    </div>
    <?php endif; ?>
</header>
