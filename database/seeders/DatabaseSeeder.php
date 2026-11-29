<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    /**
     * Her rol için deneme kullanıcısı. Parolalar .env'deki DEMO_PASSWORD'den (config/app.php üzerinden) gelir,
     * koda gömülmez. Satışçı adları eski kayıtlardaki 4 satışçıyla aynıdır (cari eşleşmesi için).
     */
    public function run(): void
    {
        // Boş bırakılırsa (ör. .env.example'daki 'DEMO_PASSWORD=') varsayılan kullanılır; boş parola asla kaydedilmez
        $pw = Hash::make(config('app.demo_password') ?: 'Demirtas!2026');
        $users = [
            ['Ali Demirtaş', 'patron@demirtas.test', 'patron'],
            ['Muhasebe Kullanıcısı', 'muhasebe@demirtas.test', 'muhasebe'],
            ['Depo Sorumlusu', 'depo@demirtas.test', 'depo'],
            ['Emre Doğan', 'emre@demirtas.test', 'satisci'],
            ['Mehmet Kaya', 'mehmet@demirtas.test', 'satisci'],
            ['Serkan Öztürk', 'serkan@demirtas.test', 'satisci'],
            ['Ahmet Yılmaz', 'ahmet@demirtas.test', 'satisci'],
        ];
        foreach ($users as [$name, $email, $role]) {
            User::updateOrCreate(['email' => $email], ['name' => $name, 'role' => $role, 'password' => $pw]);
        }
    }
}
