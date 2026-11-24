<?php

namespace App\Http\Controllers;

use App\Models\Supplier;
use App\Services\SupplierManagementService;
use Illuminate\Http\Request;

class SupplierController extends Controller
{
    public function index(Request $request)
    {
        $table = $this->masterTableOptions($request, ['name']);
        $request->validate(['q' => 'nullable|string|max:255']);
        $records = Supplier::query()->search($request->input('q'), ['name'])
            ->orderBy($table['sort'], $table['direction'])->orderBy('id')->paginate($table['perPage'])->withQueryString();

        return view('master.suppliers.index', compact('records'));
    }

    public function create()
    {
        return view('master.suppliers.create', ['record' => new Supplier]);
    }

    public function store(Request $request, SupplierManagementService $service)
    {
        $service->save($this->validated($request));

        return redirect()->route('suppliers.index')
            ->with('success', 'Supplier berhasil ditambahkan.');
    }

    public function edit(int $record)
    {
        return view('master.suppliers.edit', [
            'record' => Supplier::findOrFail($record),
        ]);
    }

    public function update(Request $request, int $record, SupplierManagementService $service)
    {
        Supplier::findOrFail($record);
        $service->save($this->validated($request, $record), $record);

        return redirect()->route('suppliers.index')
            ->with('success', 'Supplier berhasil diperbarui.');
    }

    public function destroy(Request $request, int $record, SupplierManagementService $service)
    {
        $request->validate(['confirmed' => ['required', 'accepted']]);
        $service->delete($record);

        return redirect()->route('suppliers.index')
            ->with('success', 'Supplier berhasil dihapus.');
    }

    private function validated(Request $request, ?int $id = null): array
    {
        if (is_string($request->input('name'))) {
            $request->merge(['name' => mb_strtoupper(trim($request->input('name')))]);
        }

        return $request->validate([
            'name' => [
                'required', 'string', 'max:255',
                function ($attribute, $value, $fail) use ($id) {
                    if (Supplier::whereRaw('UPPER(name) = ?', [$value])
                        ->when($id !== null, fn ($query) => $query->whereKeyNot($id))->exists()) {
                        $fail('Nama Supplier sudah digunakan.');
                    }
                },
            ],
        ], [], ['name' => 'nama Supplier']);
    }
}
