<?php

namespace App\Http\Controllers;

use App\Services\WorkspaceNotification;
use App\Services\WorkspaceNotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request)
    {
        return view('notifications.index', [
            'notifications' => $this->notifications($request)->orderByRaw('read_at IS NOT NULL')->latest()->paginate(20),
            'unreadCount' => $this->notifications($request)->whereNull('read_at')->count(),
        ]);
    }

    public function feed(Request $request, WorkspaceNotificationService $service)
    {
        $service->syncLowStock();
        $service->syncPlanUseAlerts();
        $items = $this->notifications($request)->orderByRaw('read_at IS NOT NULL')->latest()->limit(10)->get();

        return response()->json([
            'unread_count' => $this->notifications($request)->whereNull('read_at')->count(),
            'items' => $items->map(fn ($notification) => [
                'title' => $notification->data['title'], 'message' => $notification->data['message'],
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
        if ($data['kind'] === 'a3.minimum') {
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
        if (in_array($data['kind'], ['a3.plan_use.overuse', 'a3.plan_use.missing_out'], true)) {
            return redirect()->route('a3-report.index', [
                'date_from' => $data['month'],
                'date_to' => $data['date'],
                'source' => '',
                'filters' => json_encode(['part_no_erp' => [$data['part_no_erp']]]),
            ]);
        }

        return redirect()->route('sales-orders.index', ['period' => $data['period_id']]);
    }

    public function readAll(Request $request)
    {
        $this->notifications($request)->whereNull('read_at')->update(['read_at' => now()]);

        return $request->expectsJson() ? response()->noContent() : back()->with('success', 'Semua notifikasi ditandai dibaca.');
    }

    public function destroy(Request $request, string $notification)
    {
        $this->notifications($request)->whereKey($notification)->firstOrFail()->delete();

        return $request->expectsJson()
            ? response()->noContent()
            : redirect()->route('notifications.index')->with('success', 'Notifikasi dihapus.');
    }

    private function notifications(Request $request)
    {
        return $request->user()->notifications()->where('type', WorkspaceNotification::DATABASE_TYPE);
    }
}
