<?php
if (PHP_SAPI !== 'cli' && strcasecmp((string)realpath($_SERVER['SCRIPT_FILENAME'] ?? ''), (string)realpath(__FILE__)) === 0) {
    http_response_code(403);
    exit('Acceso directo no permitido.');
}

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/lib/PHPMailer/Exception.php';
require_once __DIR__ . '/lib/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/lib/PHPMailer/SMTP.php';

function sendVerificationEmail(array $mailCfg, string $toEmail, string $toName, string $rawToken): array {
    if (!isMailConfigured($mailCfg)) {
        return ['ok' => false, 'msg' => 'El servicio de correo SMTP no está configurado.'];
    }

    $appUrl = rtrim((string)$mailCfg['app_url'], '/');
    $verifyUrl = $appUrl . '/verificar_correo.php?token=' . urlencode($rawToken);

    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = (string)$mailCfg['smtp_host'];
        $mail->SMTPAuth   = true;
        $mail->Username   = (string)$mailCfg['smtp_user'];
        $mail->Password   = (string)$mailCfg['smtp_pass'];
        $enc              = strtolower((string)($mailCfg['smtp_encryption'] ?? 'tls'));
        $mail->SMTPSecure = $enc === 'ssl' ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = (int)($mailCfg['smtp_port'] ?? ($enc === 'ssl' ? 465 : 587));
        $mail->CharSet    = 'UTF-8';
        $mail->Timeout    = 15;

        $fromName = (string)($mailCfg['from_name'] ?? 'Sistema de Gestión de Compras');
        $mail->setFrom((string)$mailCfg['from_email'], $fromName);
        $mail->addAddress($toEmail, $toName);

        $safeName = htmlspecialchars($toName, ENT_QUOTES, 'UTF-8');
        $safeUrl  = htmlspecialchars($verifyUrl, ENT_QUOTES, 'UTF-8');

        $mail->isHTML(true);
        $mail->Subject = 'Verifica tu correo electrónico — Sistema de Gestión de Compras';
        $mail->Body = '
            <div style="font-family:Arial,sans-serif;max-width:560px;margin:0 auto;color:#222;">
              <h2 style="color:#0a2a6b;">Verificación de correo electrónico</h2>
              <p>Hola <strong>' . $safeName . '</strong>,</p>
              <p>Gracias por registrarte en el <strong>Sistema de Gestión de Compras</strong>. Para activar tu cuenta con rol <strong>Consulta</strong>, haz clic en el siguiente enlace:</p>
              <p style="margin:24px 0;">
                <a href="' . $safeUrl . '" style="background:#0a2a6b;color:#fff;padding:12px 20px;text-decoration:none;border-radius:6px;font-weight:bold;display:inline-block;">
                  Verificar mi correo
                </a>
              </p>
              <p style="font-size:13px;color:#555;">Si el botón no funciona, copia y pega esta URL en tu navegador:</p>
              <p style="font-size:12px;word-break:break-all;color:#0a2a6b;">' . $safeUrl . '</p>
              <hr style="border:none;border-top:1px solid #e5e5e5;margin:20px 0;">
              <p style="font-size:12px;color:#666;">Este enlace vence en <strong>24 horas</strong> y solo puede utilizarse una vez. Si no solicitaste esta cuenta, puedes ignorar este mensaje.</p>
            </div>';
        $mail->AltBody = "Hola $toName,\n\nPara activar tu cuenta en el Sistema de Gestión de Compras, abre el siguiente enlace (válido por 24 horas y de un solo uso):\n\n$verifyUrl\n\nSi no solicitaste esta cuenta, ignora este mensaje.";

        $mail->send();
        return ['ok' => true];
    } catch (Exception $e) {
        return ['ok' => false, 'msg' => 'No se pudo enviar el correo de verificación. Verifique la configuración SMTP o intente más tarde.'];
    }
}
