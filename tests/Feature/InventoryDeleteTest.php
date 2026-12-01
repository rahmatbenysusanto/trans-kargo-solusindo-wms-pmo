<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\OutboundDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryDeleteTest extends TestCase
{
    use RefreshDatabase;

    private function makeInventory(string $sn): Inventory
    {
        return Inventory::create([
            'product_id' => 1,
            'client_id' => 1,
            'inbound_detail_id' => 1,
            'bin_id' => 1,
            'qty' => 1,
            'status' => 'available',
            'part_name' => 'Test',
            'part_number' => 'PN-1',
            'serial_number' => $sn,
            'pic' => 'tester',
        ]);
    }

    public function test_duplicate_inventory_can_be_deleted(): void
    {
        $user = User::factory()->create(['username' => 'tester']);
        $inv = $this->makeInventory('SN-DUP-1');

        $res = $this->actingAs($user)->postJson(route('inventory.destroy'), ['id' => $inv->id]);

        $res->assertOk()->assertJson(['status' => true]);
        $this->assertDatabaseMissing('inventory', ['id' => $inv->id]);
    }

    public function test_duplicate_sn_page_lists_only_matching_sn(): void
    {
        $user = User::factory()->create(['username' => 'tester']);
        $a = $this->makeInventory('SN-DUP-9');
        $this->makeInventory('SN-DUP-9');
        $this->makeInventory('SN-OTHER');

        $res = $this->actingAs($user)->get(route('inventory.duplicateSn', ['serialNumber' => 'SN-DUP-9']));

        $res->assertOk();
        $res->assertViewHas('inventory', function ($rows) use ($a) {
            return $rows->count() === 2
                && $rows->every(fn($r) => $r->serial_number === 'SN-DUP-9')
                && $rows->contains('id', $a->id);
        });
    }

    public function test_bulk_delete_skips_rows_used_in_transaction(): void
    {
        $user = User::factory()->create(['username' => 'tester']);
        $dup1 = $this->makeInventory('SN-DUP-7');
        $dup2 = $this->makeInventory('SN-DUP-7');
        $used = $this->makeInventory('SN-DUP-7');
        OutboundDetail::create(['outbound_id' => 1, 'inventory_id' => $used->id]);

        $res = $this->actingAs($user)->postJson(route('inventory.destroy'), [
            'ids' => [$dup1->id, $dup2->id, $used->id],
        ]);

        $res->assertOk()->assertJson(['status' => true]);
        $this->assertDatabaseMissing('inventory', ['id' => $dup1->id]);
        $this->assertDatabaseMissing('inventory', ['id' => $dup2->id]);
        $this->assertDatabaseHas('inventory', ['id' => $used->id]);
    }

    public function test_inventory_with_outbound_transaction_cannot_be_deleted(): void
    {
        $user = User::factory()->create(['username' => 'tester']);
        $inv = $this->makeInventory('SN-USED-1');
        OutboundDetail::create(['outbound_id' => 1, 'inventory_id' => $inv->id]);

        $res = $this->actingAs($user)->postJson(route('inventory.destroy'), ['id' => $inv->id]);

        $res->assertStatus(422)->assertJson(['status' => false]);
        $this->assertDatabaseHas('inventory', ['id' => $inv->id]);
    }
}
