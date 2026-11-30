<?php

namespace App\Http\Controllers;

use App\Http\Requests\WarehouseRequest;
use App\Models\Warehouse;
use App\Services\WarehouseManagementService;
use Illuminate\Http\Request;

class WarehouseController extends Controller
{
    public function index(Request $request)
    {
        $table = $this->masterTableOptions($request, ['code', 'name', 'is_active', 'users_count'], 'code');
        $request->validate(['q' => 'nullable|string|max:100', 'active' => 'nullable|in:0,1']);
        $warehouses = Warehouse::query()
            ->search($request->input('q'), ['code', 'name', 'address'])
            ->when($request->filled('active'), fn ($query) => $query->where('is_active', $request->boolean('active')))
            ->withCount('users')->orderBy($table['sort'], $table['direction'])->orderBy('id')
            ->paginate($table['perPage'])->withQueryString();

        return view('master.warehouses.index', compact('warehouses'));
    }

    public function create()
    {
        return view('master.warehouses.create', ['warehouse' => new Warehouse(['is_active' => true])]);
    }

    public function store(WarehouseRequest $request, WarehouseManagementService $service)
    {
        $service->save($request->validated());

        return redirect()->route('warehouses.index')->with('success', 'Gudang berhasil ditambahkan.');
    }

    public function edit(Warehouse $warehouse)
    {
        return view('master.warehouses.edit', compact('warehouse'));
    }

    public function update(WarehouseRequest $request, Warehouse $warehouse, WarehouseManagementService $service)
    {
        $service->save($request->validated(), $warehouse);

        return redirect()->route('warehouses.index')->with('success', 'Gudang berhasil diperbarui.');
    }

    public function destroy(Request $request, Warehouse $warehouse, WarehouseManagementService $service)
    {
        $request->validate(['confirmed' => ['required', 'accepted']]);
        $service->delete($warehouse);

        return redirect()->route('warehouses.index')->with('success', 'Gudang berhasil dihapus.');
    }
}
