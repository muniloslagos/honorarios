<?php
declare(strict_types=1);

require_once __DIR__ . '/src/auth.php';
require_once __DIR__ . '/src/honorario_data.php';

$user = requireRole(ROLE_HONORARIO);
$name = htmlspecialchars((string) ($user['name'] ?? 'Usuario'), ENT_QUOTES, 'UTF-8');
$run = htmlspecialchars((string) ($user['run'] ?? '-'), ENT_QUOTES, 'UTF-8');

$loggedAtRaw = (string) ($user['logged_at'] ?? '');
$loggedAtLabel = $loggedAtRaw !== '' ? date('d-m-Y H:i', strtotime($loggedAtRaw) ?: time()) : '-';

$monthNames = [
    1 => 'enero',
    2 => 'febrero',
    3 => 'marzo',
    4 => 'abril',
    5 => 'mayo',
    6 => 'junio',
    7 => 'julio',
    8 => 'agosto',
    9 => 'septiembre',
    10 => 'octubre',
    11 => 'noviembre',
    12 => 'diciembre',
];

$monthNumber = (int) date('n');
$currentMonthLabel = ucfirst($monthNames[$monthNumber] ?? 'mes') . ' ' . date('Y');

$dbUser = ensureHonorarioDbUser($user);
$pdo = db();
$uid = (int) $dbUser['id'];
$today = date('Y-m-d');
$agreements = $pdo->prepare('SELECT agreement_number AS code, start_date, end_date, pdf_path FROM agreements
    WHERE honorario_user_id=? AND start_date<=? AND end_date>=? ORDER BY end_date, id');
$agreements->execute([$uid, $today, $today]);
$activeConvenios = $agreements->fetchAll();

$monthly = $pdo->prepare("SELECT id, status, EXISTS(SELECT 1 FROM signature_requests s WHERE s.report_id=r.id AND s.status='PENDIENTE') AS pending_signature
    FROM monthly_reports r WHERE honorario_user_id=? AND report_year=? AND report_month=? ORDER BY id DESC");
$monthly->execute([$uid, (int) date('Y'), $monthNumber]);
$monthReports = $monthly->fetchAll();
$currentReport = $monthReports[0] ?? null;
$informeStatus = $currentReport['status'] ?? 'NO_INICIADO';
if ($informeStatus === 'BORRADOR' && !empty($currentReport['pending_signature'])) $informeStatus = 'FIRMA_FUNCIONARIO';

$observation = $pdo->prepare("SELECT COALESCE(NULLIF(TRIM(finance_observation),''),NULLIF(TRIM(director_rejection_observation),''),NULLIF(TRIM(observations),'')) AS message,
    CASE WHEN NULLIF(TRIM(finance_observation),'') IS NOT NULL THEN 'Finanzas' WHEN NULLIF(TRIM(director_rejection_observation),'') IS NOT NULL THEN 'Dirección' ELSE 'Informe mensual' END AS author,
    COALESCE(finance_rejected_at,director_rejected_at) AS observed_at
    FROM monthly_reports WHERE honorario_user_id=? AND status='RECHAZADO'
    AND COALESCE(NULLIF(TRIM(finance_observation),''),NULLIF(TRIM(director_rejection_observation),''),NULLIF(TRIM(observations),'')) IS NOT NULL
    ORDER BY COALESCE(finance_rejected_at,director_rejected_at) DESC,id DESC LIMIT 1");
$observation->execute([$uid]);
$lastObservation = $observation->fetch();

function formatDateEs(string $date): string
{
    $timestamp = strtotime($date);
    if ($timestamp === false) {
        return $date;
    }

    return date('d-m-Y', $timestamp);
}

function statusLabel(string $status): string
{
    switch ($status) {
        case 'NO_INICIADO':
            return 'Sin informe para este mes';
        case 'FIRMA_FUNCIONARIO':
            return 'Pendiente de firma del funcionario';
        case 'SGD_PENDIENTE':
            return 'Envío a SGD pendiente';
        case 'ENVIADO_SGD':
            return 'Enviado a SGD';
        case 'APROBADO_PAGO':
            return 'Aprobado para pago';
        case 'BORRADOR':
            return 'Borrador';
        case 'ENVIADO':
            return 'Enviado';
        case 'OBSERVADO':
            return 'Observado';
        case 'APROBADO':
            return 'Aprobado';
        case 'RECHAZADO':
            return 'Rechazado';
        default:
            return 'Sin estado';
    }
}

function statusClass(string $status): string
{
    switch ($status) {
        case 'BORRADOR':
        case 'ENVIADO':
            return 'info';
        case 'OBSERVADO':
            return 'warn';
        case 'APROBADO':
            return 'ok';
        case 'RECHAZADO':
            return 'danger';
        default:
            return 'neutral';
    }
}

function resolveMainAction(string $status): array
{
    switch ($status) {
        case 'NO_INICIADO':
            return ['Crear informe de este mes', 'informe_mensual.php'];
        case 'BORRADOR':
            return ['Continuar borrador', 'informe_mensual.php'];
        case 'ENVIADO':
            return ['Ver envio realizado', 'informe_mensual.php'];
        case 'OBSERVADO':
            return ['Corregir informe observado', 'informe_mensual.php'];
        case 'APROBADO':
            return ['Revisar historial del mes', 'informe_mensual.php'];
        case 'RECHAZADO':
            return ['Ver informe devuelto', 'informe_mensual.php'];
        default:
            return ['Ir a informes', 'informe_mensual.php'];
    }
}

$activeCount = count($activeConvenios);
[$mainActionLabel, $mainActionLink] = resolveMainAction($informeStatus);
if ($informeStatus === 'BORRADOR') $mainActionLink .= '?report_id=' . (int) $currentReport['id'] . '&step=2#reportWizard';
$observationExcerpt = htmlspecialchars((string) ($lastObservation['message'] ?? ''), ENT_QUOTES, 'UTF-8');
$observationBy = htmlspecialchars((string) ($lastObservation['author'] ?? ''), ENT_QUOTES, 'UTF-8');
$observationDate = !empty($lastObservation['observed_at']) ? formatDateEs((string) $lastObservation['observed_at']) : '';
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Dashboard Honorario</title>
    <style>
        :root {
            --bg-top: #e9f3f4;
            --bg-bottom: #f6f9fd;
            --surface: #ffffff;
            --surface-soft: #f6f9fd;
            --text-main: #13324a;
            --text-muted: #5b7287;
            --line: #deebf5;
            --brand: #0f7a8a;
            --brand-dark: #0c5965;
            --ok: #1e8f57;
            --warn: #b86b00;
            --danger: #b42318;
        }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            font-family: "Segoe UI", Tahoma, sans-serif;
            color: var(--text-main);
            background: linear-gradient(180deg, var(--bg-top), var(--bg-bottom) 45%);
        }

        .layout { display: flex; min-height: 100vh; align-items: flex-start; }

        .sidebar {
            width: 280px;
            padding: 26px 20px;
            background: rgba(255, 255, 255, 0.76);
            border-right: 1px solid var(--line);
            backdrop-filter: blur(4px);
            position: sticky;
            top: 0;
            height: 100vh;
            overflow-y: auto;
        }

        .brand { margin: 0 0 18px; font-size: 1.1rem; }
        .subtitle { margin: 0 0 22px; color: var(--text-muted); font-size: 0.92rem; }

        .menu { display: grid; gap: 8px; }

        .menu-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            border: 1px solid var(--line);
            border-radius: 12px;
            padding: 11px 12px;
            color: var(--text-main);
            text-decoration: none;
            background: #fff;
            font-weight: 600;
            font-size: 0.95rem;
        }

        .menu-item.active {
            background: linear-gradient(120deg, #ecf8fa, #f8fbff);
            border-color: #cae6ee;
            color: var(--brand-dark);
        }

        .menu-tag {
            font-size: 0.75rem;
            color: var(--text-muted);
            border: 1px solid var(--line);
            border-radius: 999px;
            padding: 2px 7px;
        }

        .content { flex: 1; min-width: 0; padding: 22px; }

        .topbar {
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 16px;
            padding: 16px 18px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 14px;
            flex-wrap: wrap;
            margin-bottom: 16px;
        }

        .topbar h1 { margin: 0; font-size: clamp(1.2rem, 2.1vw, 1.5rem); }
        .topbar p { margin: 3px 0 0; color: var(--text-muted); font-size: 0.93rem; }

        .btn {
            border: 0;
            border-radius: 10px;
            padding: 10px 14px;
            text-decoration: none;
            font-weight: 700;
            font-size: 0.9rem;
            cursor: pointer;
            display: inline-block;
        }

        .btn-ghost {
            background: #eef5fb;
            border: 1px solid #d5e5f4;
            color: #26537f;
        }

        .btn-primary {
            background: linear-gradient(135deg, var(--brand), #1493a2);
            color: #fff;
        }

        .hero {
            background: linear-gradient(130deg, #0f7a8a 0%, #2f9da8 100%);
            color: #fff;
            border-radius: 18px;
            padding: 24px;
            margin-bottom: 16px;
            box-shadow: 0 16px 40px rgba(15, 122, 138, 0.22);
        }

        .hero-badge {
            display: inline-block;
            border: 1px solid rgba(255, 255, 255, 0.46);
            border-radius: 999px;
            padding: 4px 11px;
            font-size: 0.82rem;
            margin-bottom: 10px;
        }

        .hero h2 { margin: 0; font-size: clamp(1.3rem, 2.4vw, 2rem); }
        .hero p { margin: 8px 0 0; color: rgba(255, 255, 255, 0.88); }

        .hero-actions { margin-top: 16px; display: flex; gap: 10px; flex-wrap: wrap; }
        .hero .btn-primary { background: #ffffff; color: #0f6b78; }
        .hero .btn-ghost { background: rgba(255, 255, 255, 0.16); border-color: rgba(255, 255, 255, 0.4); color: #fff; }

        .grid-kpi {
            display: grid;
            grid-template-columns: repeat(4, minmax(170px, 1fr));
            gap: 12px;
            margin-bottom: 16px;
        }

        .kpi {
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 14px;
            padding: 14px;
        }

        .kpi-title { margin: 0 0 6px; color: var(--text-muted); font-size: 0.85rem; }
        .kpi-value { margin: 0; font-size: 1.35rem; font-weight: 800; }
        .kpi-sub { margin: 6px 0 0; color: var(--text-muted); font-size: 0.85rem; }

        .status-pill {
            display: inline-flex;
            align-items: center;
            padding: 4px 9px;
            border-radius: 999px;
            font-weight: 700;
            font-size: 0.78rem;
            border: 1px solid transparent;
        }

        .status-pill.ok { color: var(--ok); background: #e8f8ef; border-color: #c8e9d7; }
        .status-pill.warn { color: var(--warn); background: #fff5e8; border-color: #ffdcb4; }
        .status-pill.info { color: #0f5f95; background: #edf6ff; border-color: #c9e3fb; }
        .status-pill.danger { color: var(--danger); background: #fff0ef; border-color: #ffd4d0; }
        .status-pill.neutral { color: #5a6e80; background: #f1f5f9; border-color: #dde6ee; }

        .grid-main {
            display: grid;
            grid-template-columns: 1.3fr 1fr;
            gap: 14px;
        }

        .panel {
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 14px;
            padding: 16px;
        }

        .panel h3 { margin: 0 0 10px; font-size: 1rem; }

        .panel-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            margin-bottom: 10px;
        }

        .panel-head a {
            color: var(--brand-dark);
            text-decoration: none;
            font-weight: 700;
            font-size: 0.88rem;
        }

        .convenio-list { display: grid; gap: 10px; }

        .convenio-item {
            border: 1px solid var(--line);
            border-radius: 12px;
            padding: 11px;
            background: var(--surface-soft);
        }

        .convenio-item h4 { margin: 0 0 7px; font-size: 0.95rem; }
        .convenio-meta { margin: 0; color: var(--text-muted); font-size: 0.86rem; }

        .side-stack { display: grid; gap: 12px; }

        .observation {
            border-left: 4px solid #f6ad55;
            background: #fffaf2;
            border-radius: 10px;
            padding: 10px 12px;
            color: #6f4a1e;
        }

        .observation p {
            margin: 6px 0 0;
            color: #7f5a2e;
            line-height: 1.45;
        }

        .timeline { display: grid; gap: 10px; }

        .timeline-item {
            border: 1px solid var(--line);
            border-radius: 10px;
            padding: 10px 11px;
            background: var(--surface-soft);
        }

        .timeline-item strong { display: block; font-size: 0.9rem; margin-bottom: 3px; }
        .timeline-item span { color: var(--text-muted); font-size: 0.85rem; }

        @media (max-width: 1120px) {
            .grid-kpi { grid-template-columns: repeat(2, minmax(170px, 1fr)); }
            .grid-main { grid-template-columns: 1fr; }
            .sidebar { width: 250px; }
        }

        @media (max-width: 860px) {
            .layout { flex-direction: column; }
            .sidebar {
                width: 100%;
                border-right: 0;
                border-bottom: 1px solid var(--line);
                height: auto;
                position: relative;
            }
            .content { padding: 14px; }
        }

        @media (max-width: 560px) {
            .grid-kpi { grid-template-columns: 1fr; }
            .hero { padding: 18px; }
        }
    </style>
</head>
<body>
    <div class="layout">
        <aside class="sidebar">
            <h2 class="brand">Personal a Honorarios</h2>
            <p class="subtitle">Panel del perfil Honorario</p>

            <nav class="menu" aria-label="Menu principal">
                <a class="menu-item active" href="dashboard.php">Inicio <span class="menu-tag">Home</span></a>
                <a class="menu-item" href="decretos.php">Mis decretos <span class="menu-tag">Activo</span></a>
                <a class="menu-item" href="convenios.php">Mis convenios <span class="menu-tag">Activo</span></a>
                <a class="menu-item" href="perfil_direccion.php">Mi perfil</a>
                <a class="menu-item" href="informe_mensual.php">Informe mensual <span class="menu-tag">Prioridad</span></a>
                <a class="menu-item" href="#">Carga PDF firmado <span class="menu-tag">Prox.</span></a>
                <a class="menu-item" href="#">Historial <span class="menu-tag">Prox.</span></a>
            </nav>
        </aside>

        <main class="content">
            <?php require __DIR__ . '/src/municipal_brand.php'; ?>
            <header class="topbar">
                <div>
                    <h1>Dashboard Ejecutivo Honorario</h1>
                    <p>RUN <?php echo $run; ?> | Ultimo acceso: <?php echo htmlspecialchars($loggedAtLabel, ENT_QUOTES, 'UTF-8'); ?></p>
                </div>
                <a class="btn btn-ghost" href="logout.php">Cerrar sesion</a>
            </header>

            <section class="hero">
                <span class="hero-badge">Perfil activo: HONORARIO</span>
                <h2>Hola, <?php echo $name; ?></h2>
                <p>Resumen de <?php echo htmlspecialchars($currentMonthLabel, ENT_QUOTES, 'UTF-8'); ?>.</p>
                <div class="hero-actions">
                    <a class="btn btn-primary" href="<?php echo htmlspecialchars($mainActionLink, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($mainActionLabel, ENT_QUOTES, 'UTF-8'); ?></a>
                    <a class="btn btn-ghost" href="informe_mensual.php">Ver historial mensual</a>
                </div>
            </section>

            <section class="grid-kpi" aria-label="Metricas principales">
                <article class="kpi">
                    <p class="kpi-title">Estado de convenio</p>
                    <p class="kpi-value"><?php echo $activeCount ? $activeCount . ($activeCount === 1 ? ' vigente' : ' vigentes') : 'Sin convenios vigentes'; ?></p>
                </article>

                <article class="kpi">
                    <p class="kpi-title">Estado informe del mes</p>
                    <p class="kpi-value"><span class="status-pill <?php echo statusClass($informeStatus); ?>"><?php echo statusLabel($informeStatus); ?></span></p>
                    <p class="kpi-sub">Periodo: <?php echo htmlspecialchars($currentMonthLabel, ENT_QUOTES, 'UTF-8'); ?></p>
                </article>

                <article class="kpi">
                    <p class="kpi-title">Informes del mes</p>
                    <p class="kpi-value"><?php echo count($monthReports); ?></p>
                </article>

                <article class="kpi">
                    <p class="kpi-title">Ultima observacion</p>
                    <p class="kpi-value" style="font-size:1rem;"><?php echo $lastObservation ? $observationBy : 'Sin observaciones'; ?></p>
                    <p class="kpi-sub"><?php echo $observationDate; ?></p>
                </article>
            </section>

            <section class="grid-main">
                <article class="panel">
                    <div class="panel-head">
                        <h3>Convenios vigentes</h3>
                        <a href="convenios.php">Ver todos</a>
                    </div>

                    <div class="convenio-list">
                        <?php if (!$activeConvenios): ?><p>Sin convenios vigentes</p><?php endif; ?>
                        <?php foreach ($activeConvenios as $convenio): ?>
                            <div class="convenio-item">
                                <h4><?php echo htmlspecialchars($convenio['code'], ENT_QUOTES, 'UTF-8'); ?></h4>
                                <p class="convenio-meta">Inicio: <?php echo htmlspecialchars(formatDateEs($convenio['start_date']), ENT_QUOTES, 'UTF-8'); ?> | Término: <?php echo htmlspecialchars(formatDateEs($convenio['end_date']), ENT_QUOTES, 'UTF-8'); ?></p>
                                <p class="convenio-meta"><?php echo empty($convenio['pdf_path']) ? 'Sin PDF adjunto' : 'PDF adjunto'; ?></p>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </article>

                <div class="side-stack">
                    <article class="panel">
                        <h3>Ultima observacion recibida</h3>
                        <?php if ($lastObservation): ?>
                        <div class="observation">
                            <strong><?php echo $observationBy; ?><?php if ($observationDate !== ''): ?> | <?php echo $observationDate; ?><?php endif; ?></strong>
                            <p><?php echo $observationExcerpt; ?></p>
                        </div>
                        <p style="margin:10px 0 0;"><a href="informe_mensual.php" style="color:#0f5f95;text-decoration:none;font-weight:700;">Ver detalle y corregir</a></p>
                        <?php else: ?><p>Sin observaciones pendientes.</p><?php endif; ?>
                    </article>
                </div>
            </section>
        </main>
    </div>
</body>
</html>
