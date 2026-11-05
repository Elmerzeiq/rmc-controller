<?php

namespace App\Http\Controllers;

use App\Http\Requests\BomRequest;
use App\Http\Requests\RevisionCommitRequest;
use App\Models\BomMaster;
use App\Models\Category;
use App\Models\PlanningCycle;
use App\Models\Unit;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use App\Services\ExcelHeaderMapper;
use App\Services\ReportExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BomController extends Controller
{
    public function index(Request $request, ReportExportService $exports)
    {
        $request->validate([
            'source' => 'nullable|in:LOCAL,IMPORT',
            'q' => 'nullable|string|max:255',
            'active' => 'nullable|in:0,1',
        ]);
        ['cycles' => $cycles, 'cycle' => $cycle] = $this->soValidationContext($request);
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
        if ($request->boolean('export')) {
            return $exports->download(
                'master-bom',
                array_keys(ExcelHeaderMapper::BOM),
                $master->withSoValidation($query->orderBy('id')->get(), $cycle)
                    ->map(fn ($item) => array_map(fn ($field) => $item->$field, array_values(ExcelHeaderMapper::BOM))),
                ExcelHeaderMapper::bomNumericColumns(),
            );
        }
        $records = $query->orderBy('part_no_fg_erp')->orderBy('part_no_erp')->paginate(15)->withQueryString();

        $records->setCollection($master->withSoValidation($records->getCollection(), $cycle));

        return view('master.bom.index', compact('records', 'masterRevision', 'cycles', 'cycle'));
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
        ['cycle' => $cycle] = $this->soValidationContext(request());
        $bom->load('batch');
        app(BomMasterService::class)->withSoValidation([$bom], $cycle);

        return view('master.bom.show', compact('bom', 'masterRevision', 'cycle'));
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
            ->with('success', 'Master BOM tersimpan dan berlaku untuk seluruh siklus.');
    }

    private function soValidationContext(Request $request): array
    {
        $request->validate(['cycle' => 'nullable|integer|exists:planning_cycles,id']);
        $cycles = PlanningCycle::orderByDesc('id')->get();
        $cycle = $request->filled('cycle')
            ? $cycles->firstWhere('id', $request->integer('cycle'))
            : $cycles->firstWhere('is_active', true) ?? $cycles->first();

        return compact('cycles', 'cycle');
    }

    private function formData(?BomMaster $bom = null): array
    {
        return [
            'bom' => $bom ?? new BomMaster,
            'categories' => Category::orderBy('name')->pluck('name')->all(),
            'units' => Unit::active()->orderBy('code')->get()
                ->mapWithKeys(fn ($unit) => [$unit->code => $unit->code.' - '.$unit->name])->all(),
        ];
    }
}
