<?php
/**
 * @var string $maskedEmail
 * @var string $ssoLabel
 * @var int $resendWaitSeconds
 */
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>FEZADAN | E-posta Doğrulama</title>
    <link rel="icon" type="image/x-icon" href="/cdn/dark-favicon.ico">
    <link rel="stylesheet" href="/assets/css/admin.css">
    <link rel="stylesheet" href="/assets/css/fonts.css?v=<?= filemtime(ROOT . '/public_html/assets/css/fonts.css') ?>">
    <style>
        :root {
            --bg-paper: #0a0a0a;
            --bg-secondary: #1a1a1a;
            --text-main: #f0f0f0;
            --text-accent: #ff3333;
            --line-color: #333333;
        }
        body {
            background-color: var(--bg-paper);
            color: var(--text-main);
            font-family: 'Space Grotesk', sans-serif;
            background-image: radial-gradient(var(--line-color) 1px, transparent 1px);
            background-size: 24px 24px;
            min-height: 100svh;
        }
        .font-syne { font-family: 'Syne', sans-serif; }
        .tfa-card {
            width: 100%;
            max-width: 28rem;
            border: 1px solid var(--text-main);
            background: var(--bg-paper);
            padding: 2.25rem 2rem;
            box-shadow: 8px 8px 0 var(--text-main);
        }
        .tfa-eyebrow {
            font-family: 'JetBrains Mono', monospace;
            font-size: 0.7rem;
            text-transform: uppercase;
            letter-spacing: 0.14em;
            color: rgba(240, 240, 240, 0.55);
        }
        .tfa-subtitle {
            margin-top: 0.75rem;
            font-size: 0.9rem;
            line-height: 1.55;
            color: rgba(240, 240, 240, 0.8);
        }
        .tfa-sso-note {
            margin-top: 0.875rem;
            padding: 0.625rem 0.75rem;
            border-left: 2px solid var(--line-color);
            background: rgba(255, 255, 255, 0.03);
            font-family: 'JetBrains Mono', monospace;
            font-size: 0.75rem;
            line-height: 1.45;
            color: rgba(240, 240, 240, 0.75);
        }
        .tfa-alert {
            margin-bottom: 1.5rem;
            padding: 0.875rem 1rem;
            border-left: 4px solid var(--text-accent);
            background: var(--bg-secondary);
            font-family: 'JetBrains Mono', monospace;
            font-size: 0.75rem;
            line-height: 1.5;
        }
        .tfa-alert--ok {
            border-left-color: #22c55e;
            background: rgba(34, 197, 94, 0.12);
            color: #dcfce7;
        }
        .tfa-alert--warn {
            border-left-color: #eab308;
            background: rgba(234, 179, 8, 0.12);
            color: #fef9c3;
        }
        .tfa-form {
            display: flex;
            flex-direction: column;
            gap: 1.35rem;
        }
        .code-input {
            background: transparent;
            border: 1px solid var(--text-main);
            padding: 1rem;
            width: 100%;
            outline: none;
            color: var(--text-main);
            font-family: 'JetBrains Mono', monospace;
            font-size: 1.5rem;
            letter-spacing: 0.35em;
            text-align: center;
            transition: background-color 0.2s;
        }
        .code-input:focus { background: var(--bg-secondary); }
        .trust-row {
            display: flex;
            align-items: flex-start;
            gap: 0.75rem;
            padding: 0.875rem 1rem;
            border: 1px solid rgba(240, 240, 240, 0.18);
            background: rgba(255, 255, 255, 0.025);
            cursor: pointer;
            user-select: none;
            transition: border-color 0.2s;
        }
        .trust-row:hover { border-color: rgba(240, 240, 240, 0.45); }
        .trust-checkbox {
            margin-top: 0.15rem;
            width: 1rem;
            height: 1rem;
            flex: 0 0 auto;
            accent-color: var(--text-accent);
            cursor: pointer;
        }
        .trust-title {
            display: block;
            font-size: 0.8rem;
            font-weight: 600;
            line-height: 1.35;
            color: var(--text-main);
        }
        .trust-hint {
            display: block;
            margin-top: 0.2rem;
            font-size: 0.72rem;
            line-height: 1.45;
            color: rgba(240, 240, 240, 0.62);
        }
        .btn-primary {
            background: var(--text-main);
            color: var(--bg-paper);
            width: 100%;
            padding: 1rem;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            cursor: pointer;
            transition: background-color 0.2s, color 0.2s;
        }
        .btn-primary:hover { background: var(--text-accent); color: #fff; }
        .btn-secondary {
            background: transparent;
            border: 1px solid var(--line-color);
            color: var(--text-main);
            width: 100%;
            padding: 0.85rem 1rem;
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.08em;
            cursor: pointer;
            transition: border-color 0.2s;
        }
        .btn-secondary:hover { border-color: var(--text-main); }
        .btn-secondary:disabled { opacity: 0.45; cursor: not-allowed; }
    </style>
</head>
<body class="flex items-center justify-center p-6">
    <div class="tfa-card">
        <div class="mb-8">
            <p class="tfa-eyebrow">FEZADAN YÖNETİM · 2FA</p>
            <h1 class="font-syne text-2xl font-bold uppercase mt-2">E-posta Doğrulama</h1>
            <p class="tfa-subtitle">
                <strong class="font-mono"><?= htmlspecialchars($maskedEmail, ENT_QUOTES, 'UTF-8') ?></strong> adresine gönderilen 6 haneli tek kullanımlık kodu girin.
            </p>
            <?php if ($ssoLabel !== ''): ?>
                <p class="tfa-sso-note">
                    Doğrulamadan sonra <strong><?= htmlspecialchars($ssoLabel, ENT_QUOTES, 'UTF-8') ?></strong> açılacaktır.
                </p>
            <?php endif; ?>
        </div>

        <?php if ($flash = Flash::pull()): ?>
            <div role="alert" class="tfa-alert">
                <?= htmlspecialchars($flash, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <?php
            $status = (string)($_GET['status'] ?? '');
            if ($status === 'resent'):
        ?>
            <div role="status" class="tfa-alert tfa-alert--ok">
                Yeni doğrulama kodu e-posta adresinize gönderildi.
            </div>
        <?php elseif ($status === 'invalid'): ?>
            <div role="alert" class="tfa-alert">
                Doğrulama kodu hatalı. Lütfen kontrol edip tekrar deneyin.
            </div>
        <?php elseif ($status === 'cooldown'): ?>
            <div role="alert" class="tfa-alert tfa-alert--warn">
                Yeni kod istemek için lütfen biraz bekleyin.
            </div>
        <?php endif; ?>

        <form action="/yonetim/verify-two-factor" method="POST" class="tfa-form">
            <?= Csrf::field() ?>
            <div>
                <label for="otp-code" class="block font-mono text-xs uppercase tracking-widest mb-3">6 Haneli Kod</label>
                <input
                    id="otp-code"
                    name="code"
                    type="text"
                    inputmode="numeric"
                    autocomplete="one-time-code"
                    pattern="[0-9]{6}"
                    maxlength="6"
                    placeholder="000000"
                    class="code-input"
                    autofocus
                    required
                >
            </div>

            <label class="trust-row">
                <input type="checkbox" name="trust_device" value="1" class="trust-checkbox">
                <span>
                    <span class="trust-title">Bu cihazı 30 gün boyunca hatırla</span>
                    <span class="trust-hint">Bu tarayıcıda tekrar e-posta doğrulama kodu istemez.</span>
                </span>
            </label>

            <button type="submit" class="btn-primary">Doğrula ve Giriş Yap</button>
        </form>

        <form action="/yonetim/resend-two-factor" method="POST" class="mt-4">
            <?= Csrf::field() ?>
            <button type="submit" class="btn-secondary" <?= $resendWaitSeconds > 0 ? 'disabled' : '' ?>>
                <?= $resendWaitSeconds > 0 ? 'Kodu tekrar gönder (' . (int)$resendWaitSeconds . ' sn)' : 'Kodu tekrar gönder' ?>
            </button>
        </form>

        <div class="mt-8 text-center">
            <a href="/yonetim" class="font-mono text-xs uppercase tracking-widest opacity-60 hover:opacity-100">Giriş ekranına dön</a>
        </div>
    </div>
</body>
</html>
