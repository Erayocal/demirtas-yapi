<?php

namespace App\Domain\Import;

/**
 * Bir Excel satırının aktarım sonucu. Aktarım raporunun her satırı bundan üretilir.
 */
final class RowResult
{
    public const IMPORTED = 'AKTARILDI';
    public const CORRECTED = 'DÜZELTİLEREK AKTARILDI';
    public const MERGED = 'BİRLEŞTİRİLDİ';
    public const SKIPPED = 'AKTARILAMADI';

    /** @var string[] değeri değiştirilen alanlar */
    public array $corrections = [];
    /** @var string[] değiştirilmeden alınan ama insan kontrolü gereken durumlar */
    public array $warnings = [];
    public ?string $mergedInto = null;
    public ?string $skipReason = null;
    public array $record = [];

    public function __construct(
        public readonly string $sheet,
        public readonly int $excelRow,
        public readonly ?string $originalCode,
        public readonly string $name,
    ) {}

    public function fix(string $msg): void { $this->corrections[] = $msg; }
    public function warn(string $msg): void { $this->warnings[] = $msg; }

    public function status(): string
    {
        return match (true) {
            $this->skipReason !== null => self::SKIPPED,
            $this->mergedInto !== null => self::MERGED,
            $this->corrections !== [] => self::CORRECTED,
            default => self::IMPORTED,
        };
    }
}
