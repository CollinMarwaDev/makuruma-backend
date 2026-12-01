<?php

namespace Tests\Feature;

use App\Models\BookingTruck;
use App\Models\Client;
use App\Models\ExpenseLine;
use App\Models\ExpenseOrder;
use App\Models\Invoice;
use App\Models\Truck;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorPayment;
use App\Services\ExpenseAmountCalculator;
use App\Services\ExpensePrintout;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\FleetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * UAT 2 Dec 2026: client consignee on invoices, tracking file names, merged Needs booking list + Excel,
 * Mafuta orders (transaction fee, ZMK rate per order, optional description), vendor locations and merge.
 * MySQL only:  DB_CONNECTION=mysql DB_DATABASE=makuruma_test php artisan test --filter=UatDec02Test
 */
class UatDec02Test extends TestCase
{
    use RefreshDatabase;

    private int $ref = 0;

    protected function setUp(): void
    {
        if ((getenv('DB_CONNECTION') ?: ($_ENV['DB_CONNECTION'] ?? null)) !== 'mysql') {
            $this->markTestSkipped('Needs MySQL (see class docblock).');
        }

        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(FleetSeeder::class);
        Sanctum::actingAs(User::where('email', 'admin@makuruma.local')->firstOrFail());
    }

    private function booking(Client $client, int $trucks = 2): array
    {
        return $this->postJson('/api/bookings', [
            'client_id' => $client->id,
            'direction' => 'go',
            'trucks' => Truck::orderBy('reg_no')->take($trucks)->get()
                ->map(fn ($t) => ['truck_id' => $t->id, 'tons' => 30, 'rate' => 100, 'loading_point' => 'DAR', 'offloading_point' => 'DRC'])->all(),
        ])->assertCreated()->json();
    }

    public function test_client_consignee_prints_on_invoices_and_an_invoice_may_override_it(): void
    {
        $client = Client::create(['company_name' => 'Politra', 'short_code' => 'POL']);
        $booking = $this->booking($client);
        $invoice = fn (array $extra = [], int $truck = 0, string $type = 'adjustment') => $this->postJson('/api/invoices', [
            'booking_id' => $booking['id'], 'invoice_type' => $type, 'invoice_date' => '2026-12-02', 'exchange_rate' => 2500,
            'lines' => [['booking_truck_id' => $booking['booking_trucks'][$truck]['id'], 'quantity' => 30, 'rate' => 100]],
            ...$extra,
        ])->assertCreated()->json('id');

        // Before the client has a consignee: the client name (as invoice 007 printed "Politra").
        $first = $invoice();
        $this->assertSame('Politra', Invoice::find($first)->consignee()['name']);

        // Entered once on the client …
        $this->putJson("/api/clients/{$client->id}", [
            'consignee_name' => 'Politra Logistics (T) Limited',
            'consignee_address' => "Plot 12, Nyerere Road\nP.O.BOX 100\nDar es Salaam",
            'consignee_tin' => '111-222-333',
            'consignee_vrn' => '40-000001-A',
        ])->assertOk()->assertJsonPath('consignee_tin', '111-222-333');

        // … every invoice of the client prints it, old and new, without changing the client name.
        $second = $invoice([], 1, 'settlement');
        foreach ([$first, $second] as $id) {
            $html = $this->pdfHtml($id);
            $this->assertStringContainsString('Politra Logistics (T) Limited', $html);
            $this->assertStringContainsString('Nyerere Road', $html);
            $this->assertStringContainsString('111-222-333', $html);
        }
        $this->assertSame('Politra', $client->fresh()->company_name);

        // One invoice may use a different consignee.
        $third = $invoice(['consignee_name' => 'Politra DRC SARL', 'consignee_address' => 'Lubumbashi'], 0, 'standing_time');
        $this->assertStringContainsString('Politra DRC SARL', $this->pdfHtml($third));
        $this->assertStringNotContainsString('Nyerere Road', $this->pdfHtml($third));
        $this->assertStringContainsString('Nyerere Road', $this->pdfHtml($first));
    }

    public function test_tracking_excel_name_follows_the_filters(): void
    {
        $booking = $this->booking(Client::create(['company_name' => 'Politra', 'short_code' => 'POL']), 1);
        $response = $this->post('/api/tracking/export-excel', ['ids' => [$booking['booking_trucks'][0]['id']], 'title' => 'Makuruma - Politra / Kasumbalesa Tracking']);
        $response->assertOk();
        $this->assertStringContainsString('MAKURUMA - POLITRA KASUMBALESA TRACKING ' . now()->format('d.m.Y') . '.xlsx', $response->headers->get('content-disposition'));
    }

