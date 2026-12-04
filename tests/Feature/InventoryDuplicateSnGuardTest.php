<?php

namespace Tests\Feature;

use App\Models\Inbound;
use App\Models\InboundDetail;
use App\Models\Inventory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryDuplicateSnGuardTest extends TestCase
{
    use RefreshDatabase;

    private function makeInbound(): Inbound
    {
        return Inbound::create([
            'number' => 'INB-TEST-0001',
            'client_id' => 1,
            'inbound_type' => 'Relocation',
            'owner_status' => 'Milik Client',
            'quantity' => 1,
            'status' => 'open',
            'received_at' => now(),
            'created_by' => 1,
        ]);
    }

    private function makeDetail(Inbound $inbound, string $sn): InboundDetail
    {
        return InboundDetail::create([
            'inbound_id' => $inbound->id,
            'product_id' => 1,
            'qty' => 1,
            'qty_pa' => 0,
            'part_name' => 'Part',
            'part_number' => 'PN-1',
            'serial_number' => $sn,
        ]);
    }

    public function test_put_away_blocks_duplicate_serial_number(): void
    {
        $user = User::factory()->create(['username' => 'tester']);
        $inbound = $this->makeInbound();
        $first = $this->makeDetail($inbound, 'SN-GUARD-1');
        $second = $this->makeDetail($inbound, 'SN-GUARD-1');

        $this->actingAs($user)->postJson(route('inbound.putAway.store'), [
            'productPA' => [['id' => $first->id]],
            'binId' => 1,
            'inboundId' => $inbound->id,
        ])->assertOk()->assertJson(['status' => true]);

        $this->actingAs($user)->postJson(route('inbound.putAway.store'), [
            'productPA' => [['id' => $second->id]],
            'binId' => 1,
            'inboundId' => $inbound->id,
        ])->assertOk()->assertJson(['status' => false]);

        $this->assertSame(1, Inventory::where('serial_number', 'SN-GUARD-1')->count());
    }

    public function test_update_serial_number_blocks_duplicate(): void
    {
        $user = User::factory()->create(['username' => 'tester']);

        $a = Inventory::create([
            'product_id' => 1, 'client_id' => 1, 'inbound_detail_id' => 1, 'bin_id' => 1,
            'qty' => 1, 'status' => 'available', 'part_name' => 'Part', 'part_number' => 'PN-1',
            'serial_number' => 'SN-A', 'pic' => 'tester',
        ]);
        $b = Inventory::create([
            'product_id' => 1, 'client_id' => 1, 'inbound_detail_id' => 2, 'bin_id' => 1,
            'qty' => 1, 'status' => 'available', 'part_name' => 'Part', 'part_number' => 'PN-1',
            'serial_number' => 'SN-B', 'pic' => 'tester',
        ]);

        $this->actingAs($user)->postJson(route('inventory.updateSerialNumber'), [
            'id' => $b->id,
            'serial_number' => 'SN-A',
        ])->assertStatus(422)->assertJson(['status' => false]);

        $this->assertDatabaseHas('inventory', ['id' => $b->id, 'serial_number' => 'SN-B']);
        $this->assertDatabaseHas('inventory', ['id' => $a->id, 'serial_number' => 'SN-A']);
    }
}
