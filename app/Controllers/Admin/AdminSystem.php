<?php

declare(strict_types=1);

use App\Services\AdminEcosystemSync;
use App\Services\AdminSsoService;

trait AdminSystem
{
    private const TWO_FACTOR_TTL_SECONDS = 600;
    private const TWO_FACTOR_MAX_ATTEMPTS = 5;
    private const TWO_FACTOR_RESEND_COOLDOWN_SECONDS = 60;
    private const TRUSTED_DEVICE_TTL_SECONDS = 2592000; // 30 days

    private function canAccessEcosystem(): bool
    {
        if (!AdminSsoService::isConfigured()) {
            return false;
        }
        return AdminSsoService::isAdminAllowed(
            (int)($_SESSION['admin_id'] ?? 0),
            (string)($_SESSION['admin_role'] ?? 'viewer')
        );
    }

    /** @return list<array{id: string, label: string, description: string, url: string}> */
    private function ecosystemAppLinks(): array
    {
        if (!$this->canAccessEcosystem()) {
            return [];
        }
        $meta = [
            'auth' => ['label' => 'Auth (2FA)', 'description' => 'TOTP kodları, Master Password & WebDAV'],
            'pass' => ['label' => 'Pass (Kasa)', 'description' => 'KDBX4 şifre kasası'],
            'drive' => ['label' => 'Drive (Dosyalar)', 'description' => 'Şifreli bulut depolama'],
        ];
        $links = [];
        foreach ($meta as $id => $info) {
            $origin = AdminSsoService::appOrigin($id);
            if ($origin !== null) {
                $links[] = [
                    'id' => $id,
                    'label' => $info['label'],
                    'description' => $info['description'],
                    'url' => $origin . '/api/v1/sso/start',
                ];
            }
        }
        return $links;
    }

    private function trustedDeviceCookieName(): string
    {
        return (HttpRequest::isLocalHost() && !HttpRequest::isHttps())
            ? 'fez_trusted_device'
            : '__Host-fez_trusted_device';
    }

    /** @param array<string, mixed> $admin */
    private function emailTwoFactorRequiredForAdmin(array $admin): bool
    {
        $adminId = (int)($admin['id'] ?? 0);
        $role = (string)($admin['role'] ?? 'viewer');
        if (!AdminSsoService::isAdminAllowed($adminId, $role)) {
            return false;
        }
        if (HttpRequest::isVerifiedLocalRuntime() && env_value('ADMIN_EMAIL_2FA', '') !== '1') {
            return false;
        }
        return true;
    }

    private function hasValidTrustedDevice(\PDO $pdo, int $adminId, string $credFp): bool
    {
        $rawToken = (string)($_COOKIE[$this->trustedDeviceCookieName()] ?? '');
        if ($rawToken === '' || preg_match('/\A[a-f0-9]{64}\z/i', $rawToken) !== 1) {
            return false;
        }
        $tokenHash = hash('sha256', strtolower($rawToken));
        try {
            $stmt = $pdo->prepare(
                'SELECT id FROM admin_trusted_devices
                 WHERE token_hash = ? AND admin_id = ? AND credential_fp = ? AND expires_at > NOW()
                 LIMIT 1'
            );
            $stmt->execute([$tokenHash, $adminId, $credFp]);
            $id = $stmt->fetchColumn();
            if (!$id) {
                return false;
            }
            $pdo->prepare('UPDATE admin_trusted_devices SET last_used_at = NOW() WHERE id = ?')
                ->execute([(int)$id]);
            return true;
        } catch (\PDOException $e) {
            error_log('Trusted device check failed: ' . $e->getMessage());
            return false;
        }
    }

