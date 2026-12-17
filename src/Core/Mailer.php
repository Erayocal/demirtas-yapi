<?php

namespace App\Core;

use PHPMailer\PHPMailer\Exception as MailException;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * E-posta gönderimi (SMTP). Ayarlar ortam değişkenlerinden: MAIL_HOST, MAIL_PORT, MAIL_USERNAME, MAIL_PASSWORD,
 * MAIL_ENCRYPTION (tls|ssl), MAIL_FROM, MAIL_FROM_NAME. Ayar yoksa gönderim kapalıdır ve ekranlar bunu söyler
 * (sahte "gönderildi" mesajı verilmez). Testlerde fake(): gönderilen iletiler bellekte toplanır.
 */
final class Mailer
{
    /** @var array<int, array{to:string, subject:string, html:string, attachments:array}>|null */
    private static ?array $sent = null;

    public static function fake(): void { self::$sent = []; }
    public static function unfake(): void { self::$sent = null; }
    public static function sent(): array { return self::$sent ?? []; }

    public static function configured(): bool
    {
        return self::$sent !== null || (Config::get('MAIL_HOST') && Config::get('MAIL_FROM'));
    }

    /**
     * @param array<int, array{name:string, content:string, type:string}> $attachments
     * @throws \RuntimeException gönderilemezse (kullanıcıya anlaşılır mesaj gösterilir, ayrıntı kayda yazılır)
     */
    public static function send(string $to, string $subject, string $html, array $attachments = []): void
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) throw new \RuntimeException('Geçersiz e-posta adresi');
        if (self::$sent !== null) {
            self::$sent[] = compact('to', 'subject', 'html', 'attachments');
            return;
        }
        if (!self::configured()) throw new \RuntimeException('E-posta gönderimi yapılandırılmamış');
        $m = new PHPMailer(true);
        try {
            $m->isSMTP();
            $m->Host = (string) Config::get('MAIL_HOST');
            $m->Port = (int) Config::get('MAIL_PORT', 587);
            $user = (string) Config::get('MAIL_USERNAME', '');
            if ($user !== '') {
                $m->SMTPAuth = true;
                $m->Username = $user;
                $m->Password = (string) Config::get('MAIL_PASSWORD', '');
            }
            $enc = (string) Config::get('MAIL_ENCRYPTION', 'tls');
            $m->SMTPSecure = $enc === 'ssl' ? PHPMailer::ENCRYPTION_SMTPS : ($enc === 'none' ? '' : PHPMailer::ENCRYPTION_STARTTLS);
            $m->Timeout = 15;
            $m->CharSet = PHPMailer::CHARSET_UTF8;
            $m->setFrom((string) Config::get('MAIL_FROM'), (string) Config::get('MAIL_FROM_NAME', 'Demirtaş Yapı Market'));
            $m->addAddress($to);
            $m->Subject = $subject;
            $m->isHTML(true);
            $m->Body = $html;
            $m->AltBody = trim(html_entity_decode(strip_tags(str_replace(['<br>', '</p>'], "\n", $html)), ENT_QUOTES, 'UTF-8'));
            foreach ($attachments as $a) $m->addStringAttachment($a['content'], $a['name'], PHPMailer::ENCODING_BASE64, $a['type']);
            $m->send();
        } catch (MailException $e) {
            error_log('E-posta gönderilemedi: ' . $m->ErrorInfo);
            throw new \RuntimeException('E-posta gönderilemedi (sunucu yanıtı kayda yazıldı). Lütfen daha sonra tekrar deneyin.');
        }
    }
}
