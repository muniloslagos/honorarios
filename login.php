<?php
declare(strict_types=1);

require_once __DIR__ . '/src/auth.php';
require_once __DIR__ . '/src/claveunica.php';

if (isAuthenticated()) {
    redirectToRoleHome();
}

$error = '';
$requestedMode = (string) ($_GET['mode'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    $localUser = authenticateLocalUser($username, $password);
    if ($localUser !== null) {
        loginUser($localUser['user_info'], $localUser['role']);
        redirectToRoleHome();
    }

    $error = 'El correo, usuario o clave no son correctos. Revisa tus datos e inténtalo nuevamente.';
} elseif (!isLocalAuthEnabled() || $requestedMode === 'claveunica') {
    $authUrl = buildClaveUnicaAuthUrl();
    header('Location: ' . $authUrl);
    exit;
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Iniciar sesión | Sistema de Honorarios</title>
    <link rel="stylesheet" href="assets/claveunica.css">
    <style>
        *,*::before,*::after{box-sizing:border-box}
        body{margin:0;font-family:"Segoe UI",Tahoma,sans-serif;color:#12324a;background:#eef6f9}
        .wrap{min-height:100vh;min-height:100svh;display:grid;place-items:center;padding:clamp(16px,5vw,60px);background:radial-gradient(ellipse at 8% 12%,#bce9e5,transparent 55%),radial-gradient(ellipse at 95% 85%,#cedeef,transparent 55%),#f0f6fa}
        .card{width:min(100%,860px);display:grid;grid-template-columns:minmax(0,.85fr) minmax(0,1fr);overflow:hidden;background:#fff;border:1px solid #dce9f5;border-radius:24px;box-shadow:0 24px 75px #12324a22;animation:enter .48s ease-out both}
        .intro{display:flex;flex-direction:column;justify-content:space-between;gap:38px;padding:clamp(24px,4vw,42px);color:#fff;background:radial-gradient(circle at 100% 0,#10858b,transparent 62%),linear-gradient(145deg,#102f49,#075968)}
        .brand{align-self:flex-start;background:#fff;padding:12px;border-radius:12px}
        .brand img{display:block;max-width:100%;height:auto}
        .eyebrow{margin:0 0 12px;font-size:.76rem;font-weight:700;letter-spacing:.1em;text-transform:uppercase}
        .intro h2{font-size:clamp(1.75rem,4vw,2.65rem);line-height:1.08;margin:0}
        .intro-text{line-height:1.55;color:#e4f5f7;margin:14px 0 0}
        .access{padding:clamp(24px,5vw,44px);min-width:0}
        h1{margin:0;font-size:clamp(1.7rem,4vw,2.15rem);line-height:1.15}
        .muted{color:#4d677a;font-size:.95rem;line-height:1.5;margin:10px 0 24px}
        .field{margin-bottom:16px}
        label{display:block;margin-bottom:6px;font-size:.9rem;font-weight:700}
        input{width:100%;min-height:46px;padding:10px 12px;font:inherit;color:#12324a;background:#f7fafc;border:1px solid #c5d6e4;border-radius:10px;transition:border-color .18s,background .18s,box-shadow .18s}
        input:focus{outline:0;background:#fff;border-color:#0b7285;box-shadow:0 0 0 3px #0b728527}
        button{font:inherit;cursor:pointer}
        .password-row{display:flex;gap:8px;align-items:stretch}
        .password-row input{min-width:0}
        .toggle{flex:none;padding:0 10px;border:1px solid #c5d6e4;border-radius:10px;background:#f1f7fa;color:#164e61;font-size:.82rem;font-weight:700}
        .submit{width:100%;min-height:46px;border:0;border-radius:10px;padding:10px 16px;background:#086b7d;color:#fff;font-weight:700;transition:background .18s,transform .18s,box-shadow .18s}
        .submit:hover{background:#065363;transform:translateY(-1px);box-shadow:0 6px 14px #086b7d35}
        .submit:active{transform:translateY(0)}
        .toggle:hover{background:#e3eff5}
        button:focus-visible,.btn-cu:focus-visible{outline:3px solid #0b7285;outline-offset:3px}
        .divider{display:flex;align-items:center;gap:12px;margin:22px 0 16px;color:#4d677a;font-size:.85rem}
        .divider::before,.divider::after{content:"";flex:1;height:1px;background:#dce9f5}
        .error{background:#fff0ef;border:1px solid #f2b5ae;color:#9a1b14;padding:10px 12px;border-radius:10px;margin-bottom:16px}
        @keyframes enter{from{opacity:0;transform:translateY(10px)}to{opacity:1;transform:translateY(0)}}
        @media(max-width:640px){.card{grid-template-columns:1fr;border-radius:18px}.intro{gap:18px}.intro-text{display:none}}
        @media(prefers-reduced-motion:reduce){.card{animation:none}input,.submit{transition:none}.submit:hover{transform:none}}
    </style>
</head>
<body>
    <main class="wrap">
        <div class="card">
            <section class="intro" aria-label="Sistema de Honorarios">
                <div class="brand"><?php require __DIR__ . '/src/municipal_brand.php'; ?></div>
                <div>
                    <p class="eyebrow">Municipalidad de Los Lagos</p>
                    <h2>Sistema de Honorarios</h2>
                    <p class="intro-text">Accede a tus convenios, decretos e informes mensuales.</p>
                </div>
            </section>
            <section class="access" aria-labelledby="login-title">
            <h1 id="login-title">Iniciar sesión</h1>
            <p class="muted">Ingresa con tu correo o usuario y clave, o usa ClaveÚnica.</p>
            <?php if ($error !== ''): ?><div class="error" role="alert"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
            <form method="post">
                <div class="field">
                    <label for="login-username">Correo o usuario</label>
                    <small>Si tienes una cuenta individual de Honorarios, usa tu correo registrado.</small>
                    <input id="login-username" name="username" autocomplete="username" autocapitalize="none" spellcheck="false" required>
                </div>
                <div class="field">
                    <label for="login-password">Clave</label>
                    <div class="password-row">
                        <input id="login-password" type="password" name="password" autocomplete="current-password" required>
                        <button class="toggle" type="button" id="show-password" aria-controls="login-password" hidden>Mostrar</button>
                    </div>
                </div>
                <button class="submit" type="submit">Ingresar</button>
            </form>
            <p><a href="cuenta_honorarios.php">¿Olvidaste tu contraseña de Honorarios?</a></p>
            <p class="divider">O ingresa con</p>
            <a class="btn-cu btn-m rounded-none" href="login.php?mode=claveunica" aria-label="Continuar con ClaveÚnica">
                <span class="cl-claveunica" aria-hidden="true"></span>
                <span class="texto" aria-hidden="true">ClaveÚnica</span>
            </a>
            </section>
        </div>
    </main>
    <script>
        const password = document.getElementById('login-password');
        const toggle = document.getElementById('show-password');
        toggle.hidden = false;
        toggle.addEventListener('click', () => {
            const show = password.type === 'password';
            password.type = show ? 'text' : 'password';
            toggle.textContent = show ? 'Ocultar' : 'Mostrar';
            toggle.setAttribute('aria-label', show ? 'Ocultar clave' : 'Mostrar clave');
        });
        toggle.setAttribute('aria-label', 'Mostrar clave');
    </script>
</body>
</html>
