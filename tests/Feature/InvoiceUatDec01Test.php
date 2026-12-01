<?php

namespace Tests\Feature;

use App\Models\BookingTruck;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\FleetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * UAT 1 Dec 2026 (invoices): own consignee per invoice, loading date per line, percentages kept,
 * nothing borrowed from other invoices. MySQL only (see PartialInvoiceTest):
 *   DB_CONNECTION=mysql DB_DATABASE=makuruma_test php artisan test --filter=InvoiceUatDec01Test
 */
class InvoiceUatDec01Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        if ((getenv('DB_CONNECTION') ?: ($_ENV['DB_CONNECTION'] ?? null)) !== 'mysql') {
            $this->markTestSkipped('Needs MySQL (see class docblock).');
        }

        parent::setUp();
    }

    private function booking(): array
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(FleetSeeder::class);
        Sanctum::actingAs(User::where('email', 'admin@makuruma.local')->firstOrFail());

        $client = Client::create(['company_name' => 'Icheetah Logitech Tanzania Limited', 'short_code' => 'ICH', 'allows_advance_invoice' => true]);
        $trucks = \App\Models\Truck::orderBy('reg_no')->pluck('id');

        $bookingId = $this->postJson('/api/bookings', [
            'client_id' => $client->id,
            'direction' => 'go',
            'trucks' => [
                ['truck_id' => $trucks[0], 'tons' => 38, 'rate' => 350, 'cargo' => 'Copper', 'loading_point' => 'DAR', 'offloading_point' => 'DRC', 'eta' => '2026-10-30'],
                ['truck_id' => $trucks[1], 'tons' => 30, 'rate' => 350, 'cargo' => 'Copper', 'loading_point' => 'DAR', 'offloading_point' => 'DRC', 'eta' => '2026-10-30'],
            ],
        ])->assertCreated()->json('id');

        BookingTruck::where('booking_id', $bookingId)->update(['loading_date' => '2026-10-22']);

        return [$client, $bookingId];
    }

    public function test_invoice_keeps_its_own_consignee_loading_date_and_percentage(): void
    {
        [$client, $bookingId] = $this->booking();
        $bts = BookingTruck::where('booking_id', $bookingId)->orderBy('id')->get();

        $payload = [
            'booking_id' => $bookingId,
            'invoice_type' => 'advance',
            'invoice_date' => '2026-10-22',
            'exchange_rate' => 2500,
            'consignee_address' => "8th floor, Salamander Tower\nP.O.BOX 12348\nDar es salaam",
            'consignee_tin' => '143-149-285',
            'consignee_vrn' => '40-042171-H',
            'lines' => [
                ['booking_truck_id' => $bts[0]->id, 'quantity' => 38, 'rate' => 350, 'percentage' => 70],
                ['booking_truck_id' => $bts[1]->id, 'quantity' => 30, 'rate' => 350, 'is_flat_amount' => true, 'flat_amount' => 5000, 'loading_date' => '2026-10-23'],
            ],
        ];
        $first = $this->postJson('/api/invoices', $payload)->assertCreated()->json();

        // UAT 2 Dec: an address typed on the invoice overrides the client's consignee; remarks generated.
        $this->assertNull($first['consignee_name']);
        $this->assertSame('Icheetah Logitech Tanzania Limited', $first['printed_consignee']['name']);
        $this->assertTrue($first['printed_consignee']['overridden']);
        $this->assertSame('143-149-285', $first['consignee_tin']);
        $this->assertSame('Being the freight charges cost from DAR to DRC', $first['remarks']);

        // Lines: description = truck/trailer numbers only; loading date from tracking or typed; percentage kept.
        $lines = collect($first['lines'])->sortBy('id')->values();
        $this->assertStringNotContainsString('ETA', $lines[0]['description']);
        $this->assertSame('2026-10-22', $lines[0]['loading_date']);
        $this->assertSame('2026-10-23', $lines[1]['loading_date']);
        $this->assertEquals(70, $lines[0]['percentage']);
        $this->assertEquals(9310, $lines[0]['amount']); // 38 × 350 × 70 %
        $this->assertEquals(1, $lines[1]['is_flat_amount']);
        $this->assertEquals(5000, $lines[1]['amount']);

        // Edit: change consignee and percentage on this invoice only.
        $this->putJson("/api/invoices/{$first['id']}", array_merge($payload, [
            'consignee_name' => 'Icheetah (DRC branch)',
            'remarks' => 'Being the freight charges cost from DAR to Kolwezi',
            'lines' => [
                ['booking_truck_id' => $bts[0]->id, 'quantity' => 38, 'rate' => 350, 'percentage' => 60, 'loading_date' => '2026-10-22'],
                ['booking_truck_id' => $bts[1]->id, 'quantity' => 30, 'rate' => 350, 'is_flat_amount' => true, 'flat_amount' => 5000, 'loading_date' => '2026-10-23'],
            ],
        ]))->assertOk();

        // Later tracking and client changes do not change the saved invoice.
        BookingTruck::whereIn('id', $bts->pluck('id'))->update(['loading_date' => '2026-11-05']);
        $client->update(['company_name' => 'Renamed Client']);

        $saved = $this->getJson("/api/invoices/{$first['id']}")->assertOk()->json();
        $this->assertSame('Icheetah (DRC branch)', $saved['consignee_name']);
        $this->assertSame('Being the freight charges cost from DAR to Kolwezi', $saved['remarks']);
        $this->assertEquals(60, collect($saved['lines'])->sortBy('id')->first()['percentage']);
        $this->assertSame('2026-10-22', collect($saved['lines'])->sortBy('id')->first()['loading_date']);

        // Settlement for the same client and trucks: its own consignee, advance shown per truck.
        $eligible = collect($this->getJson("/api/invoices/eligible-trucks?booking_id={$bookingId}&invoice_type=settlement")->assertOk()->json())->sortBy('id')->values();
        $this->assertEquals(7980, $eligible[0]['advance_amount']); // 38 × 350 × 60 %

        $second = $this->postJson('/api/invoices', [
            'booking_id' => $bookingId,
            'invoice_type' => 'settlement',
            'invoice_date' => '2026-11-10',
            'exchange_rate' => 2500,
            'lines' => [['booking_truck_id' => $bts[0]->id, 'quantity' => 38, 'rate' => 350]],
        ])->assertCreated()->json();

        $this->assertNull($second['consignee_name']);
        $this->assertSame('Renamed Client', $second['printed_consignee']['name']);
        $this->assertFalse($second['printed_consignee']['overridden']);
        $this->assertSame('2026-11-05', $second['lines'][0]['loading_date']);
        $this->assertEquals(13300 - 7980, $second['lines'][0]['amount']);
        $this->assertEquals(7980, $this->getJson("/api/invoices/{$second['id']}")->json('lines.0.advance_amount'));

        // First invoice unchanged; PDF renders the new layout.
        $this->assertSame('Icheetah (DRC branch)', Invoice::find($first['id'])->consignee_name);
        $this->get("/api/invoices/{$first['id']}/download")->assertOk();
        $html = view('invoices.invoice-pdf', ['invoice' => Invoice::with('client', 'booking.client', 'lines.bookingTruck')->find($first['id']), 'logoBase64' => ''])->render();
        $this->assertStringContainsString('Icheetah (DRC branch)', $html);
        $this->assertStringContainsString('143-149-285', $html);
        $this->assertStringContainsString('22/10/2026', $html);
        $this->assertStringContainsString('22nd October, 2026', $html);
        $this->assertStringNotContainsString('ETA', $html);
    }

    public function test_old_web_app_edit_keeps_consignee(): void
    {
        [, $bookingId] = $this->booking();
        $bt = BookingTruck::where('booking_id', $bookingId)->orderBy('id')->first();

        $id = $this->postJson('/api/invoices', [
            'booking_id' => $bookingId, 'invoice_type' => 'adjustment', 'invoice_date' => '2026-10-22', 'exchange_rate' => 2500,
            'consignee_name' => 'Typed Consignee', 'consignee_address' => 'Line 1',
            'lines' => [['booking_truck_id' => $bt->id, 'quantity' => 1, 'rate' => 100]],
        ])->assertCreated()->json('id');

        // Payload without the new fields (web app not yet updated).
        $this->putJson("/api/invoices/{$id}", [
            'invoice_date' => '2026-10-22', 'exchange_rate' => 2500,
            'lines' => [['booking_truck_id' => $bt->id, 'quantity' => 2, 'rate' => 100]],
        ])->assertOk();

        $invoice = Invoice::find($id);
        $this->assertSame('Typed Consignee', $invoice->consignee_name);
        $this->assertSame('Line 1', $invoice->consignee_address);
        $this->assertSame('2026-10-22', $invoice->lines()->first()->loading_date->toDateString());
    }
}
