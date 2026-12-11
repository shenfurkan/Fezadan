<?php
/** @var string $codeHtml Escaped 6-digit login code */
/** @var string $usernameHtml Escaped username */
/** @var string $deviceHtml Escaped device/browser summary */
/** @var string $homeHtml Escaped site URL */
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>FEZADAN giriş doğrulama kodu</title>
    <style>
        @media screen and (max-width: 480px) {
            .mail-outer { padding: 20px 12px !important; }
            .mail-padding { padding: 24px 20px !important; }
            .mail-heading { font-size: 25px !important; }
        }
    </style>
</head>
<body style="margin:0;padding:0;background-color:#f5f5f5;color:#202020;font-family:Arial,Helvetica,sans-serif;">
    <div style="display:none;font-size:1px;line-height:1px;color:#f5f5f5;max-height:0;max-width:0;overflow:hidden;mso-hide:all;">FEZADAN giriş doğrulama kodunuz: <?= $codeHtml ?> (10 dakika geçerli).</div>
    <table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="background-color:#f5f5f5;">
        <tr>
            <td class="mail-outer" align="center" style="padding:40px 16px;">
                <!--[if mso]><table role="presentation" width="520" border="0" cellpadding="0" cellspacing="0"><tr><td><![endif]-->
                <table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="max-width:520px;background-color:#ffffff;border:1px solid #e4e4e4;border-radius:8px;">
                    <tr>
                        <td class="mail-padding" style="padding:32px;">
                            <table role="presentation" border="0" cellpadding="0" cellspacing="0">
                                <tr>
                                    <td width="44" style="vertical-align:middle;"><img src="cid:fezadan-logo" width="44" height="24" alt="" style="display:block;border:0;"></td>
                                    <td style="padding-left:12px;vertical-align:middle;font-size:16px;line-height:24px;font-weight:bold;letter-spacing:0.06em;color:#202020;">FEZADAN</td>
                                </tr>
                            </table>
                            <p style="margin:32px 0 10px;font-size:13px;line-height:20px;color:#656565;">Yönetim ve Ekosistem Girişi · <?= $usernameHtml ?></p>
                            <h1 class="mail-heading" style="margin:0 0 16px;font-size:28px;line-height:1.2;letter-spacing:-0.02em;font-weight:bold;color:#202020;">Doğrulama kodunuz</h1>
                            <p style="margin:0;font-size:15px;line-height:24px;color:#656565;">Şifreli girişinizi tamamlamak için aşağıdaki 6 haneli tek kullanımlık kodu ekrana girin:</p>
                            <table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="margin:24px 0;">
                                <tr>
                                    <td align="center" style="background-color:#fafafa;border:1px solid #d4d4d4;border-radius:6px;padding:18px 16px;font-family:'Courier New',Courier,monospace;font-size:32px;font-weight:bold;letter-spacing:0.28em;color:#202020;">
                                        <?= $codeHtml ?>
                                    </td>
                                </tr>
                            </table>
                            <p style="margin:0;font-size:13px;line-height:21px;color:#656565;">Bu kod <strong style="color:#202020;">10 dakika</strong> geçerlidir ve yalnızca bir kez kullanılabilir.</p>
                            <?php if ($deviceHtml !== ''): ?>
                                <p style="margin:14px 0 0;font-size:12px;line-height:20px;color:#656565;">İstek bilgisi: <?= $deviceHtml ?></p>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <td class="mail-padding" style="padding:24px 32px;border-top:1px solid #e4e4e4;background-color:#fafafa;border-radius:0 0 8px 8px;">
                            <p style="margin:0 0 6px;font-size:13px;line-height:21px;font-weight:bold;color:#202020;">Bu girişi siz yapmadınız mı?</p>
                            <p style="margin:0;font-size:13px;line-height:21px;color:#656565;">Kodu kimseyle paylaşmayın ve yönetim hesabınızın şifresini derhal değiştirin.</p>
                        </td>
                    </tr>
                </table>
                <!--[if mso]></td></tr></table><![endif]-->
                <p style="margin:20px 0 0;font-size:12px;line-height:20px;color:#656565;"><a href="<?= $homeHtml ?>" target="_blank" rel="noopener noreferrer" style="color:#656565;text-decoration:underline;">fezadan.org</a> · Yönetim paneli</p>
            </td>
        </tr>
    </table>
</body>
</html>
