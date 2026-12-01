<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Client;
use Illuminate\Http\Request;

class ClientController extends Controller
{
    public function index()
    {
        return Client::all();
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'company_name' => 'required|string',
            'short_code' => 'nullable|string|max:5|unique:clients,short_code',
            'email' => 'nullable|email',
            'phone' => 'nullable|string',
            'allows_advance_invoice' => 'sometimes|boolean',
            'consignee_name' => 'nullable|string|max:255',
            'consignee_address' => 'nullable|string|max:1000',
            'consignee_tin' => 'nullable|string|max:50',
            'consignee_vrn' => 'nullable|string|max:50',
        ]);

        $client = Client::create($validated);

        return response()->json($client, 201);
    }

    public function show(Client $client)
    {
        return $client;
    }

    public function update(Request $request, Client $client)
    {
        $validated = $request->validate([
            'company_name' => 'sometimes|required|string',
            'short_code' => 'nullable|string|max:5|unique:clients,short_code,' . $client->id,
            'email' => 'nullable|email',
            'phone' => 'nullable|string',
            'allows_advance_invoice' => 'sometimes|boolean',
            'consignee_name' => 'nullable|string|max:255',
            'consignee_address' => 'nullable|string|max:1000',
            'consignee_tin' => 'nullable|string|max:50',
            'consignee_vrn' => 'nullable|string|max:50',
        ]);

        $client->update($validated);

        return $client;
    }

    public function destroy(Client $client)
    {
        $client->delete();

        return response()->json(null, 204);
    }
}