<?php

namespace App\Core;

class ValidationException extends \RuntimeException
{
    /** @param array<string, string> $errors alan => Türkçe mesaj */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(reset($errors) ?: 'Geçersiz veri');
    }
}