    private function issueTrustedDevice(\PDO $pdo, int $adminId, string $credFp): void
    {
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $expiresTs = time() + self::TRUSTED_DEVICE_TTL_SECONDS;
        $expiresAt = date('Y-m-d H:i:s', $expiresTs);
        $ua = mb_substr(trim((string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 250, 'UTF-8');
        $ipPrefix = $this->deviceIpPrefix((string)($_SERVER['REMOTE_ADDR'] ?? ''));

        try {
            $pdo->prepare('DELETE FROM admin_trusted_devices WHERE expires_at <= NOW()')->execute();
            $pdo->prepare(
                'INSERT INTO admin_trusted_devices (admin_id, token_hash, credential_fp, user_agent, ip_prefix, expires_at)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([$adminId, $tokenHash, $credFp, $ua, $ipPrefix, $expiresAt]);
        } catch (\PDOException $e) {
            error_log('Trusted device save failed: ' . $e->getMessage());
            return;
        }

        if (!headers_sent()) {
            setcookie($this->trustedDeviceCookieName(), $rawToken, [
                'expires' => $expiresTs,
                'path' => '/',
                'secure' => HttpRequest::isHttps() || !HttpRequest::isLocalHost(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }

    private function clearTrustedDeviceCookie(): void
    {
        if (!headers_sent()) {
            setcookie($this->trustedDeviceCookieName(), '', [
                'expires' => time() - 3600,
                'path' => '/',
                'secure' => HttpRequest::isHttps() || !HttpRequest::isLocalHost(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }

    private function revokeAllTrustedDevicesForAdmin(\PDO $pdo, int $adminId): void
    {
        try {
            $pdo->prepare('DELETE FROM admin_trusted_devices WHERE admin_id = ?')->execute([$adminId]);
        } catch (\PDOException $e) {
            error_log('Trusted device revocation failed: ' . $e->getMessage());
        }
    }

    /** @return list<array<string, mixed>> */
    private function listTrustedDevices(\PDO $pdo, int $adminId): array
    {
        try {
            $stmt = $pdo->prepare(
                'SELECT id, user_agent, ip_prefix, last_used_at, expires_at, created_at
                 FROM admin_trusted_devices
                 WHERE admin_id = ? AND expires_at > NOW()
                 ORDER BY last_used_at DESC'
            );
            $stmt->execute([$adminId]);
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return [];
        }
    }

    private function deviceIpPrefix(string $ip): string
    {
        $ip = trim($ip);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $parts = explode('.', $ip);
            return $parts[0] . '.' . $parts[1] . '.' . $parts[2] . '.0/24';
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $parts = explode(':', $ip);
            return implode(':', array_slice($parts, 0, 3)) . '::/48';
        }
        return '';
    }

    private function maskEmailAddress(string $email): string
    {
        $parts = explode('@', $email, 2);
        if (count($parts) !== 2) {
            return '***';
        }
        $local = $parts[0];
        $visible = strlen($local) <= 2 ? substr($local, 0, 1) : substr($local, 0, 2);
        return $visible . '***@' . $parts[1];
    }

    /** @param array<string, mixed> $admin */
    private function startEmailTwoFactor(\PDO $pdo, array $admin): void
    {
        $adminId = (int)$admin['id'];
        $email = strtolower(trim((string)($admin['email'] ?? '')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Flash::set('E-posta 2FA için hesabınızda geçerli bir @fezadan.org e-posta adresi tanımlı olmalıdır (veya Passkey ile giriş yapın).');
            header('Location: /yonetim');
            exit;
        }

        $otpId = $this->issueEmailTwoFactorOtp($pdo, $adminId, (string)$admin['username'], $email);
        if ($otpId === null) {
            Flash::set('Doğrulama e-postası gönderilemedi. Lütfen tekrar deneyin veya Passkey ile giriş yapın.');
            header('Location: /yonetim');
            exit;
        }

        $pendingSso = $_SESSION['sso_pending'] ?? null;
        session_regenerate_id(true);
        $this->refreshSessionCookie();
        $_SESSION = [];
        Csrf::rotate();
        if (is_array($pendingSso)) {
            $_SESSION['sso_pending'] = $pendingSso;
        }
        $_SESSION['admin_2fa_pending'] = [
            'admin_id' => $adminId,
            'otp_id' => $otpId,
            'email' => $email,
            'sent_at' => time(),
            'expires_at' => time() + self::TWO_FACTOR_TTL_SECONDS,
        ];

        header('Location: /yonetim/two-factor');
        exit;
    }

    private function issueEmailTwoFactorOtp(\PDO $pdo, int $adminId, string $username, string $email): ?int
    {
        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $codeHash = hash_hmac('sha256', $code, APP_SALT);
        $expiresAt = date('Y-m-d H:i:s', time() + self::TWO_FACTOR_TTL_SECONDS);

        $pdo->prepare('DELETE FROM admin_login_otps WHERE expires_at < NOW() - INTERVAL 1 DAY')->execute();
        $pdo->prepare('UPDATE admin_login_otps SET consumed_at = NOW() WHERE admin_id = ? AND consumed_at IS NULL')
            ->execute([$adminId]);
        $pdo->prepare(
            'INSERT INTO admin_login_otps (admin_id, code_hash, attempts, expires_at)
             VALUES (?, ?, 0, ?)'
        )->execute([$adminId, $codeHash, $expiresAt]);
        $otpId = (int)$pdo->lastInsertId();

        if (!$this->sendAdminTwoFactorMail($email, $username, $code)) {
            $pdo->prepare('UPDATE admin_login_otps SET consumed_at = NOW() WHERE id = ?')->execute([$otpId]);
            AdminLog::write('error', '2FA doğrulama e-postası gönderilemedi.', ['admin_id' => $adminId]);
            return null;
        }

        AdminLog::write('info', 'E-posta 2FA kodu gönderildi.', ['admin_id' => $adminId]);
        return $otpId;
    }

    private function sendAdminTwoFactorMail(string $email, string $username, string $code): bool
    {
        $base = defined('SITE_URL') ? rtrim(SITE_URL, '/') : 'https://fezadan.org';
        $subjectText = 'FEZADAN Giriş Doğrulama Kodu: ' . $code;
        $subject = '=?UTF-8?B?' . base64_encode($subjectText) . '?=';

        $codeHtml = htmlspecialchars($code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $usernameHtml = htmlspecialchars($username, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $ua = trim((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
        $ipPrefix = $this->deviceIpPrefix((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        $deviceSummary = trim(($ipPrefix !== '' ? $ipPrefix . ' · ' : '') . mb_substr($ua, 0, 120, 'UTF-8'));
        $deviceHtml = htmlspecialchars($deviceSummary, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $homeHtml = htmlspecialchars($base, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        ob_start();
        require ROOT . '/app/Views/admin/emails/login-2fa.php';
        $body = (string)ob_get_clean();

        $text = "FEZADAN yönetim hesabınız ({$username}) için giriş doğrulama kodunuz:\n\n"
            . $code . "\n\n"
            . "Bu kod 10 dakika geçerlidir ve yalnızca bir kez kullanılabilir.\n"
            . "Bu girişi siz yapmadıysanız kodu paylaşmayın ve şifrenizi hemen değiştirin.\n";

        $logo = @file_get_contents(ROOT . '/public_html/cdn/logo-light.png');
        $alternative = 'fezadan-alt-' . bin2hex(random_bytes(16));
        $related = 'fezadan-related-' . bin2hex(random_bytes(16));
        $message = '--' . $alternative . "\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text), 76, "\r\n")
            . '--' . $alternative . "\r\n"
            . 'Content-Type: multipart/related; boundary="' . $related . '"; type="text/html"' . "\r\n\r\n"
            . '--' . $related . "\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($body), 76, "\r\n");

        if ($logo !== false) {
            $message .= '--' . $related . "\r\n"
                . "Content-Type: image/png\r\nContent-Transfer-Encoding: base64\r\n"
                . "Content-ID: <fezadan-logo>\r\nContent-Disposition: inline; filename=\"fezadan.png\"\r\n\r\n"
                . chunk_split(base64_encode($logo), 76, "\r\n");
        }
        $message .= '--' . $related . "--\r\n" . '--' . $alternative . "--\r\n";

        $headers = [
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $alternative . '"',
            'From: FEZADAN <info@fezadan.org>',
            'Reply-To: info@fezadan.org',
            'X-Mailer: PHP/' . phpversion(),
        ];

        $sink = env_value('ADMIN_2FA_MAIL_SINK', '');
        if ($sink !== '' && HttpRequest::isVerifiedLocalRuntime()) {
            $written = @file_put_contents(
                $sink,
                json_encode(['email' => $email, 'username' => $username, 'code' => $code, 'sent_at' => time()]) . "\n",
                FILE_APPEND | LOCK_EX
            );
            return $written !== false;
        }

        return @mail($email, $subject, $message, implode("\r\n", $headers));
    }

    public function twoFactor(): void
    {
        if (isset($_SESSION['admin_logged_in'])) {
            header('Location: /yonetim/dashboard');
            exit;
        }
        $pending = $_SESSION['admin_2fa_pending'] ?? null;
        if (!is_array($pending) || (int)($pending['expires_at'] ?? 0) < time()) {
            unset($_SESSION['admin_2fa_pending']);
            Flash::set('Doğrulama süresi doldu. Lütfen tekrar giriş yapın.');
            header('Location: /yonetim');
            exit;
        }

        $ssoPending = $_SESSION['sso_pending'] ?? null;
        $ssoLabel = is_array($ssoPending) && is_string($ssoPending['app'] ?? null)
            ? AdminSsoService::appLabel($ssoPending['app'])
            : '';
        $elapsed = time() - (int)($pending['sent_at'] ?? 0);
        $resendWait = max(0, self::TWO_FACTOR_RESEND_COOLDOWN_SECONDS - $elapsed);

        header('Cache-Control: private, no-store');
        header('Referrer-Policy: no-referrer');
        $this->view('admin/two-factor', [
            'maskedEmail' => $this->maskEmailAddress((string)($pending['email'] ?? '')),
            'ssoLabel' => $ssoLabel,
            'resendWaitSeconds' => $resendWait,
        ]);
    }

    public function verifyTwoFactor(): void
    {
        $this->requirePost();

        $pending = $_SESSION['admin_2fa_pending'] ?? null;
        if (!is_array($pending) || (int)($pending['expires_at'] ?? 0) < time()) {
            unset($_SESSION['admin_2fa_pending']);
            Flash::set('Doğrulama süresi doldu. Lütfen tekrar giriş yapın.');
            header('Location: /yonetim');
            exit;
        }

        $code = preg_replace('/\D+/', '', (string)($_POST['code'] ?? ''));
        if (!is_string($code) || strlen($code) !== 6) {
            header('Location: /yonetim/two-factor?status=invalid');
            exit;
        }

        $trustDevice = ($_POST['trust_device'] ?? '') === '1';
        $adminId = (int)($pending['admin_id'] ?? 0);
        $otpId = (int)($pending['otp_id'] ?? 0);

        $pdo = $this->getPDO();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'SELECT id, admin_id, code_hash, attempts, expires_at, consumed_at
                 FROM admin_login_otps
                 WHERE id = ? AND admin_id = ?
                 LIMIT 1
                 FOR UPDATE'
            );
            $stmt->execute([$otpId, $adminId]);
            $otp = $stmt->fetch(\PDO::FETCH_ASSOC);

            if (
                !$otp ||
                $otp['consumed_at'] !== null ||
                strtotime((string)$otp['expires_at']) < time() ||
                (int)$otp['attempts'] >= self::TWO_FACTOR_MAX_ATTEMPTS
            ) {
                $pdo->rollBack();
                unset($_SESSION['admin_2fa_pending']);
                Flash::set('Doğrulama kodu geçersiz veya süresi doldu. Tekrar giriş yapın.');
                header('Location: /yonetim');
                exit;
            }

            $expectedHash = (string)$otp['code_hash'];
            $actualHash = hash_hmac('sha256', $code, APP_SALT);
            if (!hash_equals($expectedHash, $actualHash)) {
                $nextAttempts = (int)$otp['attempts'] + 1;
                $pdo->prepare('UPDATE admin_login_otps SET attempts = ? WHERE id = ?')
                    ->execute([$nextAttempts, $otpId]);
                if ($nextAttempts >= self::TWO_FACTOR_MAX_ATTEMPTS) {
                    $pdo->prepare('UPDATE admin_login_otps SET consumed_at = NOW() WHERE id = ?')
                        ->execute([$otpId]);
                }
                $pdo->commit();
                AdminLog::write('warning', 'Hatalı e-posta 2FA kodu denemesi.', ['admin_id' => $adminId, 'attempts' => $nextAttempts]);
                if ($nextAttempts >= self::TWO_FACTOR_MAX_ATTEMPTS) {
                    unset($_SESSION['admin_2fa_pending']);
                    Flash::set('Çok fazla hatalı kod denemesi. Lütfen tekrar şifreyle giriş yapın.');
                    header('Location: /yonetim');
                    exit;
                }
                header('Location: /yonetim/two-factor?status=invalid');
                exit;
            }

            $pdo->prepare('UPDATE admin_login_otps SET consumed_at = NOW() WHERE id = ?')
                ->execute([$otpId]);

            $userStmt = $pdo->prepare('SELECT * FROM admins WHERE id = ? LIMIT 1');
            $userStmt->execute([$adminId]);
            $user = $userStmt->fetch(\PDO::FETCH_ASSOC);
            $pdo->commit();
        } catch (\PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw new \Exception('2FA Doğrulama Hatası: ' . $e->getMessage(), 0, $e);
        }

        if (!$user) {
            unset($_SESSION['admin_2fa_pending']);
            header('Location: /yonetim');
            exit;
        }

        unset($_SESSION['admin_2fa_pending']);
        $target = $this->completeAdminLogin($pdo, $user, 'password_email_2fa', $trustDevice);
        header('Location: ' . $target);
        exit;
    }

    public function resendTwoFactor(): void
    {
        $this->requirePost();

        $pending = $_SESSION['admin_2fa_pending'] ?? null;
        if (!is_array($pending) || (int)($pending['expires_at'] ?? 0) < time()) {
            unset($_SESSION['admin_2fa_pending']);
            Flash::set('Doğrulama süresi doldu. Lütfen tekrar giriş yapın.');
            header('Location: /yonetim');
            exit;
        }

        $elapsed = time() - (int)($pending['sent_at'] ?? 0);
        if ($elapsed < self::TWO_FACTOR_RESEND_COOLDOWN_SECONDS) {
            header('Location: /yonetim/two-factor?status=cooldown');
            exit;
        }

        $adminId = (int)($pending['admin_id'] ?? 0);
        $pdo = $this->getPDO();
        $stmt = $pdo->prepare('SELECT id, username, email FROM admins WHERE id = ? LIMIT 1');
        $stmt->execute([$adminId]);
        $admin = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$admin || empty($admin['email'])) {
            unset($_SESSION['admin_2fa_pending']);
            header('Location: /yonetim');
            exit;
        }

        $otpId = $this->issueEmailTwoFactorOtp($pdo, $adminId, (string)$admin['username'], strtolower((string)$admin['email']));
        if ($otpId === null) {
            Flash::set('Yeni doğrulama e-postası gönderilemedi.');
            header('Location: /yonetim/two-factor');
            exit;
        }

        $_SESSION['admin_2fa_pending']['otp_id'] = $otpId;
        $_SESSION['admin_2fa_pending']['sent_at'] = time();
        $_SESSION['admin_2fa_pending']['expires_at'] = time() + self::TWO_FACTOR_TTL_SECONDS;
        header('Location: /yonetim/two-factor?status=resent');
        exit;
    }

    public function revokeTrustedDevices(): void
    {
        $this->requirePost();
        $adminId = (int)($_SESSION['admin_id'] ?? 0);
        if ($adminId > 0) {
            $this->revokeAllTrustedDevicesForAdmin($this->getPDO(), $adminId);
            $this->clearTrustedDeviceCookie();
            AdminLog::write('info', 'Kayıtlı güvenilir cihazlar iptal edildi.', ['endpoint' => 'revokeTrustedDevices']);
        }
        header('Location: /yonetim/profile?status=devices_revoked');
        exit;
    }

    public function sso(): void
    {
        $app = strtolower(trim((string)($_GET['app'] ?? '')));
        $state = trim((string)($_GET['state'] ?? ''));
        $returnTo = AdminSsoService::sanitizeReturnPath((string)($_GET['return'] ?? '/'));

        if (!AdminSsoService::isConfigured() || !AdminSsoService::isValidApp($app) || !AdminSsoService::isValidState($state)) {
            Flash::set('Geçersiz veya yapılandırılmamış ekosistem giriş isteği.');
            header('Location: ' . (isset($_SESSION['admin_logged_in']) ? '/yonetim/dashboard' : '/yonetim'));
            exit;
        }

        if (!isset($_SESSION['admin_logged_in'])) {
            $_SESSION['sso_pending'] = [
                'app' => $app,
                'state' => $state,
                'return' => $returnTo,
                'created_at' => time(),
            ];
            header('Location: /yonetim');
            exit;
        }

        $this->redirectWithSsoTicket($app, $state, $returnTo);
    }

    public function ssoContinue(): void
    {
        $pending = $_SESSION['sso_pending'] ?? null;
        unset($_SESSION['sso_pending']);

        if (
            !is_array($pending) ||
            (time() - (int)($pending['created_at'] ?? 0)) > 600 ||
            !AdminSsoService::isValidApp((string)($pending['app'] ?? '')) ||
            !AdminSsoService::isValidState((string)($pending['state'] ?? ''))
        ) {
            header('Location: /yonetim/dashboard');
            exit;
        }

        $this->redirectWithSsoTicket(
            (string)$pending['app'],
            (string)$pending['state'],
            AdminSsoService::sanitizeReturnPath((string)($pending['return'] ?? '/'))
        );
    }

    public function ssoLogout(): void
    {
        $ticket = trim((string)($_GET['ticket'] ?? ''));
        $payload = AdminSsoService::verifyLogoutTicket($ticket);
        if ($payload === null) {
            header('Location: /yonetim');
            exit;
        }

        // G13: Single-use logout ticket jti replay guard.
        $jtiDir = sys_get_temp_dir() . '/fezadan_sso_logout_jti';
        if (!is_dir($jtiDir)) {
            @mkdir($jtiDir, 0700, true);
        }
        if (is_dir($jtiDir)) {
            $jtiFile = $jtiDir . '/' . hash('sha256', $payload['jti']);
            $fh = @fopen($jtiFile, 'x');
            if ($fh === false) {
                header('Location: /yonetim');
                exit;
            }
            @fwrite($fh, (string)$payload['exp']);
            @fclose($fh);
            // Opportunistic cleanup of expired markers (>5 min old).
            $existing = @glob($jtiDir . '/*');
            if (is_array($existing) && count($existing) > 50) {
                $cutoff = time() - 300;
                foreach ($existing as $path) {
                    if (@filemtime($path) < $cutoff) {
                        @unlink($path);
                    }
                }
            }
        }

        AdminEcosystemSync::revokeEcosystemSessions($payload['adminId']);

        if (isset($_SESSION['admin_logged_in']) && (int)($_SESSION['admin_id'] ?? 0) === $payload['adminId']) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $params = session_get_cookie_params();
                setcookie(
                    session_name(),
                    '',
                    time() - 42000,
                    $params['path'],
                    $params['domain'],
                    (bool)$params['secure'],
                    (bool)$params['httponly']
                );
            }
            session_destroy();
        }

        $origin = AdminSsoService::appOrigin($payload['app']);
        $target = $origin !== null ? ($origin . '/login?logged_out=1') : '/yonetim';
        header('Cache-Control: private, no-store');
        header('Referrer-Policy: no-referrer');
        header('Location: ' . $target, true, 303);
        exit;
    }

    private function redirectWithSsoTicket(string $app, string $state, string $returnTo): void
    {
        $adminId = (int)($_SESSION['admin_id'] ?? 0);
        $role = (string)($_SESSION['admin_role'] ?? 'viewer');
        if (!AdminSsoService::isAdminAllowed($adminId, $role)) {
            Flash::set('Bu ekosistem servisi yalnızca yetkili superadmin hesabına açıktır.');
            header('Location: /yonetim/dashboard');
            exit;
        }

        $origin = AdminSsoService::appOrigin($app);
        if ($origin === null || !AdminSsoService::isConfigured()) {
            Flash::set('Ekosistem SSO yapılandırması eksik.');
            header('Location: /yonetim/dashboard');
            exit;
        }

        $stmt = $this->getPDO()->prepare('SELECT id, username, email, role, password FROM admins WHERE id = ? LIMIT 1');
        $stmt->execute([$adminId]);
        $account = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$account || !AdminSsoService::isAdminAllowed((int)$account['id'], (string)($account['role'] ?? ''))) {
            Flash::set('Hesap yetkisi doğrulanamadı.');
            header('Location: /yonetim/dashboard');
            exit;
        }

        $email = strtolower(trim((string)($account['email'] ?? '')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Flash::set('Ekosisteme geçmeden önce profilinizde geçerli bir @fezadan.org e-posta adresi tanımlayın.');
            header('Location: /yonetim/profile');
            exit;
        }

        $credFp = self::credentialFingerprint((string)$account['password']);
        $ticket = AdminSsoService::issueLoginTicket(
            $app,
            (int)$account['id'],
            (string)$account['username'],
            $email,
            $credFp,
            $state,
            $returnTo
        );

        AdminLog::write('info', 'Ekosistem SSO bileti üretildi.', ['app' => $app, 'admin_id' => (int)$account['id']]);
        header('Cache-Control: private, no-store');
        header('Referrer-Policy: no-referrer');
        header('Location: ' . $origin . '/api/v1/sso/callback?ticket=' . rawurlencode($ticket), true, 303);
        exit;
    }
}
