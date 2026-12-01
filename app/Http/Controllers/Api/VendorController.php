<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ExpenseLine;
use App\Models\ExpenseOrder;
use App\Models\Vendor;
use App\Models\VendorLocation;
use App\Models\VendorPayment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VendorController extends Controller
{
    public function index()
    {
        return Vendor::with('locations:id,vendor_id,name')->orderBy('company_name')->get();
    }

    /** UAT 2 Dec: locations are a list of names (existing ones keep their id). */
    protected function rules(bool $creating): array
    {
        return [
            'company_name' => ($creating ? '' : 'sometimes|') . 'required|string',
            'vendor_type' => ($creating ? '' : 'sometimes|') . 'required|exists:vendor_types,slug',
            'payment_mode' => 'sometimes|in:on_spot,bill',
            'phone' => 'nullable|string',
            'location' => 'nullable|string',
            'locations' => 'sometimes|array|max:50',
            'locations.*.id' => 'nullable|integer',
            'locations.*.name' => 'required|string|max:100|distinct:ignore_case',
        ];
    }

    public function store(Request $request)
    {
        $validated = $request->validate($this->rules(true));

        $vendor = DB::transaction(function () use ($validated) {
            $vendor = Vendor::create(collect($validated)->except('locations')->all());
            $this->syncLocations($vendor, $validated['locations'] ?? $this->fromLegacyLocation($validated));

            return $vendor;
        });

        return response()->json($vendor->load('locations:id,vendor_id,name'), 201);
    }

    public function show(Vendor $vendor)
    {
        return $vendor->load('locations:id,vendor_id,name');
    }

    public function update(Request $request, Vendor $vendor)
    {
        $validated = $request->validate($this->rules(false));

        DB::transaction(function () use ($vendor, $validated) {
            $vendor->update(collect($validated)->except('locations')->all());
            if (array_key_exists('locations', $validated)) {
                $this->syncLocations($vendor, $validated['locations']);
            }
        });

        return $vendor->load('locations:id,vendor_id,name');
    }

    public function destroy(Vendor $vendor)
    {
        $vendor->delete();

        return response()->json(null, 204);
    }

    /**
     * UAT 2 Dec: a vendor registered once per station (e.g. "Mabena Tunduma") becomes a location of the main vendor
     * ("Mabena"). Its fuel lines, payments and orders move to the main vendor; its own locations move too.
     */
    public function merge(Request $request, Vendor $vendor)
    {
        $validated = $request->validate([
            'into_vendor_id' => 'required|integer|exists:vendors,id|different:' . $vendor->id,
            'location_name' => 'required|string|max:100',
        ]);
        if ((int) $validated['into_vendor_id'] === $vendor->id) {
            throw ValidationException::withMessages(['into_vendor_id' => 'Choose another vendor to merge into.']);
        }

        $target = Vendor::findOrFail($validated['into_vendor_id']);

        DB::transaction(function () use ($vendor, $target, $validated) {
            $location = VendorLocation::firstOrCreate(['vendor_id' => $target->id, 'name' => trim($validated['location_name'])]);

            // The duplicate's own locations join the target (same name = same location).
            foreach ($vendor->locations()->get() as $old) {
                $same = VendorLocation::firstOrCreate(['vendor_id' => $target->id, 'name' => $old->name]);
                ExpenseLine::where('vendor_location_id', $old->id)->update(['vendor_location_id' => $same->id]);
            }

            ExpenseLine::where('vendor_id', $vendor->id)->whereNull('vendor_location_id')->update(['vendor_location_id' => $location->id]);
            ExpenseLine::where('vendor_id', $vendor->id)->update(['vendor_id' => $target->id]);
            VendorPayment::where('vendor_id', $vendor->id)->update(['vendor_id' => $target->id]);
            ExpenseOrder::where('vendor_id', $vendor->id)->update(['vendor_id' => $target->id]);

            $vendor->locations()->delete();
            $vendor->delete();
        });

        return $target->load('locations:id,vendor_id,name');
    }

    /** An older web app sends one "location" text. */
    private function fromLegacyLocation(array $validated): array
    {
        return filled($validated['location'] ?? null) ? [['name' => $validated['location']]] : [];
    }

    /** Keep listed locations (rename by id), add new ones, remove the rest unless a fuel line uses them. */
    private function syncLocations(Vendor $vendor, array $locations): void
    {
        $keep = [];
        foreach ($locations as $row) {
            $name = trim($row['name']);
            $existing = !empty($row['id']) ? $vendor->locations()->whereKey($row['id'])->first() : null;
            $existing ??= $vendor->locations()->where('name', $name)->first();
            if ($existing) {
                $existing->update(['name' => $name]);
                $keep[] = $existing->id;
            } else {
                $keep[] = $vendor->locations()->create(['name' => $name])->id;
            }
        }

        $removable = $vendor->locations()->whereNotIn('id', $keep)->get();
        foreach ($removable as $location) {
            if (ExpenseLine::where('vendor_location_id', $location->id)->exists()) {
                throw ValidationException::withMessages(['locations' => "{$location->name} is used on fuel orders and cannot be removed. Rename it instead."]);
            }
            $location->delete();
        }

        // The old text column mirrors the first location for older screens and exports.
        $vendor->update(['location' => $vendor->locations()->pluck('name')->first()]);
    }
}
