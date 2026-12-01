<?php

namespace App\Services;

use App\Models\BookingTruck;
use App\Models\TrackingStatus;
use App\Models\Truck;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * UAT 20 Nov 2026, Tracking tabs:
 * - Unbooked: active trucks with no open leg (never booked, or every leg Offloaded).
 * - Needs booking (urgent), for trucks still on the road:
 *   Go leg that reached Kasumbalesa Zambia / Sakania Zambia and whose trip has no Return booked;
 *   Return leg that reached Nakonde and whose truck has no later Go booking.
 * "Reached" = an arrival date at that checkpoint, or a current location naming it.
 */
class BookingNeedsService
{
    private const GO_PLACES = ['Kasumbalesa Zambia' => '/kasumbalesa|k\/?\s*lesa|sakania/i', 'Sakania Zambia' => '/kasumbalesa|k\/?\s*lesa|sakania/i'];

    private const RETURN_PLACES = ['Nakonde' => '/nakonde/i'];

    /** @return array{all: array<int, array<string, mixed>>, unbooked: array<int, array<string, mixed>>, urgent: array<int, array<string, mixed>>} */
    public function list(): array
    {
        $unbooked = $this->unbooked();
        $urgent = $this->urgent();

        return ['all' => $this->combined($unbooked, $urgent)->all(), 'unbooked' => $unbooked->all(), 'urgent' => $urgent->all()];
    }

    /**
     * UAT 2 Dec: one "Needs booking" list = idle trucks (offloaded / never booked) + trucks still on the road that
     * reached the border. Same row shape for both; `reason` tells them apart. Go first by idle days, then on the road.
     */
    public function combined(?Collection $unbooked = null, ?Collection $urgent = null): Collection
    {
        $idle = ($unbooked ?? $this->unbooked())->map(fn (array $r) => [
            'truck' => $r['truck'],
            'trailer' => $r['trailer'],
            'driver' => $r['driver'],
            'driver_phone' => $r['driver_phone'],
            'needs' => $r['needs'],
            'reason' => $r['last_leg'] ? 'offloaded' : 'never_booked',
            'location' => $r['location'],
            'days_idle' => $r['days_idle'],
            'booking_number' => $r['last_leg']['booking_number'] ?? null,
            'client' => null,
            'leg_id' => $r['last_leg']['id'] ?? null,
            'detail' => $r['last_leg'] ? 'Offloaded ' . ($r['last_leg']['offloading_date'] ? Carbon::parse($r['last_leg']['offloading_date'])->format('d/m/Y') : '—') . ' at ' . ($r['last_leg']['offloading_point'] ?? '—') : 'Never booked',
            'status' => null,
        ]);
        $onRoad = ($urgent ?? $this->urgent())->map(fn (array $r) => [
            'truck' => $r['truck'],
            'trailer' => null,
            'driver' => $r['driver'],
            'driver_phone' => $r['driver_phone'],
            'needs' => $r['needs'],
            'reason' => 'reached_border',
            'location' => $r['location'] ?? $r['reached'],
            'days_idle' => null,
            'booking_number' => $r['booking_number'],
            'client' => $r['client'],
            'leg_id' => $r['leg_id'],
            'detail' => 'Reached ' . $r['reached'] . ($r['reached_at'] ? ' on ' . Carbon::parse($r['reached_at'])->format('d/m/Y') : ''),
            'status' => $r['status'],
        ]);

        return $idle->concat($onRoad)
            ->sortBy([fn ($a, $b) => ($a['days_idle'] === null) <=> ($b['days_idle'] === null), fn ($a, $b) => ($b['days_idle'] ?? 0) <=> ($a['days_idle'] ?? 0), fn ($a, $b) => strcmp($a['truck']['reg_no'] ?? '', $b['truck']['reg_no'] ?? '')])
            ->values();
    }

    /** Excel of the Needs booking list for Go or Return: truck, driver, location, booking type, idle days. */
    public function workbook(string $needs): Spreadsheet
    {
        $rows = $this->combined()->where('needs', $needs)->values();
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle($needs === 'go' ? 'NEEDS GO' : 'NEEDS RETURN');
        $sheet->setCellValue('A1', 'MAKURUMA - TRUCKS NEEDING A ' . strtoupper($needs) . ' BOOKING (' . now()->format('d/m/Y') . ')');
        $sheet->mergeCells('A1:H1');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13);

        $headers = ['S/N', 'TRUCK', 'TRAILER', 'DRIVER', 'BOOKING TYPE', 'CURRENT LOCATION', 'IDLE DAYS', 'NOTE'];
        $sheet->fromArray($headers, null, 'A3');
        $sheet->getStyle('A3:H3')->getFont()->setBold(true);
        $sheet->getStyle('A3:H3')->getFill()->setFillType('solid')->getStartColor()->setRGB('D9E1F2');

