<?php

namespace App\Models;

use App\Core\Db;
use App\Core\HttpException;

/** Cari kart sorguları. Bakiye saklanmaz; hareketlerden hesaplanır. Kayıtlar dizi (array) olarak döner. */
final class Account
{
    public const DEFAULTS = ['is_active' => 1, 'sales_blocked' => 0, 'cash_only' => 0, 'risk_unlimited' => 0,
        'currency' => 'TRY', 'payment_term_days' => 30];

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM accounts WHERE id = ? AND deleted_at IS NULL', [$id]);
    }

    /** Satışçı yalnızca kendisine atanmış carileri görür (başkasınınkini açmaya çalışırsa 403). */
    public static function findVisible(int $id, array $user): array
    {
        $a = self::find($id);
        if (!$a) throw new HttpException(404);
        if (!self::visibleTo($a, $user)) throw new HttpException(403);
        return $a;
    }

    public static function visibleTo(array $account, array $user): bool
    {
        return $user['role'] !== 'satisci' || (int) $account['salesperson_id'] === (int) $user['id'];
    }

    /** SQL koşulu: [" AND a.salesperson_id = ?", [id]] */
    public static function visibleSql(array $user, string $alias = 'a'): array
    {
        return $user['role'] === 'satisci' ? [" AND $alias.salesperson_id = ?", [(int) $user['id']]] : ['', []];
    }

    /** TL bakiye, kuruş. + = cari bize borçlu */
    public static function balance(int $id, ?string $asOf = null): int
    {
        return $asOf
            ? Db::int('SELECT COALESCE(SUM(debit - credit), 0) FROM account_transactions WHERE account_id = ? AND date <= ?', [$id, $asOf])
            : Db::int('SELECT COALESCE(SUM(debit - credit), 0) FROM account_transactions WHERE account_id = ?', [$id]);
    }

    /** Döviz bakiyesi (EUR cari için), sent */
    public static function fxBalance(array $account): int
    {
        return Db::int('SELECT COALESCE(SUM(fx_amount), 0) FROM account_transactions WHERE account_id = ? AND currency = ?',
            [(int) $account['id'], $account['currency']]);
    }
}
