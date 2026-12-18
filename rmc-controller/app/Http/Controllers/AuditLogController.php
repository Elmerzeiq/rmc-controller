<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuditLogController extends Controller
{
    public function index(Request $request)
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'details' => ['nullable', 'integer', 'min:1'],
        ]);
        $activity = DB::connection()->getQueryGrammar()->wrap('after->_audit_activity_id');
        $representatives = AuditLog::query()
            ->when($request->filled('q'), fn ($query) => $query->where('action', 'like', '%'.$request->q.'%'))
            ->selectRaw('MAX(id) as id')->groupByRaw($activity)
            ->groupByRaw('CASE WHEN '.$activity.' IS NULL THEN id ELSE NULL END');
        $logs = AuditLog::with('user')->whereIn('id', $representatives)
            ->orderByDesc('id')->paginate(30)->withQueryString();
        $counts = AuditLog::whereIn('after->_audit_activity_id', $logs->pluck('activity_id')->filter())
            ->selectRaw($activity.' as audit_group, COUNT(*) as total')->groupByRaw($activity)
            ->pluck('total', 'audit_group');
        foreach ($logs as $log) {
            $log->setAttribute('activity_count', $log->activity_id ? (int) $counts->get($log->activity_id, 1) : 1);
        }
        $selectedActivity = $request->filled('details')
            ? AuditLog::findOrFail((int) $request->input('details')) : null;
        $details = $selectedActivity ? AuditLog::with('user')
            ->when($selectedActivity->activity_id,
                fn ($query) => $query->where('after->_audit_activity_id', $selectedActivity->activity_id),
                fn ($query) => $query->whereKey($selectedActivity->id))
            ->orderBy('id')->paginate(30, ['*'], 'detail_page')->withQueryString() : null;

        return view('reports.audit', compact('logs', 'selectedActivity', 'details'));
    }
}