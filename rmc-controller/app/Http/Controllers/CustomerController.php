<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Services\CustomerManagementService;
use Illuminate\Http\Request;

class CustomerController extends Controller
{
    public function index(Request $request)
    {
        $table = $this->masterTableOptions($request, ['name']);
        $request->validate(['q' => 'nullable|string|max:255']);
        $records = Customer::query()->search($request->input('q'), ['name'])
            ->orderBy($table['sort'], $table['direction'])->orderBy('id')->paginate($table['perPage'])->withQueryString();

        return view('master.customers.index', compact('records'));
    }

    public function create()
    {
        return view('master.customers.create', ['record' => new Customer]);
    }

    public function store(Request $request, CustomerManagementService $service)
    {
        $service->save($this->validated($request));

        return redirect()->route('customers.index')
            ->with('success', 'Customer berhasil ditambahkan.');
    }

    public function edit(int $record)
    {
        return view('master.customers.edit', [
            'record' => Customer::findOrFail($record),
        ]);
    }

    public function update(Request $request, int $record, CustomerManagementService $service)
    {
        Customer::findOrFail($record);
        $service->save($this->validated($request, $record), $record);

        return redirect()->route('customers.index')
            ->with('success', 'Customer berhasil diperbarui.');
    }

    public function destroy(Request $request, int $record, CustomerManagementService $service)
    {
        $request->validate(['confirmed' => ['required', 'accepted']]);
        $service->delete($record);

        return redirect()->route('customers.index')
            ->with('success', 'Customer berhasil dihapus.');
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
                    if (Customer::whereRaw('UPPER(name) = ?', [$value])
                        ->when($id !== null, fn ($query) => $query->whereKeyNot($id))->exists()) {
                        $fail('Nama Customer sudah digunakan.');
                    }
                },
            ],
        ], [], ['name' => 'nama Customer']);
    }
}
