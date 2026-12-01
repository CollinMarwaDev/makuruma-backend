<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingTruck;
use App\Models\Invoice;
use App\Services\InvoiceNumberGenerator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Barryvdh\DomPDF\Facade\Pdf;

class InvoiceController extends Controller
{
    protected function eagerLoad()
    {
        return ['client', 'booking.client', 'lines.bookingTruck.truck', 'lines.bookingTruck.trailer', 'lines.bookingTruck.trip', 'creator', 'payer'];
    }

    /** Header fields typed on the invoice (shared by create and edit). */
    protected function headerRules(): array
    {
        return [
            'invoice_date' => 'required|date',
            'exchange_rate' => 'required|numeric|min:0.0001',
            'consignee_name' => 'nullable|string|max:255',
            'consignee_address' => 'nullable|string|max:1000',
            'consignee_tin' => 'nullable|string|max:50',
            'consignee_vrn' => 'nullable|string|max:50',
            'remarks' => 'nullable|string|max:1000',
            'deal_no' => 'nullable|string',
            'bivac_no' => 'nullable|string',
            'mode_of_payment' => 'nullable|string',
            'delivery_note_no' => 'nullable|string',
            'delivery_note_date' => 'nullable|date',
            'supplier_ref' => 'nullable|string',
            'other_ref' => 'nullable|string',
            'loading_con_no' => 'nullable|string',
            'settlement_no' => 'nullable|string',
            'dispatched_through' => 'nullable|string',
            'destination' => 'nullable|string',
            'terms_of_delivery' => 'nullable|string',
        ];
    }

    /** Header values to save; blanks become null. */
    protected function headerValues(array $validated): array
    {
        $keys = array_keys($this->headerRules());

        return collect($keys)->mapWithKeys(fn ($key) => [$key => ($validated[$key] ?? null) === '' ? null : ($validated[$key] ?? null)])->all();
    }

    protected function lineRules(): array
    {
        return [
            'lines' => 'required|array|min:1',
            'lines.*.booking_truck_id' => 'required|exists:booking_trucks,id',
            'lines.*.quantity' => 'nullable|numeric|min:0',
            'lines.*.rate' => 'nullable|numeric|min:0',
            'lines.*.percentage' => 'nullable|numeric|min:0|max:100',
            'lines.*.is_flat_amount' => 'nullable|boolean',
            'lines.*.flat_amount' => 'required_if:lines.*.is_flat_amount,true|nullable|numeric|min:0',
            'lines.*.days' => 'nullable|integer|min:0',
            'lines.*.loading_date' => 'nullable|date',
        ];
    }

    public function index(Request $request)
    {
        $query = Invoice::with($this->eagerLoad());

        if ($request->filled('booking_number')) {
            $query->whereHas('booking', fn($q) => $q->where('booking_number', 'like', '%' . $request->booking_number . '%'));
        }

        return $query->latest()->get();
    }

    public function show(Invoice $invoice)
    {
        $invoice->load($this->eagerLoad());

        if ($invoice->invoice_type === 'settlement') {
            $invoice->lines->each(fn ($line) => $line->setAttribute('advance_amount', round($this->previousAdvanceTotal($line->booking_truck_id), 2)));
        }

        // Contract 2.4: a booking can be invoiced in parts; list the trucks still waiting for this invoice type.
        $invoice->setAttribute('uninvoiced_trucks', $this->uninvoicedQuery($invoice->booking_id, $invoice->invoice_type)
            ->with('truck:id,reg_no')
            ->get(['id', 'truck_id', 'current_status', 'offloading_date'])
            ->map(fn (BookingTruck $bt) => [
                'id' => $bt->id,
                'reg_no' => $bt->truck?->reg_no,
                'current_status' => $bt->current_status,
                'offloading_date' => $bt->offloading_date,
            ])
            ->values());

        return $invoice;
    }

