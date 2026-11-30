<?php

namespace App\Core;

/** 403, 404, 419, 429 gibi HTTP hataları. index.php bunları Türkçe hata sayfasına çevirir. */
class HttpException extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message = '')
    {
        parent::__construct($message ?: match ($status) {
            403 => 'Bu işlem için yetkiniz yok', 404 => 'Kayıt bulunamadı',
            419 => 'Oturum süresi doldu', 429 => 'Çok fazla deneme. Lütfen biraz bekleyin.', default => 'Hata',
        });
    }
}
