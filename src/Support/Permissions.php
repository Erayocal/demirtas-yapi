<?php

namespace App\Support;

/**
 * Rol -> yetki haritası. TEK KAYNAK burasıdır:
 *  - Sunucu tarafında her route "can:<yetki>" middleware'i ile korunur (AppServiceProvider'da Gate olarak tanımlanır).
 *  - Menü de aynı yetkilere bakar; yani kullanıcı yetkisiz ekranı görmez, URL'yi elle yazsa da 403 alır.
 */
final class Permissions
{
    public const ROLES = ['patron' => 'Patron', 'muhasebe' => 'Muhasebe', 'depo' => 'Depo', 'satisci' => 'Satışçı'];

    public const MAP = [
        'dashboard.view'      => ['patron'],
        'assistant.use'       => ['patron'],
        'orders.approve'      => ['patron'],                                  // risk limiti aşan siparişler
        'audit.view'          => ['patron'],
        'users.manage'        => ['patron'],
        'backup.download'     => ['patron'],

        'accounts.view'       => ['patron', 'muhasebe', 'satisci'],           // satışçı yalnız kendi carilerini (policy)
        'accounts.manage'     => ['patron', 'muhasebe'],
        'statements.view'     => ['patron', 'muhasebe'],
        'reports.aging'       => ['patron', 'muhasebe'],
        'invoices.view'       => ['patron', 'muhasebe'],
        'invoices.create'     => ['patron', 'muhasebe'],
        'payments.manage'     => ['patron', 'muhasebe'],
        'purchases.manage'    => ['patron', 'muhasebe'],                      // TL alış faturası, tedarikçiye ödeme
        'import.run'          => ['patron', 'muhasebe'],
        'rates.view'          => ['patron', 'muhasebe'],

        'orders.view'         => ['patron', 'muhasebe', 'depo', 'satisci'],   // satışçı yalnız kendi siparişleri
        'orders.create'       => ['patron', 'muhasebe', 'satisci'],
        'payments.field'      => ['patron', 'muhasebe', 'satisci'],           // mobilden sahada tahsilat (satışçı yalnız kendi carisi)
        'orders.cancel'       => ['patron', 'muhasebe'],                      // sevk edilmemiş kısmı iptal

        'products.view'       => ['patron', 'muhasebe', 'depo', 'satisci'],
        'products.manage'     => ['patron', 'muhasebe'],
        'stock.view'          => ['patron', 'muhasebe', 'depo'],
        'stock.move'          => ['patron', 'depo'],                          // transfer, sayım
        'dispatches.create'   => ['patron', 'depo'],                          // irsaliye / sevk
    ];

    public static function allows(?string $role, string $ability): bool
    {
        return $role !== null && in_array($role, self::MAP[$ability] ?? [], true);
    }

    /** @return string[] */
    public static function forRole(string $role): array
    {
        return array_keys(array_filter(self::MAP, fn ($roles) => in_array($role, $roles, true)));
    }
}