    protected function computeLineAmount(string $invoiceType, array $lineData, BookingTruck $bookingTruck): float
    {
        $quantity = (float) ($lineData['quantity'] ?? 0);
        $rate = (float) ($lineData['rate'] ?? 0);

        return match ($invoiceType) {
            'advance' => !empty($lineData['is_flat_amount'])
            ? (float) $lineData['flat_amount']
            : $quantity * $rate * (((float) ($lineData['percentage'] ?? 100)) / 100),
            'settlement' => max(0, ($quantity * $rate) - $this->previousAdvanceTotal($bookingTruck->id)),
            'standing_time' => ((float) ($lineData['days'] ?? 0)) * $rate,
            'adjustment' => $quantity * $rate,
            default => 0,
        };
    }

    public function store(Request $request)
    {
        $validated = $request->validate(array_merge([
            'invoice_type' => 'required|in:advance,settlement,standing_time,adjustment',
            'booking_id' => 'required|exists:bookings,id',
        ], $this->headerRules(), $this->lineRules()));

        $booking = Booking::with('client')->findOrFail($validated['booking_id']);

        if ($validated['invoice_type'] === 'advance' && !$booking->client->allows_advance_invoice) {
            return response()->json(['message' => 'This client is not eligible for Advance invoices.'], 422);
        }

        $invoice = DB::transaction(function () use ($validated, $booking) {
            $header = $this->headerValues($validated);
            // UAT 1 Dec: the consignee is the invoice's own copy; it starts from the client name.
            $header['consignee_name'] ??= $booking->client->company_name;

            $invoice = Invoice::create(array_merge($header, [
                'invoice_number' => InvoiceNumberGenerator::generate(),
                'invoice_type' => $validated['invoice_type'],
                'booking_id' => $booking->id,
                'client_id' => $booking->client_id,
                'status' => 'pending',
                'created_by' => request()->user()->id,
            ]));

            $this->createLines($invoice, $validated['lines'], $validated['invoice_type']);
            $invoice->recalculateTotal();
            $this->fillDefaultRemarks($invoice);

            return $invoice;
        });

        return response()->json($invoice->load($this->eagerLoad()), 201);
    }

    public function update(Request $request, Invoice $invoice)
    {
        if ($invoice->status !== 'pending') {
            return response()->json(['message' => 'Only unpaid invoices can be edited.'], 422);
        }

        $validated = $request->validate(array_merge($this->headerRules(), $this->lineRules()));

        DB::transaction(function () use ($invoice, $validated) {
            $header = $this->headerValues($validated);
            // An older web app does not send the consignee: keep what the invoice has.
            foreach (['consignee_name', 'consignee_address', 'consignee_tin', 'consignee_vrn', 'remarks'] as $key) {
                if (!array_key_exists($key, $validated)) {
                    unset($header[$key]);
                }
            }
            $header['consignee_name'] = ($header['consignee_name'] ?? $invoice->consignee_name) ?: $invoice->client?->company_name;

            $invoice->update($header);

            $invoice->lines()->delete();
            $this->createLines($invoice, $validated['lines'], $invoice->invoice_type);
            $invoice->recalculateTotal();
            $this->fillDefaultRemarks($invoice);
        });

        return $invoice->load($this->eagerLoad());
    }

    protected function createLines(Invoice $invoice, array $lines, string $invoiceType): void
    {
        foreach ($lines as $lineData) {
            $bookingTruck = BookingTruck::with('truck', 'trailer')->findOrFail($lineData['booking_truck_id']);
            $amount = $this->computeLineAmount($invoiceType, $lineData, $bookingTruck);

            $truckReg = $bookingTruck->truck->reg_no ?? '—';
            $trailerReg = $bookingTruck->trailer->reg_no ?? null;
            $description = $trailerReg ? "{$truckReg}/{$trailerReg}" : $truckReg;

            $invoice->lines()->create([
                'booking_truck_id' => $bookingTruck->id,
                'description' => $description,
                // Stored on the line so later tracking edits do not change this invoice (UAT 1 Dec).
                'loading_date' => array_key_exists('loading_date', $lineData) ? ($lineData['loading_date'] ?: null) : $bookingTruck->loading_date,
                'quantity' => $lineData['quantity'] ?? null,
                'rate' => $lineData['rate'] ?? null,
                'percentage' => $lineData['percentage'] ?? null,
                'is_flat_amount' => $lineData['is_flat_amount'] ?? false,
                'days' => $lineData['days'] ?? null,
                'amount' => round($amount, 2),
            ]);
        }
    }