    public function test_needs_booking_is_one_list_with_an_excel_per_direction(): void
    {
        $trucks = Truck::orderBy('reg_no')->get();
        $booking = $this->booking(Client::create(['company_name' => 'Politra', 'short_code' => 'POL']), 1);
        BookingTruck::whereKey($booking['booking_trucks'][0]['id'])->update(['current_location' => 'Kasumbalesa Zambia']);

        $needs = $this->getJson('/api/tracking/booking-needs')->assertOk()->json();
        $this->assertCount(count($needs['unbooked']) + count($needs['urgent']), $needs['all']);
        $row = collect($needs['all'])->firstWhere('truck.reg_no', $trucks[0]->reg_no);
        $this->assertSame(['return', 'reached_border'], [$row['needs'], $row['reason']]);
        $this->assertSame('never_booked', collect($needs['all'])->firstWhere('truck.reg_no', $trucks[1]->reg_no)['reason']);

        foreach (['go', 'return'] as $direction) {
            $response = $this->get("/api/tracking/booking-needs/export?needs={$direction}")->assertOk();
            $this->assertStringContainsString('NEEDS ' . strtoupper($direction) . ' BOOKING', $response->headers->get('content-disposition'));
        }
        $file = tempnam(sys_get_temp_dir(), 'nb') . '.xlsx';
        file_put_contents($file, $this->get('/api/tracking/booking-needs/export?needs=return')->streamedContent());
        $sheet = IOFactory::load($file)->getActiveSheet();
        $this->assertSame(['TRUCK', 'CURRENT LOCATION', 'IDLE DAYS'], [$sheet->getCell('B3')->getValue(), $sheet->getCell('F3')->getValue(), $sheet->getCell('G3')->getValue()]);
        $this->assertSame($trucks[0]->reg_no, $sheet->getCell('B4')->getValue());
        $this->assertSame('Kasumbalesa Zambia', $sheet->getCell('F4')->getValue());
    }

    public function test_mafuta_order_with_zmk_rate_transaction_fee_and_no_description(): void
    {
        $booking = $this->booking(Client::create(['company_name' => 'Politra', 'short_code' => 'POL']));
        $vendor = $this->postJson('/api/vendors', [
            'company_name' => 'Mabena', 'vendor_type' => 'fuel', 'payment_mode' => 'on_spot',
            'locations' => [['name' => 'Kibaha'], ['name' => 'Tunduma']],
        ])->assertCreated()->json();
        $tunduma = collect($vendor['locations'])->firstWhere('name', 'Tunduma')['id'];
        $line = fn (int $i, array $extra = []) => [
            'booking_truck_id' => $booking['booking_trucks'][$i]['id'], 'currency' => 'ZMK', 'line_category' => 'fuel',
            'quantity' => 100, 'unit_rate' => 25, 'vendor_id' => $vendor['id'], 'vendor_location_id' => $tunduma, ...$extra,
        ];
        $order = fn (array $lines, array $extra = []) => ['booking_ids' => [$booking['id']], 'category' => 'trip', 'expense_type' => 'fuel', 'lines' => $lines, 'reference_no' => 'M-' . ++$this->ref, ...$extra];

        // ZMK needs the order's rate; a vendor with two locations needs one chosen.
        $this->postJson('/api/expense-orders', $order([$line(0)]))->assertStatus(422)->assertJsonValidationErrors('zmk_rate');
        $this->postJson('/api/expense-orders', $order([$line(0, ['vendor_location_id' => null])], ['zmk_rate' => 138]))->assertStatus(422)->assertJsonValidationErrors('lines.0.vendor_location_id');
        // Mengineo still needs a description.
        $this->postJson('/api/expense-orders', ['category' => 'office', 'expense_type' => 'mengine', 'reference_no' => 'O-1', 'lines' => [['line_category' => 'mengine', 'currency' => 'TZS', 'quantity' => 1, 'unit_rate' => 100]]])
            ->assertStatus(422)->assertJsonValidationErrors('lines.0.description');

        // 2 trucks × 100 L × ZMK 25 = ZMK 5,000 × 138 = TSh 690,000 + fee 15,000 = TSh 705,000.
        $saved = $this->postJson('/api/expense-orders', $order([$line(0), $line(1)], ['zmk_rate' => 138, 'transaction_fee' => 15000]))
            ->assertCreated()->json();
        $this->assertEquals(705000, $saved['total_amount']);
        $this->assertEquals(138, $saved['lines'][0]['exchange_rate']);
        $this->assertSame('', $saved['lines'][0]['description']);
        $this->assertSame('Tunduma', $saved['lines'][0]['vendor_location']['name']);

        $expense = ExpenseOrder::find($saved['id']);
        $html = view(ExpensePrintout::view($expense), ExpensePrintout::data($expense->load('lines.vendor', 'lines.vendorLocation', 'lines.bookingTruck.truck', 'bookings.client')))->render();
        $this->assertStringContainsString('MAFUTA Mabena Tunduma', $html);
        $this->assertStringContainsString('Pesa ya kutolea', $html);
        $this->assertStringContainsString('TSh 690,000.00', $html);
        $this->assertStringContainsString('TSh 15,000.00', $html);
        $this->assertStringContainsString('TSh 705,000.00', $html);
        $this->assertStringNotContainsString('FUEL', $html);
        $this->get("/api/expense-orders/{$saved['id']}/download")->assertOk();
        $this->get("/api/expense-orders/{$saved['id']}/download-excel")->assertOk();

        // Fee off: total is the fuel only. All-USD order: paid and printed in USD.
        $this->putJson("/api/expense-orders/{$saved['id']}", [...$order([$line(0), $line(1)], ['zmk_rate' => 138]), 'reference_no' => $saved['reference_no']])
            ->assertOk()->assertJsonPath('total_amount', '690000.00');
        $usd = $this->postJson('/api/expense-orders', $order([$line(0, ['currency' => 'USD', 'unit_rate' => 1.5])], ['transaction_fee' => 5, 'usd_rate' => 2500]))->assertCreated()->json();
        $this->assertEquals(150 * 2500 + 5 * 2500, $usd['total_amount']);
        $usdOrder = ExpenseOrder::find($usd['id']);
        $this->assertSame('USD', $usdOrder->payoutCurrency());
        $this->assertSame(155.0, ExpenseAmountCalculator::fuelPrintData($usdOrder)['total']);
    }

