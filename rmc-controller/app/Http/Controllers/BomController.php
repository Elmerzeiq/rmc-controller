<?php

namespace App\Http\Controllers;

use App\Http\Requests\BomRequest;
use App\Http\Requests\RevisionCommitRequest;
use App\Models\BomMaster;
use App\Models\Category;
use App\Models\PlanningState;
use App\Models\Unit;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use App\Services\BomStatusManagementService;
use App\Services\CustomerManagementService;
use App\Services\DivisionManagementService;
use App\Services\ExcelHeaderMapper;
use App\Services\ReportExportService;
use App\Services\SupplierManagementService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BomController extends Controller
{
    public function index(Request $request, ReportExportService $exports)
    {
        $table = $this->masterTableOptions($request, array_diff(array_values(ExcelHeaderMapper::BOM), ['validasi_so']), 'part_no_fg_erp');
        $request->validate([
            'source' => 'nullable|in:LOCAL,IMPORT',
            'q' => 'nullable|string|max:255',
            'active' => 'nullable|in:0,1',
            'filters' => 'nullable|json|max:60000',
            'column_options' => 'nullable|in:'.implode(',', array_values(ExcelHeaderMapper::BOM)),
        ]);
        $columnFilters = json_decode($request->input('filters') ?? '{}', true);
        validator(['columns' => $columnFilters], [
            'columns' => 'array:'.implode(',', array_values(ExcelHeaderMapper::BOM)),
            'columns.*' => 'array|max:1000',
            'columns.*.*' => 'string|max:1000',
        ])->validate();
        ['planning' => $planning] = $this->soValidationContext($request);
        $master = app(BomMasterService::class);
        $masterRevision = $master->revision();
        $query = BomMaster::query()->search($request->q, ['part_no_fg_erp', 'part_no_erp', 'part_name', 'specification', 'customer', 'supplier_raw']);
        if ($request->active === '0') {
            $query->where(fn ($q) => $q->where('is_current', false)->orWhere('is_active', false));
        } else {
            $query->currentMaster();
        }
        if ($request->filled('source')) {
            $query->source($request->source);
        }
        $baseQuery = clone $query;
        if ($request->filled('column_options')) {
            $columnOptions = [];
            foreach ([$request->input('column_options')] as $field) {
                $values = $field === 'validasi_so'
                    ? collect(['OK', 'CEK'])
                    : (clone $baseQuery)->select($field)->distinct()->get()->map(fn ($item) => $item->$field);
                $columnOptions[] = [
                    'field' => $field,
                    'options' => $values->map(function ($value) use ($field) {
                        $label = match (true) {
                            $value === null || $value === '' => '(Kosong)',
                            $field === 'price' => 'Rp '.BomMaster::formatPrice((string) $value),
                            $field === 'use' => BomMaster::formatUse((string) $value),
                            in_array($field, ['snp', 'ukuran_material'], true) => number_format((float) $value, 0, '.', ','),
                            default => (string) $value,
                        };

                        return ['value' => (string) ($value ?? ''), 'label' => $label];
                    })->unique('value', true)->values()->all(),
                ];
            }

            return response()->json(['options' => $columnOptions[0]['options']]);
        }

        foreach ($columnFilters as $field => $values) {
            if ($field === 'validasi_so') {
                $validated = $master->withSoValidation(
                    (clone $query)->select('part_no_fg_erp')->distinct()->get(), $planning,
                );
                $query->whereIn('part_no_fg_erp', $validated->whereIn('validasi_so', $values)->pluck('part_no_fg_erp'));

                continue;
            }
            $query->where(function ($filter) use ($field, $values) {
                $filter->whereIn($field, array_values(array_filter($values, fn ($value) => $value !== '')));
                if (in_array('', $values, true)) {
                    $filter->orWhereNull($field);
                    if (! in_array($field, ['price', 'snp', 'use', 'rasio_ng', 'ukuran_material'], true)) {
                        $filter->orWhere($field, '');
                    }
                }
            });
        }
        $query->orderBy($table['sort'], $table['direction'])->orderBy('part_no_erp')->orderBy('id');
        if ($request->boolean('export')) {
            return $exports->download(
                'master-bom',
                array_keys(ExcelHeaderMapper::BOM),
                $master->withSoValidation($query->get(), $planning)
                    ->map(fn ($item) => array_map(fn ($field) => $item->$field, array_values(ExcelHeaderMapper::BOM))),
                ExcelHeaderMapper::bomNumericColumns(),
                [
                    array_search('use', array_values(ExcelHeaderMapper::BOM), true)
                        => '#,##0.##############;[Red]-#,##0.##############',
                    array_search('rasio_ng', array_values(ExcelHeaderMapper::BOM), true)
                        => '#,##0.00;[Red]-#,##0.00',
                ],
            );
        }
        $records = $query->paginate($table['perPage'])->withQueryString();

        $records->setCollection($master->withSoValidation($records->getCollection(), $planning));

        $columnOptions = array_map(fn ($field) => ['field' => $field, 'options' => null], array_values(ExcelHeaderMapper::BOM));

        return view('master.bom.index', compact('records', 'masterRevision', 'planning', 'columnOptions', 'columnFilters'));
    }

    public function create()
    {
        return view('master.bom.create', $this->formData());
    }

    public function edit(BomMaster $bom)
    {
        abort_unless($bom->is_current && $bom->is_active, 422, 'BOM bukan versi master aktif.');

        return view('master.bom.edit', $this->formData($bom));
    }

    public function show(BomMaster $bom)
    {
        $masterRevision = app(BomMasterService::class)->revision();
        ['planning' => $planning] = $this->soValidationContext(request());
        $bom->load('batch');
        app(BomMasterService::class)->withSoValidation([$bom], $planning);

        return view('master.bom.show', compact('bom', 'masterRevision', 'planning'));
    }

    public function destroy(Request $request, BomMaster $bom, BomManagementService $service)
    {
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'confirmed' => ['required', 'accepted'],
        ]);
        $service->delete($bom, (int) $data['revision']);

        return redirect()->route('bom.index')->with('success', 'Data BOM berhasil dihapus.');
    }

    public function preview(BomRequest $request, BomManagementService $service, BomMasterService $master)
    {
        $revision = $master->revision();
        $data = $request->validated();
        $context = $service->validate($data);
        $token = (string) Str::uuid();
        $request->session()->put('bom_previews.'.$token, [
            'data' => $data,
            'revision' => $revision,
            'expires' => now()->addMinutes(30)->timestamp,
        ]);

        return view('master.bom.preview', $context + compact('data', 'token'));
    }

    public function deactivatePreview(Request $request, BomMaster $bom, BomMasterService $master)
    {
        abort_unless($bom->is_current && $bom->is_active, 422, 'BOM bukan versi master aktif.');
        $token = (string) Str::uuid();
        $request->session()->put('bom_previews.'.$token, [
            'deactivate' => $bom->id,
            'revision' => $master->revision(),
            'expires' => now()->addMinutes(30)->timestamp,
        ]);

        return view('master.bom.preview', ['old' => $bom, 'data' => null, 'fields' => [], 'token' => $token]);
    }

    public function commit(RevisionCommitRequest $request, BomManagementService $service)
    {
        $previewKey = 'bom_previews.'.$request->token;
        $preview = $request->session()->get($previewKey);
        if (! $preview || $preview['expires'] < now()->timestamp) {
            throw ValidationException::withMessages(['bom' => 'Preview kedaluwarsa.']);
        }
        if (isset($preview['deactivate'])) {
            $item = BomMaster::findOrFail($preview['deactivate']);
            $service->deactivate($item, (int) $preview['revision']);
        } else {
            $item = $service->save($preview['data'], (int) $preview['revision']);
        }
        $request->session()->forget($previewKey);

        return redirect()
            ->route('bom.show', $item)
            ->with('success', 'Master BOM tersimpan dan berlaku untuk seluruh periode.');
    }

    private function soValidationContext(Request $request): array
    {
        return ['planning' => PlanningState::current()];
    }

    private function formData(?BomMaster $bom = null): array
    {
        return [
            'bom' => $bom ?? new BomMaster,
            'categories' => Category::orderBy('name')->pluck('name')->all(),
            'referenceOptions' => [
                'div' => app(DivisionManagementService::class)->options(),
                'customer' => app(CustomerManagementService::class)->options(),
                'supplier_raw' => app(SupplierManagementService::class)->options(),
                'status' => app(BomStatusManagementService::class)->options(),
            ],
            'units' => Unit::active()->orderBy('code')->pluck('code')->all(),
        ];
    }
}
