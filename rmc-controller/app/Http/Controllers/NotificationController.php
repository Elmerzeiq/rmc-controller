<?php

namespace App\Http\Controllers;

use App\Models\PlanningPeriod;
use App\Services\WorkspaceNotification;
use App\Services\WorkspaceNotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    private const CATEGORIES = [
        'all' => 'Semua', 'so' => 'SO', 'bom' => 'BOM', 'a3' => 'A3',
        'calculation' => 'Calculation Material',
    ];

    private function categoryQuery($query, string $category)
    {
        return $query->when($category !== 'all', fn ($query) => $query->where('data->kind', 'like', $category.'.%'));
    }

    public function index(Request $request)
    {
        $filters = $request->validate([
            'category' => ['nullable', 'in:all,so,bom,a3,calculation'],
            'status' => ['nullable', 'in:all,unread,read'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $warehouseOnlyA3 = $request->user()->isWarehouseUser();
        $category = $warehouseOnlyA3 ? 'a3' : ($filters['category'] ?? 'all');
        $status = $filters['status'] ?? 'all';
        $search = trim($filters['q'] ?? '');
        $categories = $warehouseOnlyA3 ? ['a3' => 'A3'] : self::CATEGORIES;
        $counts = [];
        foreach ($categories as $key => $label) {
            $counts[$key] = $this->categoryQuery($this->notifications($request), $key)->whereNull('read_at')->count();
        }
        $query = $this->categoryQuery($this->notifications($request), $category);
        if ($status === 'unread') {
            $query->whereNull('read_at');
        } elseif ($status === 'read') {
            $query->whereNotNull('read_at');
        }
        if ($search !== '') {
            $query->where('data', 'like', '%'.$search.'%');
        }
        $notifications = $query->latest()->paginate(20)->withQueryString();
        $unreadCount = $counts[$category];
        $categoryTotal = $this->categoryQuery($this->notifications($request), $category)->count();

        return view('notifications.index', compact(
            'notifications', 'unreadCount', 'categories', 'category', 'status', 'search', 'counts', 'categoryTotal',
        ));
    }

    public function feed(Request $request, WorkspaceNotificationService $service)
    {
        $service->syncLowStock();
        $service->syncPlanUseAlerts();
        $items = $this->notifications($request)->orderByRaw('read_at IS NOT NULL')->latest()->limit(10)->get();

        foreach ($items as $item) {
            $item->data = WorkspaceNotification::presentation($item->data);
        }

        return response()->json([
            'unread_count' => $this->notifications($request)->whereNull('read_at')->count(),
            'items' => $items->map(fn ($notification) => [
                'title' => $notification->data['title'], 'message' => $notification->data['message'],
                'cards' => ! empty($notification->data['daily_summary']) ? [] : ($notification->data['cards'] ?? []),
                'details_url' => ! empty($notification->data['daily_summary']) ? route('notifications.index', ['category' => 'a3', 'q' => $notification->data['date']]) : null,
                'severity' => $notification->data['severity'] ?? 'info',
                'kind' => $notification->data['kind'], 'read' => $notification->read_at !== null,
                'time' => $notification->created_at->format('d/m/Y H:i'),
                'open_url' => route('notifications.open', $notification->id),
                'delete_url' => route('notifications.destroy', $notification->id),
                'changes' => array_map(
                    fn ($change) => $notification->data['kind'] === 'a3.changed'
                        ? WorkspaceNotification::a3ChangeDetails($change)
                        : WorkspaceNotification::soChangeDetails($change),
                    array_slice($notification->data['changes'] ?? [], 0, 3),
                ),
                'changes_count' => count($notification->data['changes'] ?? []),
            ]),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function open(Request $request, string $notification)
    {
        $item = $this->notifications($request)->whereKey($notification)->firstOrFail();
        $data = $item->data;
        $item->markAsRead();
        if (str_starts_with($data['kind'], 'bom.')) {
            return redirect()->route('bom.index');
        }
        if (str_starts_with($data['kind'], 'calculation.')) {
            return redirect()->route('calculation-import.index', [
                'period' => ! empty($data['month']) ? (PlanningPeriod::whereDate('month', $data['month'])->value('id') ?? 'all') : 'all',
                'source' => $data['source'] ?? '', 'q' => $data['part_no_erp'],
            ]);
        }        if ($data['kind'] === 'a3.minimum') {
            return redirect()->route('a3-report.index', [
                'date_from' => $data['month'], 'date_to' => $data['date'], 'source' => $data['source'],
                'filters' => json_encode(['part_no_erp' => [$data['part_no_erp']]]),
            ]);
        }
        if ($data['kind'] === 'a3.changed') {
            return redirect()->route('a3-report.index', [
                'date_from' => $data['month'],
                'date_to' => CarbonImmutable::parse($data['month'])->endOfMonth()->format('Y-m-d'),
                'source' => '',
            ]);
        }
        if ($data['kind'] === 'a3.plan_use.missing_out' && ! empty($data['daily_summary'])) {
            return redirect()->route('a3-report.index', [
                'date_from' => $data['month'], 'date_to' => $data['date'], 'source' => '',
                'filters' => json_encode(['part_no_erp' => array_values(array_unique(array_column($data['missing_materials'], 'part_no_erp')))]),
            ]);
        }
        if (in_array($data['kind'], ['a3.plan_use.overuse', 'a3.plan_use.missing_out'], true)) {
            return redirect()->route('a3-report.index', [
                'date_from' => $data['month'],
                'date_to' => $data['date'],
                'warehouse' => $data['warehouse_id'] ?? null,
                'source' => '',
                'filters' => json_encode(['part_no_erp' => [$data['part_no_erp']]]),
            ]);
        }

        return redirect()->route('sales-orders.index', ['period' => $data['period_id']]);
    }

    public function readAll(Request $request)
    {
        $request->validate(['category' => ['nullable', 'in:all,so,bom,a3,calculation']]);
        $this->categoryQuery($this->notifications($request), $request->input('category', 'all'))
            ->whereNull('read_at')->update(['read_at' => now()]);

        return $request->expectsJson() ? response()->noContent() : back()->with('success', 'Semua notifikasi ditandai dibaca.');
    }

    public function destroyAll(Request $request)
    {
        $data = $request->validate([
            'category' => ['required', 'in:all,so,bom,a3,calculation'],
            'confirmed' => ['required', 'accepted'],
        ]);
        $deleted = app(WorkspaceNotificationService::class)->dismissNotifications(
            $this->categoryQuery($this->notifications($request), $data['category']),
        );

        return redirect()->route('notifications.index', ['category' => $data['category']])
            ->with('success', $deleted.' notifikasi dihapus.');
    }

    public function destroy(Request $request, string $notification)
    {
        $query = $this->notifications($request)->whereKey($notification);
        (clone $query)->firstOrFail();
        app(WorkspaceNotificationService::class)->dismissNotifications($query);

        return $request->expectsJson()
            ? response()->noContent()
            : back()->with('success', 'Notifikasi dihapus.');
    }

    private function notifications(Request $request)
    {
        $notifications = $request->user()->notifications()->where('type', WorkspaceNotification::DATABASE_TYPE)
            ->whereNull('data->dismissed_at');
        if ($request->user()->isWarehouseUser()) {
            $notifications->where('data->kind', 'like', 'a3.%')
                ->where(function ($query) use ($request) {
                    $query->where('data->kind', '!=', 'a3.plan_use.overuse');
                    if ($request->user()->warehouse_id !== null) {
                        $query->orWhere('data->warehouse_id', (int) $request->user()->warehouse_id);
                    }
                });
        }

        return $notifications;
    }
}