        foreach ($rows as $i => $r) {
            $sheet->fromArray([
                $i + 1,
                $r['truck']['reg_no'],
                $r['trailer'],
                trim(($r['driver'] ?? '') . ($r['driver_phone'] ? ' (' . $r['driver_phone'] . ')' : '')),
                strtoupper($needs),
                $r['location'],
                $r['days_idle'] ?? 'On the road',
                trim($r['detail'] . ($r['booking_number'] ? ' · ' . $r['booking_number'] : '') . ($r['client'] ? ' · ' . $r['client'] : '')),
            ], null, 'A' . ($i + 4));
        }

        $last = max(3, $rows->count() + 3);
        $sheet->getStyle("A3:H{$last}")->getBorders()->getAllBorders()->setBorderStyle('thin');
        foreach (['A' => 6, 'B' => 14, 'C' => 14, 'D' => 30, 'E' => 14, 'F' => 28, 'G' => 12, 'H' => 50] as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }

        return $book;
    }

    public function unbooked(): Collection
    {
        $legs = BookingTruck::whereNull('removed_at')->with('booking:id,booking_number,direction')->orderBy('id')->get()->groupBy('truck_id');

        return Truck::with('driver:id,full_name,phone', 'trailer:id,reg_no')->where('status', 'active')->orderBy('reg_no')->get()
            ->filter(fn (Truck $truck) => ($legs[$truck->id] ?? collect())->every(fn (BookingTruck $l) => $l->current_status === TrackingStatus::OFFLOADED))
            ->map(function (Truck $truck) use ($legs) {
                $last = ($legs[$truck->id] ?? collect())->last();
                $since = $last?->offloading_date ?? $last?->completed_at;

                return [
                    'truck' => ['id' => $truck->id, 'reg_no' => $truck->reg_no],
                    'trailer' => $truck->trailer?->reg_no,
                    'driver' => $truck->driver?->full_name,
                    'driver_phone' => $truck->driver?->phone,
                    // A truck whose Go is finished waits for a Return; otherwise it needs a Go.
                    'needs' => $truck->trip_status === 'go' ? 'return' : 'go',
                    'last_leg' => $last ? [
                        'id' => $last->id,
                        'booking_number' => $last->booking?->booking_number,
                        'direction' => $last->booking?->direction,
                        'offloading_date' => $last->offloading_date,
                        'offloading_point' => $last->offloading_point,
                    ] : null,
                    'location' => $last?->current_location ?? $truck->current_location,
                    'days_idle' => $since ? (int) Carbon::parse($since)->startOfDay()->diffInDays(now()->startOfDay()) : null,
                ];
            })
            ->values();
    }

    public function urgent(): Collection
    {
        $open = BookingTruck::whereNull('removed_at')->where('current_status', '!=', TrackingStatus::OFFLOADED)
            ->with('booking:id,booking_number,direction,client_id', 'booking.client:id,company_name', 'truck:id,reg_no', 'driver:id,full_name,phone', 'trip', 'milestones.checkpoint')
            ->get();

        $goIdsAfter = BookingTruck::whereNull('removed_at')->whereHas('booking', fn ($q) => $q->where('direction', 'go'))
            ->get(['id', 'truck_id'])->groupBy('truck_id');

        return $open->map(function (BookingTruck $leg) use ($goIdsAfter) {
            $direction = $leg->booking?->direction;
            if ($direction === 'go' && $leg->trip?->return_booking_truck_id) {
                return null;
            }
            if ($direction === 'return' && ($goIdsAfter[$leg->truck_id] ?? collect())->contains(fn ($g) => $g->id > $leg->id)) {
                return null;
            }
            $reached = $this->reached($leg, $direction === 'go' ? self::GO_PLACES : self::RETURN_PLACES);

            return $reached ? [
                'leg_id' => $leg->id,
                'truck' => ['id' => $leg->truck?->id, 'reg_no' => $leg->truck?->reg_no],
                'driver' => $leg->driver?->full_name,
                'driver_phone' => $leg->driver?->phone,
                'booking_number' => $leg->booking?->booking_number,
                'client' => $leg->booking?->client?->company_name,
                'direction' => $direction,
                'needs' => $direction === 'go' ? 'return' : 'go',
                'status' => $leg->current_status,
                'location' => $leg->current_location,
                ...$reached,
            ] : null;
        })->filter()->sortBy('truck.reg_no')->values();
    }

    /** Where and when the leg reached one of the places: checkpoint arrival first, else its current location. */
    private function reached(BookingTruck $leg, array $places): ?array
    {
        foreach ($leg->milestones as $milestone) {
            if ($milestone->arrival_at && array_key_exists($milestone->checkpoint?->name, $places)) {
                return ['reached' => $milestone->checkpoint->name, 'reached_at' => $milestone->arrival_at->toDateString()];
            }
        }
        foreach ($places as $pattern) {
            if ($leg->current_location && preg_match($pattern, $leg->current_location)) {
                return ['reached' => $leg->current_location, 'reached_at' => null];
            }
        }

        return null;
    }
}
