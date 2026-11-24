<?php

namespace App\Http\Controllers;

use App\Http\Requests\UnitRequest;
use App\Models\Unit;
use App\Services\UnitManagementService;
use Illuminate\Http\Request;

class UnitController extends Controller
{
    public function index(Request $request)
    {
        $table = $this->masterTableOptions($request, ['code', 'name', 'is_active', 'bom_rows_count'], 'code');
        $request->validate(['q' => 'nullable|string|max:100', 'active' => 'nullable|in:0,1']);
        $units = Unit::query()
            ->search($request->input('q'), ['code', 'name'])
            ->when($request->filled('active'), fn ($query) => $query->where('is_active', $request->boolean('active')))
            ->withCount('bomRows')
            ->orderBy($table['sort'], $table['direction'])->orderBy('id')
            ->paginate($table['perPage'])
            ->withQueryString();

        return view('master.units.index', compact('units'));
    }

    public function create()
    {
        return view('master.units.create', ['unit' => new Unit(['is_active' => true])]);
    }

    public function store(UnitRequest $request, UnitManagementService $service)
    {
        $service->save($request->validated());

        return redirect()->route('units.index')->with('success', 'Unit berhasil ditambahkan.');
    }

    public function edit(Unit $unit)
    {
        return view('master.units.edit', compact('unit'));
    }

    public function update(UnitRequest $request, Unit $unit, UnitManagementService $service)
    {
        $service->save($request->validated(), $unit);

        return redirect()->route('units.index')->with('success', 'Unit berhasil diperbarui.');
    }

    public function destroy(Request $request, Unit $unit, UnitManagementService $service)
    {
        $request->validate(['confirmed' => ['required', 'accepted']]);
        $service->delete($unit);

        return redirect()->route('units.index')->with('success', 'Unit berhasil dihapus.');
    }
}
