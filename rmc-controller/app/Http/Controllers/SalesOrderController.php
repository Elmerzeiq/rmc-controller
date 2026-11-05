<?php

namespace App\Http\Controllers;

use App\Http\Requests\SalesOrderRequest;
use App\Models\PlanningState;
use App\Models\SalesOrderRow;
use App\Services\BomMasterService;
use App\Services\ExcelHeaderMapper;
use App\Services\PlanningPeriodService;
use App\Services\ReportExportService;
use App\Services\SalesOrderDataService;
use App\Services\SalesOrderManagementService;
use App\Services\SalesOrderManualService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SalesOrderController extends Controller
{
    public function create(Request $request)
    {
        $request->validate(['base_month' => 'nullable|date_format:Y-m', 'end_month' => 'nullable|date_format:Y-m|after_or_equal:base_month', 'mode' => 'nullable|in:upsert,continue,revise']);
        $planning = PlanningState::current();
        $baseMonth = $request->old('base_month', $request->input('base_month', now()->format('Y-m')));
        $endMonth = $request->old('end_month', $request->input('end_month') ?: $baseMonth);
        $mode = $request->old('mode', $request->input('mode', 'upsert'));
        $periods = app(PlanningPeriodService::class)->selected($baseMonth, $endMonth);
        $order = new SalesOrderRow;
        $quantities = [];

        return view('sales-orders.create', compact('planning', 'periods', 'order', 'quantities', 'baseMonth', 'endMonth', 'mode'));
    }

    public function edit(Request $request, SalesOrderRow $salesOrder, SalesOrderManualService $service)
    {
        $request->validate(['base_month' => 'nullable|date_format:Y-m', 'end_month' => 'nullable|date_format:Y-m|after_or_equal:base_month', 'mode' => 'nullable|in:upsert,continue,revise']);

        return view('sales-orders.edit', [
            ...$service->editData($salesOrder, $request->input('base_month'), $request->input('end_month')),
            'order' => $salesOrder, 'mode' => $request->old('mode', $request->input('mode', 'upsert')),
        ]);
    }

    public function preview(SalesOrderRequest $request, SalesOrderManualService $service, BomMasterService $master)
    {
        $bomRevision = $master->revision();
        $data = $request->validated();
        $context = $service->validate($data);
        $token = (string) Str::uuid();
        $request->session()->put('so_previews.'.$token, [
            'data' => $data,
            'bom_revision' => $bomRevision,
            'expires' => now()->addMinutes(30)->timestamp,
        ]);

        return view('sales-orders.preview', $context + compact('token'));
    }

    public function commit(Request $request, SalesOrderManualService $service)
    {
        $preview = null;
        try {
            $data = $request->validate([
                'token' => ['required', 'uuid'],
                'confirmed' => ['required', 'accepted'],
            ]);
            $key = 'so_previews.'.$data['token'];
            $preview = $request->session()->get($key);
            if (! $preview || $preview['expires'] < now()->timestamp) {
                throw ValidationException::withMessages(['sales_order' => 'Preview SO kedaluwarsa. Buat preview baru.']);
            }
            $order = $service->save($preview['data'], (int) $preview['bom_revision']);
            $request->session()->forget($key);
        } catch (ValidationException $error) {
            throw $error->redirectTo(route('sales-orders.index'));
        }

        return redirect()->route('sales-orders.index')
            ->with('success', 'SO tersimpan. Kebutuhan material pada BOM Conversion sudah mengikuti data terbaru.');
    }

    public function destroy(Request $request, SalesOrderRow $salesOrder, SalesOrderManagementService $service)
    {
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'confirmed' => ['required', 'accepted'],
            'period' => ['nullable', 'integer', 'exists:planning_periods,id'],
            'q' => ['nullable', 'string', 'max:255'],
        ]);
        $service->delete($salesOrder, (int) $data['revision'], isset($data['period']) ? (int) $data['period'] : null);

        return redirect()->route('sales-orders.index', array_filter([

            'period' => $data['period'] ?? null,
            'q' => $data['q'] ?? null,
        ], fn ($value) => $value !== null && $value !== ''))
            ->with('success', 'Data SO pada periode yang dipilih berhasil dihapus.');
    }

    public function index(Request $request, SalesOrderDataService $orders, ReportExportService $exports)
    {
        $data = $request->validate([

            'period' => 'nullable|integer|exists:planning_periods,id',
            'q' => 'nullable|string|max:255',
            'export' => 'nullable|boolean',
            'page' => 'nullable|integer|min:1',
        ]);
        $planning = PlanningState::current();
        $periods = $planning->periods()->orderBy('month')->get();
        if ($request->filled('period')) {
            abort_unless(
                $periods->contains('id', $request->integer('period')),
                422,
                'Bulan forecast tidak tersedia.',
            );
        }
        $selectedPeriods = $request->filled('period') ? $periods->where('id', $request->integer('period')) : $periods;
        $periodIds = $selectedPeriods->pluck('id')->all();
        $soFields = ExcelHeaderMapper::SO;
        $query = $planning ? $orders->items($planning, $periodIds, $data['q'] ?? null) : null;
        if ($request->boolean('export')) {
            abort_unless($query, 422, 'Belum ada periode. Tambahkan SO terlebih dahulu.');
            $headers = [
                ...array_keys($soFields),
                ...$selectedPeriods->map(fn ($period) => $period->month->format('M-y'))->all(),
            ];
            $values = (function () use ($orders, $query, $planning, $periodIds, $soFields, $selectedPeriods) {
                foreach ($orders->all($query, $planning, $periodIds) as $row) {
                    $values = [];
                    foreach ($soFields as $field) {
                        $values[] = $row['order']->$field;
                    }
                    foreach ($selectedPeriods as $period) {
                        $values[] = $row['months'][$period->id];
                    }
                    yield $values;
                }
            })();

            return $exports->download('data-so', $headers, $values,
                count($headers) > 7 ? range(7, count($headers) - 1) : [],
            );
        }
        $summary = [
            'customers' => $query ? (clone $query)->distinct()->count('so.customer_code') : 0,
            'fgs' => $query ? (clone $query)->distinct()->count('so.erp_no') : 0,
        ];
        $rows = $query ? $query->paginate(20)->withQueryString() : new LengthAwarePaginator([], 0, 20);
        if ($query) {
            $rows->setCollection($orders->present($rows->getCollection(), $planning, $periodIds));
        }

        return view('sales-orders.index', compact(
            'planning', 'periods', 'selectedPeriods', 'soFields', 'summary', 'rows',
        ));
    }
}