    /** "Being the freight charges cost from X to Y" when the user left Remarks blank. */
    protected function fillDefaultRemarks(Invoice $invoice): void
    {
        if (filled($invoice->remarks)) {
            return;
        }

        $invoice->load('booking', 'lines.bookingTruck');
        $routes = $invoice->lines
            ->map(fn ($l) => [
                $l->bookingTruck?->loading_point ?? $invoice->booking->loading_point,
                $l->bookingTruck?->offloading_point ?? $invoice->booking->offloading_point,
            ])
            ->unique(fn ($r) => implode('|', $r));

        if ($routes->count() > 1) {
            $remarks = 'Being the freight charges for multiple routes.';
        } else {
            [$from, $to] = $routes->first() ?? [$invoice->booking->loading_point, $invoice->booking->offloading_point];
            $remarks = 'Being the freight charges cost from ' . ($from ?: '—') . ' to ' . ($invoice->destination ?: $to ?: '—');
        }

        $invoice->update(['remarks' => $remarks]);
    }

    protected function previousAdvanceTotal(int $bookingTruckId): float
    {
        return (float) DB::table('invoice_lines')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->where('invoice_lines.booking_truck_id', $bookingTruckId)
            ->where('invoices.invoice_type', 'advance')
            ->sum('invoice_lines.amount');
    }

    public function markPaid(Request $request, Invoice $invoice)
    {
        $userRole = $request->user()->role?->slug;
        if (!in_array($userRole, ['accountant', 'admin'])) {
            abort(403, 'You do not have permission to confirm payment.');
        }

        if ($invoice->status !== 'pending') {
            return response()->json(['message' => 'This invoice is already marked as paid.'], 422);
        }

        $invoice->update(['status' => 'paid', 'paid_by' => $request->user()->id, 'paid_at' => now()]);

        return $invoice->load($this->eagerLoad());
    }

    public function eligibleTrucks(Request $request)
    {
        $validated = $request->validate([
            'booking_id' => 'required|exists:bookings,id',
            'invoice_type' => 'required|in:advance,settlement,standing_time,adjustment',
        ]);

        $booking = Booking::findOrFail($validated['booking_id']);

        // Settlement lines show the advance already invoiced for the truck (UAT 1 Dec).
        return $this->uninvoicedQuery($booking->id, $validated['invoice_type'])
            ->with(['truck', 'trailer', 'trip'])
            ->get()
            ->each(fn (BookingTruck $bt) => $bt->setAttribute('advance_amount', round($this->previousAdvanceTotal($bt->id), 2)));
    }

    /** Active trucks of a booking that are not yet on an invoice of this type (they can be invoiced later). */
    private function uninvoicedQuery(int $bookingId, string $invoiceType)
    {
        return BookingTruck::where('booking_id', $bookingId)
            ->whereNull('removed_at')
            ->whereDoesntHave('invoiceLines', fn ($query) => $query->whereHas('invoice', fn ($q) => $q->where('invoice_type', $invoiceType)));
    }

    public function destroy(Invoice $invoice)
    {
        $invoice->delete();

        return response()->json(null, 204);
    }

    public function download(Invoice $invoice)
    {
        $invoice->load($this->eagerLoad());

        $logoPath = public_path('images/logo.png');
        $logoBase64 = 'data:image/png;base64,' . base64_encode(file_get_contents($logoPath));

        $pdf = Pdf::loadView('invoices.invoice-pdf', ['invoice' => $invoice, 'logoBase64' => $logoBase64]);

        return $pdf->download("invoice-{$invoice->invoice_number}.pdf");
    }
}