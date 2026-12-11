<?php

trait AdminAuthAndLogs
{
    public function forgotPassword()
    {
        $this->view('admin/forgot-password');
    }

    public function resetMailPreview()
    {
        if (!isset($_SESSION['admin_logged_in'])) {
            header('Location: /yonetim');
            exit;
        }

        $mail = $this->buildAdminPasswordResetMail(str_repeat('a', 64));
        header('Content-Type: text/html; charset=utf-8');
        // CID images are embedded in the email; the browser preview uses a local asset.
        echo str_replace('cid:fezadan-logo', '/cdn/logo-light.png', $mail['body']);
        exit;
    }

    public function sendResetLink()
    {
        $this->requirePost();

        $email = trim((string)($_POST['email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            header('Location: /yonetim/forgot-password?status=invalid');
            exit;
        }
        $email = strtolower($email);
        if (!$this->adminRecoveryEmailIsAllowed($email)) {
            header('Location: /yonetim/forgot-password?status=domain');
            exit;
        }

        try {
            $requestId = $this->requestId();
            $pdo = $this->getPDO();
            $pdo->exec("DELETE FROM admin_password_resets WHERE created_at < NOW() - INTERVAL 1 DAY");
            $this->ensureAdminPasswordResetRateLimitTable($pdo);
            $resetIpHash = $this->adminRateLimitHash($_SERVER['REMOTE_ADDR'] ?? 'unknown', 'admin_password_reset_ip');
            $pdo->prepare("DELETE FROM admin_password_reset_rate_limits WHERE attempt_time < NOW() - INTERVAL 1 DAY")->execute();
            $rateStmt = $pdo->prepare(
                "SELECT COUNT(*) FROM admin_password_reset_rate_limits
                 WHERE ip_hash = ? AND attempt_time > NOW() - INTERVAL 15 MINUTE"
            );
            $rateStmt->execute([$resetIpHash]);
            if ((int)$rateStmt->fetchColumn() >= 5) {
                AdminLog::write('warning', 'Şifre sıfırlama IP rate limit tetiklendi.', [
                    'endpoint' => 'sendResetLink',
                    'request_id' => $requestId,
                    'ip_hash' => $resetIpHash,
                ]);
                header('Location: /yonetim/forgot-password?status=rate_limited');
                exit;
            }
            $pdo->prepare("INSERT INTO admin_password_reset_rate_limits (ip_hash, attempt_time) VALUES (?, NOW())")
                ->execute([$resetIpHash]);

            $stmt = $pdo->prepare("SELECT id, email FROM admins WHERE email = ? LIMIT 1");
            $stmt->execute([$email]);
            $admin = $stmt->fetch(\PDO::FETCH_ASSOC);

            if ($admin) {
                $recentStmt = $pdo->prepare(
                    "SELECT COUNT(*) FROM admin_password_resets
                     WHERE admin_id = ? AND created_at >= NOW() - INTERVAL 2 MINUTE"
                );
                $recentStmt->execute([(int)$admin['id']]);
                $recentCount = (int)$recentStmt->fetchColumn();

                if ($recentCount === 0) {
                    $rawToken = $this->createPasswordResetToken($pdo, (int)$admin['id']);

                    if (!$this->sendAdminPasswordResetMail((string)$admin['email'], $rawToken)) {
                        AdminLog::write('error', 'Şifre sıfırlama e-postası gönderilemedi.', [
                            'endpoint' => 'sendResetLink',
                            'request_id' => $requestId,
                            'admin_id' => (int)$admin['id'],
                        ]);
                        error_log('Admin password reset mail could not be sent admin_id=' . (int)$admin['id'] . ' request_id=' . $requestId);
                        header('Location: /yonetim/forgot-password?status=mail_error');
                        exit;
                    }
                }
            }

            header('Location: /yonetim/forgot-password?status=sent');
            exit;
        } catch (\PDOException $e) {
            throw new \Exception("Şifre Sıfırlama Hatası: " . $e->getMessage(), 0, $e);
        }
    }

    /** Single-use, 15-minute token; replaces any earlier one for the account. */
    private function createPasswordResetToken(\PDO $pdo, int $adminId): string
    {
        $rawToken = bin2hex(random_bytes(32));
        $pdo->prepare("DELETE FROM admin_password_resets WHERE admin_id = ?")->execute([$adminId]);
        $pdo->prepare("INSERT INTO admin_password_resets (admin_id, token_hash, expires_at) VALUES (?, ?, ?)")
            ->execute([$adminId, hash('sha256', $rawToken), date('Y-m-d H:i:s', time() + 900)]);
        return $rawToken;
    }

    private function adminResetUrl(string $token): string
    {
        $base = defined('SITE_URL') ? rtrim(SITE_URL, '/') : 'https://fezadan.org';
        return $base . '/yonetim/reset-password?token=' . rawurlencode($token);
    }

    private function ensureAdminPasswordResetRateLimitTable(\PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `admin_password_reset_rate_limits` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `ip_hash` varchar(64) NOT NULL,
            `attempt_time` timestamp NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`id`),
            KEY `idx_admin_password_reset_rate_ip` (`ip_hash`),
            KEY `idx_admin_password_reset_rate_time` (`attempt_time`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public function resetPassword()
    {
        $token = (string)($_GET['token'] ?? '');
        $valid = false;

        if (preg_match('/\A[a-f0-9]{64}\z/i', $token)) {
            try {
                $pdo = $this->getPDO();
                $pdo->exec("DELETE FROM admin_password_resets WHERE created_at < NOW() - INTERVAL 1 DAY");

                $stmt = $pdo->prepare(
                    "SELECT id FROM admin_password_resets
                     WHERE token_hash = ? AND expires_at > ?
                     LIMIT 1"
                );
                $stmt->execute([hash('sha256', $token), date('Y-m-d H:i:s')]);
                $valid = (bool)$stmt->fetchColumn();
            } catch (\PDOException $e) {
                throw new \Exception("Şifre Sıfırlama Hatası: " . $e->getMessage(), 0, $e);
            }
        }

        $this->view('admin/reset-password', [
            'token' => $token,
            'valid' => $valid,
        ]);
    }

    public function updateResetPassword()
    {
        $this->requirePost();

        $token = (string)($_POST['token'] ?? '');
        $newPass = (string)($_POST['new_password'] ?? '');
        $confirmPass = (string)($_POST['confirm_password'] ?? '');

        if (!preg_match('/\A[a-f0-9]{64}\z/i', $token)) {
            header('Location: /yonetim/reset-password?status=invalid');
            exit;
        }

        try {
            $pdo = $this->getPDO();
            $pdo->exec("DELETE FROM admin_password_resets WHERE created_at < NOW() - INTERVAL 1 DAY");

            $pdo->beginTransaction();
            $stmt = $pdo->prepare(
                "SELECT id, admin_id FROM admin_password_resets
                 WHERE token_hash = ? AND expires_at > ?
                 LIMIT 1
                 FOR UPDATE"
            );
            $stmt->execute([hash('sha256', $token), date('Y-m-d H:i:s')]);
            $reset = $stmt->fetch(\PDO::FETCH_ASSOC);

            if (!$reset) {
                $pdo->rollBack();
                header('Location: /yonetim/reset-password?status=invalid');
                exit;
            }

            if ($newPass !== $confirmPass) {
                $pdo->rollBack();
                header('Location: /yonetim/reset-password?token=' . rawurlencode($token) . '&status=mismatch');
                exit;
            }

            if (!$this->adminPasswordIsStrong($newPass)) {
                $pdo->rollBack();
                header('Location: /yonetim/reset-password?token=' . rawurlencode($token) . '&status=weak');
                exit;
            }

            $adminId = (int)$reset['admin_id'];
            $hashedPass = password_hash($newPass, PASSWORD_DEFAULT);

            $pdo->prepare("UPDATE admins SET password = ? WHERE id = ?")
                ->execute([$hashedPass, $adminId]);
            // Otherwise a lockout from the forgotten password rejects the new one for 3 hours.
            $userStmt = $pdo->prepare("SELECT username, email FROM admins WHERE id = ?");
            $userStmt->execute([$adminId]);
            $resetUser = $userStmt->fetch(\PDO::FETCH_ASSOC);
            $this->clearLoginAttempts($pdo, (string)($resetUser['username'] ?? ''));
            $pdo->prepare("DELETE FROM admin_password_resets WHERE admin_id = ?")
                ->execute([$adminId]);
            $this->revokeAllTrustedDevicesForAdmin($pdo, $adminId);
            $pdo->commit();

            \App\Services\AdminEcosystemSync::syncAdmin(
                $adminId,
                (string)($resetUser['username'] ?? ''),
                isset($resetUser['email']) ? (string)$resetUser['email'] : null,
                self::credentialFingerprint($hashedPass),
                true
            );

            header('Location: /yonetim?reset=success');
            exit;
        } catch (\PDOException $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw new \Exception("Şifre Sıfırlama Hatası: " . $e->getMessage(), 0, $e);
        }
    }

    public function admins()
    {
        $this->requireRole(['superadmin']);

        try {
            $pdo = $this->getPDO();
            $stmt = $pdo->query(
                "SELECT a.id, a.username, a.name, a.email, a.role, a.last_login,
                        COUNT(pk.id) AS passkey_count
                 FROM admins a
                 LEFT JOIN admin_passkeys pk ON pk.admin_id = a.id
                 GROUP BY a.id, a.username, a.name, a.email, a.role, a.last_login
                 ORDER BY
                    CASE a.role
                        WHEN 'superadmin' THEN 1
                        WHEN 'editor' THEN 2
                        WHEN 'viewer' THEN 3
                        ELSE 4
                    END,
                    a.username ASC"
            );

            $admins = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            // Same window and hash as login(); 10 or more means the account is locked out.
            $failedByUser = $pdo->query(
                "SELECT username_hash, COUNT(*) FROM login_attempts
                 WHERE username_hash IS NOT NULL AND attempt_time > NOW() - INTERVAL 3 HOUR
                 GROUP BY username_hash"
            )->fetchAll(\PDO::FETCH_KEY_PAIR);
            foreach ($admins as &$admin) {
                $admin['failed_logins'] = (int)($failedByUser[$this->adminRateLimitHash((string)$admin['username'], 'admin_login_username')] ?? 0);
            }
            unset($admin);
            $resetLink = $_SESSION['admin_reset_link'] ?? null;
            unset($_SESSION['admin_reset_link']);

            $this->view('admin/admins', [
                'admins' => $admins,
                'resetLink' => $resetLink,
            ]);
        } catch (\PDOException $e) {
            throw new \Exception("Kullanıcı Yönetimi Hatası: " . $e->getMessage(), 0, $e);
        }
    }

    public function storeAdmin()
    {
        $this->requirePost();
        $this->requireRole(['superadmin']);

        $username = trim((string)($_POST['username'] ?? ''));
        $name = trim((string)($_POST['name'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $password = (string)($_POST['password'] ?? '');
        $confirmPassword = (string)($_POST['confirm_password'] ?? '');
        $role = (string)($_POST['role'] ?? 'editor');

        $redirect = '/yonetim/admins';

        if (!preg_match('/\A[a-zA-Z0-9._-]{3,64}\z/', $username)) {
            Flash::set('Kullanıcı adı 3-64 karakter olmalı; yalnız harf, rakam, nokta, tire ve alt çizgi kullanılabilir.');
            header('Location: ' . $redirect . '?status=invalid');
            exit;
        }

        if ($name === '' || mb_strlen($name, 'UTF-8') > 150) {
            Flash::set('Ad alanı zorunludur ve 150 karakteri geçemez.');
            header('Location: ' . $redirect . '?status=invalid');
            exit;
        }

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Flash::set('Geçerli bir e-posta adresi girin.');
            header('Location: ' . $redirect . '?status=invalid_email');
            exit;
        }

        if (!$this->adminRecoveryEmailIsAllowed($email)) {
            Flash::set('Yalnızca @fezadan.org e-posta adresine izin verilir.');
            header('Location: ' . $redirect . '?status=email_domain');
            exit;
        }

        if (!in_array($role, ['editor', 'viewer'], true)) {
            Flash::set('Bu ekrandan yalnızca editor veya viewer rolü oluşturulabilir.');
            header('Location: ' . $redirect . '?status=invalid_role');
            exit;
        }

        if ($password !== $confirmPassword) {
            Flash::set('Şifreler eşleşmiyor.');
            header('Location: ' . $redirect . '?status=mismatch');
            exit;
        }

        if (!$this->adminPasswordIsStrong($password)) {
            Flash::set('Şifre zayıf. En az 12 karakter olmalı, harf ve rakam içermeli.');
            header('Location: ' . $redirect . '?status=weak');
            exit;
        }

        try {
            $pdo = $this->getPDO();

            $usernameCheck = $pdo->prepare("SELECT id FROM admins WHERE username = ? LIMIT 1");
            $usernameCheck->execute([$username]);
            if ($usernameCheck->fetchColumn()) {
                Flash::set('Bu kullanıcı adı zaten kullanılıyor.');
                header('Location: ' . $redirect . '?status=duplicate_username');
                exit;
            }

            $emailCheck = $pdo->prepare("SELECT id FROM admins WHERE email = ? LIMIT 1");
            $emailCheck->execute([$email]);
            if ($emailCheck->fetchColumn()) {
                Flash::set('Bu e-posta adresi zaten kullanılıyor.');
                header('Location: ' . $redirect . '?status=duplicate_email');
                exit;
            }

            $stmt = $pdo->prepare(
                "INSERT INTO admins (username, password, name, email, role)
                 VALUES (?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $username,
                password_hash($password, PASSWORD_DEFAULT),
                $name,
                $email,
                $role,
            ]);

            AdminLog::write('info', 'Kullanıcı oluşturuldu.', ['endpoint' => 'storeAdmin', 'target' => $username, 'role' => $role]);
            Flash::set('Kullanıcı başarıyla oluşturuldu.');
            header('Location: ' . $redirect . '?status=success');
            exit;
        } catch (\PDOException $e) {
            throw new \Exception("Kullanıcı Oluşturma Hatası: " . $e->getMessage(), 0, $e);
        }
    }

    /**
     * The account a superadmin action targets. $changeable: deleting and role changes are only
     * for editor/viewer accounts, so one compromised superadmin session can't remove the other.
     */
    private function managedAdminOrFail(bool $changeable = false): array
    {
        $stmt = $this->getPDO()->prepare("SELECT id, username, role FROM admins WHERE id = ?");
        $stmt->execute([(int)($_POST['id'] ?? 0)]);
        $admin = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$admin) {
            Flash::set('Kullanıcı bulunamadı.');
            header('Location: /yonetim/admins?status=not_found');
            exit;
        }
        if ($changeable && $admin['role'] === 'superadmin') {
            Flash::set('Superadmin hesapları bu ekrandan silinemez ve rolleri değiştirilemez.');
            header('Location: /yonetim/admins?status=forbidden');
            exit;
        }
        return $admin;
    }

    public function unlockAdmin()
    {
        $this->requirePost();
        $this->requireRole(['superadmin']);
        $admin = $this->managedAdminOrFail();
        $this->clearLoginAttempts($this->getPDO(), (string)$admin['username'], false);
        AdminLog::write('info', 'Giriş kilidi açıldı.', ['endpoint' => 'unlockAdmin', 'target' => $admin['username']]);
        Flash::set($admin['username'] . ' için başarısız giriş denemeleri temizlendi.');
        header('Location: /yonetim/admins?status=unlocked');
        exit;
    }

    /** Shown once on screen, so recovery doesn't depend on mail delivery; the superadmin never learns the password. */
    public function adminResetLink()
    {
        $this->requirePost();
        $this->requireRole(['superadmin']);
        $admin = $this->managedAdminOrFail();
        $token = $this->createPasswordResetToken($this->getPDO(), (int)$admin['id']);
        $_SESSION['admin_reset_link'] = ['username' => $admin['username'], 'url' => $this->adminResetUrl($token)];
        AdminLog::write('warning', 'Şifre sıfırlama linki oluşturuldu.', ['endpoint' => 'adminResetLink', 'target' => $admin['username']]);
        header('Location: /yonetim/admins?status=reset_link');
        exit;
    }

    public function updateAdminRole()
    {
        $this->requirePost();
        $this->requireRole(['superadmin']);
        $admin = $this->managedAdminOrFail(true);
        $role = (string)($_POST['role'] ?? '');
        if (!in_array($role, ['editor', 'viewer'], true)) {
            Flash::set('Geçersiz rol.');
            header('Location: /yonetim/admins?status=invalid_role');
            exit;
        }
        $this->getPDO()->prepare("UPDATE admins SET role = ? WHERE id = ?")->execute([$role, (int)$admin['id']]);
        \App\Services\AdminEcosystemSync::disableAdmin((int)$admin['id']);
        AdminLog::write('warning', 'Kullanıcı rolü değiştirildi.', ['endpoint' => 'updateAdminRole', 'target' => $admin['username'], 'from' => $admin['role'], 'to' => $role]);
        Flash::set($admin['username'] . ' artık ' . $role . '.');
        header('Location: /yonetim/admins?status=role_updated');
        exit;
    }

    /** Passkeys and reset tokens go with the account (FK cascade); a linked author profile stays. */
    public function deleteAdmin()
    {
        $this->requirePost();
        $this->requireRole(['superadmin']);
        $admin = $this->managedAdminOrFail(true);
        if (trim((string)($_POST['confirm_username'] ?? '')) !== $admin['username']) {
            Flash::set('Silmek için kullanıcı adını aynen yazın.');
            header('Location: /yonetim/admins?status=confirm_mismatch');
            exit;
        }
        $this->getPDO()->prepare("DELETE FROM admins WHERE id = ?")->execute([(int)$admin['id']]);
        $this->revokeAllTrustedDevicesForAdmin($this->getPDO(), (int)$admin['id']);
        \App\Services\AdminEcosystemSync::disableAdmin((int)$admin['id']);
        AdminLog::write('warning', 'Kullanıcı silindi.', ['endpoint' => 'deleteAdmin', 'target' => $admin['username'], 'role' => $admin['role']]);
        Flash::set($admin['username'] . ' silindi; açık oturumu bir sonraki isteğinde kapanır.');
        header('Location: /yonetim/admins?status=deleted');
        exit;
    }

    public function profile()
    {
        if (!isset($_SESSION['admin_logged_in'])) {
            header('Location: /yonetim');
            exit;
        }

        try {
            $pdo = $this->getPDO();
            $stmt = $pdo->prepare("SELECT id, username, name, email, author_id FROM admins WHERE id = ? LIMIT 1");
            $stmt->execute([(int)($_SESSION['admin_id'] ?? 0)]);
            $admin = $stmt->fetch(\PDO::FETCH_ASSOC);

            if (!$admin) {
                header('Location: /yonetim');
                exit;
            }

            $authors = $pdo->query("SELECT id, name, slug FROM authors ORDER BY name ASC")->fetchAll(\PDO::FETCH_ASSOC);

            $linkedAuthor = null;
            if ($admin['author_id']) {
                $aStmt = $pdo->prepare("SELECT id, name, bio, image_url FROM authors WHERE id = ? LIMIT 1");
                $aStmt->execute([(int)$admin['author_id']]);
                $linkedAuthor = $aStmt->fetch(\PDO::FETCH_ASSOC);
            }

            $this->view('admin/profile', [
                'admin' => $admin,
                'authors' => $authors,
                'linkedAuthor' => $linkedAuthor,
                'trustedDevices' => $this->listTrustedDevices($pdo, (int)$admin['id']),
            ]);
        } catch (\PDOException $e) {
            throw new \Exception("Profil Hatası: " . $e->getMessage(), 0, $e);
        }
    }

    public function updateProfile()
    {
        $this->requirePost();

        $username   = trim((string)($_POST['username'] ?? ''));
        $name       = trim((string)($_POST['name'] ?? ''));
        $emailInput = trim((string)($_POST['email'] ?? ''));
        $bio        = trim((string)($_POST['bio'] ?? ''));
        $imageUrl   = trim((string)($_POST['image_url'] ?? ''));
        $authorId   = isset($_POST['author_id']) ? (int)$_POST['author_id'] : null;
        $adminId    = (int)($_SESSION['admin_id'] ?? 0);

        try {
            $pdo = $this->getPDO();
            $stmt = $pdo->prepare("SELECT * FROM admins WHERE id = ? LIMIT 1");
            $stmt->execute([$adminId]);
            $user = $stmt->fetch(\PDO::FETCH_ASSOC);

            if (!$user) {
                header('Location: /yonetim');
                exit;
            }

            // Username validation
            if (!preg_match('/\A[a-zA-Z0-9._-]{3,64}\z/', $username) || str_contains($username, '..')) {
                header('Location: /yonetim/profile?status=invalid_username');
                exit;
            }

            $usernameCheck = $pdo->prepare("SELECT id FROM admins WHERE username = ? AND id <> ? LIMIT 1");
            $usernameCheck->execute([$username, $user['id']]);
            if ($usernameCheck->fetchColumn()) {
                header('Location: /yonetim/profile?status=duplicate_username');
                exit;
            }

            // Name validation
            if ($name === '' || mb_strlen($name, 'UTF-8') > 150) {
                header('Location: /yonetim/profile?status=invalid_name');
                exit;
            }

            // Email validation
            $email = $emailInput !== '' ? strtolower($emailInput) : null;
            if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                header('Location: /yonetim/profile?status=invalid_email');
                exit;
            }
            if ($email !== null && !$this->adminRecoveryEmailIsAllowed($email)) {
                header('Location: /yonetim/profile?status=email_domain');
                exit;
            }
            if ($email !== null) {
                $emailCheck = $pdo->prepare("SELECT id FROM admins WHERE email = ? AND id <> ? LIMIT 1");
                $emailCheck->execute([$email, $user['id']]);
                if ($emailCheck->fetchColumn()) {
                    header('Location: /yonetim/profile?status=duplicate_email');
                    exit;
                }
            }

            // Author linkage validation
            if ($authorId && $authorId > 0) {
                $authorCheck = $pdo->prepare("SELECT id FROM authors WHERE id = ? LIMIT 1");
                $authorCheck->execute([$authorId]);
                if (!$authorCheck->fetchColumn()) {
                    $authorId = $user['author_id'] ?? null;
                }
            }

            // Bio validation
            if ($bio !== '' && mb_strlen($bio, 'UTF-8') > 2000) {
                header('Location: /yonetim/profile?status=invalid_bio');
                exit;
            }

            // Image URL validation
            if ($imageUrl !== '' && !filter_var($imageUrl, FILTER_VALIDATE_URL)) {
                header('Location: /yonetim/profile?status=invalid_image');
                exit;
            }

            // Update admins table
            $pdo->prepare("UPDATE admins SET username = ?, name = ?, email = ?, author_id = ? WHERE id = ?")
                ->execute([$username, $name, $email, $authorId, $user['id']]);

            // Update linked author bio/image if author is linked
            if ($authorId && $authorId > 0) {
                $fields = [];
                $params = [];
                if ($bio !== '') {
                    $fields[] = 'bio = ?';
                    $params[] = $bio;
                }
                if ($imageUrl !== '') {
                    $fields[] = 'image_url = ?';
                    $params[] = $imageUrl;
                }
                if (!empty($fields)) {
                    $params[] = $authorId;
                    $pdo->prepare("UPDATE authors SET " . implode(', ', $fields) . " WHERE id = ?")->execute($params);
                }
            }

            // Refresh session
            $_SESSION['admin_user'] = $username;
            $_SESSION['admin_name'] = $name;

            if ($email !== ($user['email'] ?? '')) {
                $pdo->prepare("DELETE FROM admin_password_resets WHERE admin_id = ?")
                    ->execute([$user['id']]);
            }

            \App\Services\AdminEcosystemSync::syncAdmin(
                (int)$user['id'],
                $username,
                $email,
                self::credentialFingerprint((string)$user['password']),
                false
            );

            AdminLog::write('info', 'Profil güncellendi.', ['endpoint' => 'updateProfile', 'email_changed' => $email !== ($user['email'] ?? '')]);
            header('Location: /yonetim/profile?status=profile_success');
            exit;
        } catch (\PDOException $e) {
            throw new \Exception("Profil Güncelleme Hatası: " . $e->getMessage(), 0, $e);
        }
    }

    public function logs()
    {
        // Crash entries carry file paths, SQL errors and traces.
        $this->requireRole(['superadmin']);
        $filters = [
            'level' => $_GET['level'] ?? '',
            'endpoint' => $_GET['endpoint'] ?? '',
            'q' => $_GET['q'] ?? '',
        ];
        $this->view('admin/logs', [
            'logs' => AdminLog::recent(150, $filters),
            'filters' => $filters,
        ]);
    }

    public function updatePassword()
    {
        $this->requirePost();

        $old_pass     = (string)($_POST['old_password'] ?? '');
        $new_pass     = (string)($_POST['new_password'] ?? '');
        $confirm_pass = (string)($_POST['confirm_password'] ?? '');
        $emailInput   = trim((string)($_POST['email'] ?? ''));
        $adminId      = (int)($_SESSION['admin_id'] ?? 0);

        try {
            $pdo = $this->getPDO();
            $stmt = $pdo->prepare("SELECT * FROM admins WHERE id = ? LIMIT 1");
            $stmt->execute([$adminId]);
            $user = $stmt->fetch(\PDO::FETCH_ASSOC);

            if (!$user || !password_verify($old_pass, $user['password'])) {
                header('Location: /yonetim/profile?status=wrong_pass');
                exit;
            }

            $email = $emailInput !== '' ? strtolower($emailInput) : null;
            if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                header('Location: /yonetim/profile?status=invalid_email');
                exit;
            }
            if ($email !== null && !$this->adminRecoveryEmailIsAllowed($email)) {
                header('Location: /yonetim/profile?status=email_domain');
                exit;
            }

            if ($email !== null) {
                $emailCheck = $pdo->prepare("SELECT id FROM admins WHERE email = ? AND id <> ? LIMIT 1");
                $emailCheck->execute([$email, $user['id']]);
                if ($emailCheck->fetchColumn()) {
                    header('Location: /yonetim/profile?status=duplicate_email');
                    exit;
                }
            }

            $wantsPasswordChange = ($new_pass !== '' || $confirm_pass !== '');
            if ($wantsPasswordChange) {
                if ($new_pass !== $confirm_pass) {
                    header('Location: /yonetim/profile?status=mismatch');
                    exit;
                }

                if (!$this->adminPasswordIsStrong((string)$new_pass)) {
                    header('Location: /yonetim/profile?status=weak');
                    exit;
                }
            }

            $fields = [];
            $params = [];
            if ($email !== null) {
                $fields[] = 'email = ?';
                $params[] = $email;
            }

            $newPasswordHash = null;
            if ($wantsPasswordChange) {
                $newPasswordHash = password_hash((string)$new_pass, PASSWORD_DEFAULT);
                $fields[] = 'password = ?';
                $params[] = $newPasswordHash;
            }

            if (empty($fields)) {
                header('Location: /yonetim/profile?status=success');
                exit;
            }

            $params[] = $user['id'];
            $sql = 'UPDATE admins SET ' . implode(', ', $fields) . ' WHERE id = ?';
            $pdo->prepare($sql)->execute($params);

            if ($wantsPasswordChange || ($email ?? '') !== ($user['email'] ?? '')) {
                $pdo->prepare("DELETE FROM admin_password_resets WHERE admin_id = ?")
                    ->execute([$user['id']]);
            }
            if ($newPasswordHash !== null) {
                // Keep this session; every other session, trusted device and ecosystem session ends.
                $newCredFp = self::credentialFingerprint($newPasswordHash);
                $_SESSION['admin_credential'] = $newCredFp;
                $this->revokeAllTrustedDevicesForAdmin($pdo, (int)$user['id']);
                $this->clearTrustedDeviceCookie();
                \App\Services\AdminEcosystemSync::syncAdmin(
                    (int)$user['id'],
                    (string)$user['username'],
                    $email ?? (isset($user['email']) ? (string)$user['email'] : null),
                    $newCredFp,
                    true
                );
                AdminLog::write('info', 'Kullanıcı kendi şifresini değiştirdi.', ['endpoint' => 'updatePassword']);
            } elseif ($email !== null) {
                \App\Services\AdminEcosystemSync::syncAdmin(
                    (int)$user['id'],
                    (string)$user['username'],
                    $email,
                    self::credentialFingerprint((string)$user['password']),
                    false
                );
            }

            header('Location: /yonetim/profile?status=success');
            exit;
        }
        catch (\PDOException $e) {
            throw new \Exception("Güncelleme Hatası: " . $e->getMessage(), 0, $e);
        }
    }

    private function adminPasswordIsStrong(string $password): bool
    {
        return mb_strlen($password, 'UTF-8') >= 12
            && preg_match('/[A-Za-z]/', $password)
            && preg_match('/\d/', $password);
    }

    private function adminRecoveryEmailIsAllowed(string $email): bool
    {
        $domain = strtolower((string)substr(strrchr($email, '@') ?: '', 1));
        return $domain === 'fezadan.org';
    }

    private function buildAdminPasswordResetMail(string $token): array
    {
        $base = defined('SITE_URL') ? rtrim(SITE_URL, '/') : 'https://fezadan.org';
        $link = $this->adminResetUrl($token);
        $subjectText = 'FEZADAN Yönetim Şifre Sıfırlama';
        $subject = '=?UTF-8?B?' . base64_encode($subjectText) . '?=';

        $linkHtml = htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $homeHtml = htmlspecialchars($base, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        ob_start();
        require ROOT . '/app/Views/admin/emails/password-reset.php';
        $body = (string)ob_get_clean();

        $text = "FEZADAN yönetim hesabınız için şifre sıfırlama isteği aldık.\n\n"
            . "Yeni şifrenizi belirlemek için bu bağlantıyı 15 dakika içinde açın:\n" . $link . "\n\n"
            . "Bağlantı yalnızca bir kez kullanılabilir.\n\n"
            . "Bu isteği siz yapmadıysanız e-postayı yok sayabilirsiniz.\n"
            . "Bağlantıyı kullanmadığınız sürece şifreniz değişmez.\n"
            . "Sıfırlama bağlantısını kimseyle paylaşmayın.\n";

        // No remote images, webfonts or trackers. Keep a readable plain-text part.
        $logo = file_get_contents(ROOT . '/public_html/cdn/logo-light.png');
        if ($logo === false) {
            throw new \RuntimeException('Şifre sıfırlama e-postasının yerel logosu okunamadı.');
        }
        $alternative = 'fezadan-alt-' . bin2hex(random_bytes(16));
        $related = 'fezadan-related-' . bin2hex(random_bytes(16));
        $message = '--' . $alternative . "\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text), 76, "\r\n")
            . '--' . $alternative . "\r\n"
            . 'Content-Type: multipart/related; boundary="' . $related . '"; type="text/html"' . "\r\n\r\n"
            . '--' . $related . "\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($body), 76, "\r\n")
            . '--' . $related . "\r\n"
            . "Content-Type: image/png\r\nContent-Transfer-Encoding: base64\r\n"
            . "Content-ID: <fezadan-logo>\r\nContent-Disposition: inline; filename=\"fezadan.png\"\r\n\r\n"
            . chunk_split(base64_encode($logo), 76, "\r\n")
            . '--' . $related . "--\r\n"
            . '--' . $alternative . "--\r\n";

        $headers = [
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $alternative . '"',
            'From: FEZADAN <info@fezadan.org>',
            'Reply-To: info@fezadan.org',
            'X-Mailer: PHP/' . phpversion(),
        ];

        return [
            'subject_text' => $subjectText,
            'subject' => $subject,
            'body' => $body,
            'text' => $text,
            'message' => $message,
            'headers' => $headers,
            'link' => $link,
        ];
    }

    private function sendAdminPasswordResetMail(string $email, string $token): bool
    {
        $mail = $this->buildAdminPasswordResetMail($token);
        $sent = @mail($email, $mail['subject'], $mail['message'], implode("\r\n", $mail['headers']));
        if (!$sent) {
            error_log('Admin password reset mail() returned false for domain=' . (string)substr(strrchr($email, '@') ?: '', 1));
        }
        return $sent;
    }

}
