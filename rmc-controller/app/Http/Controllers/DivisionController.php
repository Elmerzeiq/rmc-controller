<?php

namespace App\Http\Controllers;

use App\Models\Division;
use App\Services\DivisionManagementService;
use Illuminate\Http\Request;

class DivisionController extends Controller
{
    public function index(Request $request)
    {
        $table = $this->masterTableOptions($request, ['name']);
        $request->validate(['q' => 'nullable|string|max:255']);
        $records = Division::query()->search($request->input('q'), ['name'])
            ->orderBy($table['sort'], $table['direction'])->orderBy('id')->paginate($table['perPage'])->withQueryString();

        return view('master.divisions.index', compact('records'));
    }

    public function create()
    {
        return view('master.divisions.create', ['record' => new Division]);
    }

    public function store(Request $request, DivisionManagementService $service)
    {
        $service->save($this->validated($request));

        return redirect()->route('divisions.index')
            ->with('success', 'DIV berhasil ditambahkan.');
    }

    public function edit(int $record)
    {
        return view('master.divisions.edit', [
            'record' => Division::findOrFail($record),
        ]);
    }

    public function update(Request $request, int $record, DivisionManagementService $service)
    {
        Division::findOrFail($record);
        $service->save($this->validated($request, $record), $record);

        return redirect()->route('divisions.index')
            ->with('success', 'DIV berhasil diperbarui.');
    }

    public function destroy(Request $request, int $record, DivisionManagementService $service)
    {
        $request->validate(['confirmed' => ['required', 'accepted']]);
        $service->delete($record);

        return redirect()->route('divisions.index')
            ->with('success', 'DIV berhasil dihapus.');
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
                    if (Division::whereRaw('UPPER(name) = ?', [$value])
                        ->when($id !== null, fn ($query) => $query->whereKeyNot($id))->exists()) {
                        $fail('Nama DIV sudah digunakan.');
                    }
                },
            ],
        ], [], ['name' => 'nama DIV']);
    }
}