    public function test_vendor_locations_and_merging_a_duplicate_vendor(): void
    {
        $booking = $this->booking(Client::create(['company_name' => 'Politra', 'short_code' => 'POL']), 1);
        $main = $this->postJson('/api/vendors', ['company_name' => 'Mabena', 'vendor_type' => 'fuel', 'locations' => [['name' => 'Kibaha']]])->assertCreated()->json();
        $duplicate = Vendor::create(['company_name' => 'Mabena Tunduma', 'vendor_type' => 'fuel', 'payment_mode' => 'bill']);
        $fuelOrder = fn (string $ref, int $vendorId) => $this->postJson('/api/expense-orders', [
            'booking_ids' => [$booking['id']], 'category' => 'trip', 'expense_type' => 'fuel', 'reference_no' => $ref,
            'lines' => [['booking_truck_id' => $booking['booking_trucks'][0]['id'], 'currency' => 'TZS', 'line_category' => 'fuel', 'quantity' => 50, 'vendor_id' => $vendorId]],
        ])->assertCreated()->json();

        // One location: chosen automatically.
        $this->assertSame('Kibaha', $fuelOrder('M-1', $main['id'])['lines'][0]['vendor_location']['name']);

        $dupOrder = $fuelOrder('M-2', $duplicate->id);
        VendorPayment::create(['vendor_id' => $duplicate->id, 'amount' => 1000, 'payment_date' => '2026-12-01', 'created_by' => User::first()->id]);

        // Merge "Mabena Tunduma" into "Mabena" as location Tunduma.
        $merged = $this->postJson("/api/vendors/{$duplicate->id}/merge", ['into_vendor_id' => $main['id'], 'location_name' => 'Tunduma'])->assertOk()->json();
        $this->assertSame(['Kibaha', 'Tunduma'], collect($merged['locations'])->pluck('name')->all());
        $this->assertNull(Vendor::find($duplicate->id));
        $line = ExpenseLine::where('expense_order_id', $dupOrder['id'])->with('vendorLocation')->first();
        $this->assertSame([$main['id'], 'Tunduma'], [$line->vendor_id, $line->vendorLocation->name]);
        $this->assertSame(1, VendorPayment::where('vendor_id', $main['id'])->count());

        // A location in use cannot be removed; renaming keeps it.
        $tunduma = collect($merged['locations'])->firstWhere('name', 'Tunduma');
        $kibaha = collect($merged['locations'])->firstWhere('name', 'Kibaha');
        $this->putJson("/api/vendors/{$main['id']}", ['locations' => [['id' => $kibaha['id'], 'name' => 'Kibaha']]])->assertStatus(422)->assertJsonValidationErrors('locations');
        $this->putJson("/api/vendors/{$main['id']}", ['locations' => [['id' => $kibaha['id'], 'name' => 'Kibaha'], ['id' => $tunduma['id'], 'name' => 'Tunduma Border']]])
            ->assertOk()->assertJsonPath('locations.1.name', 'Tunduma Border');
    }

    private function pdfHtml(int $invoiceId): string
    {
        return view('invoices.invoice-pdf', [
            'invoice' => Invoice::with('client', 'booking.client', 'lines.bookingTruck')->find($invoiceId),
            'logoBase64' => '',
        ])->render();
    }
}
