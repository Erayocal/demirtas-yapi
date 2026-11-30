<?php

namespace App\Core;

/** Basit sayfalama: LIMIT/OFFSET ve "‹ Önceki / Sonraki ›" bağlantıları (filtreler korunur). */
final class Paginator
{
    public function __construct(public readonly array $items, public readonly int $total, public readonly int $page, public readonly int $perPage) {}

    public static function query(string $sql, array $params, int $perPage = 50, ?int $page = null): self
    {
        $page = max(1, $page ?? (int) ($_GET['page'] ?? 1));
        $total = Db::int("SELECT COUNT(*) FROM ($sql) AS sayfa_toplam", $params);
        $items = Db::all($sql . ' LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage), $params);
        return new self($items, $total, $page, $perPage);
    }

    public function lastPage(): int { return max(1, (int) ceil($this->total / $this->perPage)); }

    public function links(): string
    {
        if ($this->lastPage() <= 1) return '';
        $h = '<div class="flex items-center justify-between gap-3 text-sm mt-3"><span class="text-stone-500">Toplam ' . $this->total
            . ' kayıt · Sayfa ' . $this->page . ' / ' . $this->lastPage() . '</span><div class="flex gap-2">';
        if ($this->page > 1) $h .= '<a class="btn" href="' . e(qs(['page' => $this->page - 1])) . '">‹ Önceki</a>';
        if ($this->page < $this->lastPage()) $h .= '<a class="btn" href="' . e(qs(['page' => $this->page + 1])) . '">Sonraki ›</a>';
        return $h . '</div></div>';
    }
}
