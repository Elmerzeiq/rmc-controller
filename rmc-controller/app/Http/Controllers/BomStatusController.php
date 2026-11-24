<?php

namespace App\Http\Controllers;

use App\Models\BomStatus;
use App\Services\BomStatusManagementService;
use Illuminate\Http\Request;

class BomStatusController extends Controller
{
    public function index(Request $request)
    {
        $table = $this->masterTableOptions($request, ['name']);
        $request->validate(['q' => 'nullable|string|max:255']);
        $records = BomStatus::query()->search($request->input('q'), ['name'])
            ->orderBy($table['sort'], $table['direction'])->orderBy('id')->paginate($table['perPage'])->withQueryString();

        return view('master.bom-statuses.index', compact('records'));
    }

    public function create()
    {
        return view('master.bom-statuses.create', ['record' => new BomStatus]);
    }

    public function store(Request $request, BomStatusManagementService $service)
    {
        $service->save($this->validated($request));

        return redirect()->route('bom-statuses.index')
            ->with('success', 'Status BOM berhasil ditambahkan.');
    }

    public function edit(int $record)
    {
        return view('master.bom-statuses.edit', [
            'record' => BomStatus::findOrFail($record),
        ]);
    }

    public function update(Request $request, int $record, BomStatusManagementService $service)
    {
        BomStatus::findOrFail($record);
        $service->save($this->validated($request, $record), $record);

        return redirect()->route('bom-statuses.index')
            ->with('success', 'Status BOM berhasil diperbarui.');
    }

    public function destroy(Request $request, int $record, BomStatusManagementService $service)
    {
        $request->validate(['confirmed' => ['required', 'accepted']]);
        $service->delete($record);

        return redirect()->route('bom-statuses.index')
            ->with('success', 'Status BOM berhasil dihapus.');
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
                    if (BomStatus::whereRaw('UPPER(name) = ?', [$value])
                        ->when($id !== null, fn ($query) => $query->whereKeyNot($id))->exists()) {
                        $fail('Nama Status BOM sudah digunakan.');
                    }
                },
            ],
        ], [], ['name' => 'nama Status BOM']);
    }
}
