<?php

namespace Tests\Unit;

use App\Support\Permissions;
use PHPUnit\Framework\TestCase;

class PermissionsTest extends TestCase
{
    public function test_rol_yetkileri(): void
    {
        $this->assertTrue(Permissions::allows('patron', 'orders.approve'));
        $this->assertFalse(Permissions::allows('muhasebe', 'orders.approve'));
        $this->assertFalse(Permissions::allows('satisci', 'invoices.create'));
        $this->assertFalse(Permissions::allows('depo', 'accounts.view'));
        $this->assertTrue(Permissions::allows('depo', 'dispatches.create'));
        $this->assertFalse(Permissions::allows('satisci', 'assistant.use'));
        $this->assertFalse(Permissions::allows(null, 'products.view'));
        $this->assertFalse(Permissions::allows('patron', 'olmayan.yetki'));
    }
}
