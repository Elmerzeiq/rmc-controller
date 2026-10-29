<?php
namespace App\Http\Controllers;
use App\Models\{PlanningCycle,PartFg,ForecastMarketing,ImportBatch};
use App\Services\{ReportExportService,AuditLogService};
use App\Http\Requests\{ForecastRequest,RevisionCommitRequest};
use Illuminate\Http\Request;
use Illuminate\Support\{Facades\DB,Str};
use Illuminate\Validation\ValidationException;
class ForecastMarketingController extends Controller {
 public function index(Request $request,ReportExportService $exports) {
  $request->validate(['cycle'=>'nullable|integer|exists:planning_cycles,id','q'=>'nullable|string|max:255']);
  $cycles=PlanningCycle::latest()->get();$cycle=$request->filled('cycle')?$cycles->firstWhere('id',$request->integer('cycle')):$cycles->firstWhere('is_active',true);$periods=$cycle?$cycle->periods()->orderBy('month')->get():collect();
  $query=PartFg::whereHas('forecasts',fn($q)=>$q->current()->where('planning_cycle_id',$cycle?->id??0))->with(['forecasts'=>fn($q)=>$q->current()->where('planning_cycle_id',$cycle?->id??0)])->search($request->q,['part_no_fg_erp','model_name','part_name'])->orderBy('part_no_fg_erp');
  if($request->boolean('export'))return $exports->download('forecast-marketing',['PART NO FG ERP',...$periods->map(fn($p)=>$p->month->format('M-y'))->all()],$query->get()->map(function($fg)use($periods){$v=$fg->forecasts->keyBy('planning_period_id');return [$fg->part_no_fg_erp,...$periods->map(fn($p)=>$v->get($p->id)?->quantity)->all()];}),range(1,$periods->count()));
  $fgs=$query->paginate(20)->withQueryString();return view('forecast-marketing.index',compact('cycles','cycle','periods','fgs'));
 }
 public function create(Request $request) {
  $cycles=PlanningCycle::active()->latest()->get();$cycle=$request->filled('cycle')?$cycles->firstWhere('id',$request->integer('cycle')):$cycles->first();
  $periods=$cycle?$cycle->periods()->orderBy('month')->get():collect();$fgs=PartFg::active()->orderBy('part_no_fg_erp')->get();return view('forecast-marketing.form',compact('cycles','cycle','periods','fgs'));
 }
 public function preview(ForecastRequest $request) {
  $data=$request->validated();$cycle=PlanningCycle::findOrFail($data['planning_cycle_id']);$period=$cycle->periods()->findOrFail($data['planning_period_id']);$fg=PartFg::findOrFail($data['part_fg_id']);
  $old=ForecastMarketing::current()->where(collect($data)->except('quantity')->all())->first();$token=(string)Str::uuid();
  $request->session()->put('forecast_previews.'.$token,['data'=>$data,'revision'=>$cycle->revision,'expires'=>now()->addMinutes(30)->timestamp]);
  return view('forecast-marketing.preview',compact('data','cycle','period','fg','old','token'));
 }
 public function commit(RevisionCommitRequest $request,AuditLogService $audit) {
  $key='forecast_previews.'.$request->token;$p=$request->session()->get($key);
  if(!$p||$p['expires']<now()->timestamp)throw ValidationException::withMessages(['forecast'=>'Preview kadaluarsa.']);
  DB::transaction(function()use($p,$audit) {
   $data=$p['data'];$cycle=PlanningCycle::active()->lockForUpdate()->findOrFail($data['planning_cycle_id']);if((int)$cycle->revision!==(int)$p['revision'])throw ValidationException::withMessages(['forecast'=>'Data berubah. Ulangi preview.']);
   $period=$cycle->periods()->findOrFail($data['planning_period_id']);$fg=PartFg::active()->findOrFail($data['part_fg_id']);
   $old=ForecastMarketing::current()->where(collect($data)->except('quantity')->all())->first();$before=$old?->toArray();
   if($old)$old->update(['superseded_at'=>now()]);
   $month=$period->month->format('Y-m-d');$raw=[$fg->part_no_fg_erp,$data['quantity']];
   $batch=ImportBatch::create(['planning_cycle_id'=>$cycle->id,'user_id'=>auth()->id(),'type'=>'FORECAST','mode'=>$old?'revise':'continue','status'=>'committed','base_month'=>$month,'end_month'=>$month,'filename'=>'Input manual Forecast Marketing','file_hash'=>hash('sha256',json_encode($data).microtime()),'cycle_revision'=>$cycle->revision,'headers'=>['PART NO FG ERP',$period->month->format('M-y')],'header_mapping'=>[],'summary'=>['errors'=>[],'months'=>[$month],'ignored_headers'=>[],'totals'=>[],'removed_rows'=>[],'manual'=>true],'total_rows'=>1,'valid_rows'=>1,'failed_rows'=>0,'committed_at'=>now()]);
   $forecast=ForecastMarketing::create([...$data,'import_batch_id'=>$batch->id,'raw_values'=>$raw]);
   $batch->rows()->create(['line_number'=>2,'status'=>'committed','raw_values'=>$raw,'normalized_values'=>['part_no_fg_erp'=>$fg->part_no_fg_erp,'months'=>[$month=>['quantity'=>$data['quantity']]]],'errors'=>[],'warnings'=>[],'differences'=>['before'=>$before,'after'=>$forecast->toArray()]]);
   $cycle->increment('revision');$audit->record($old?'forecast.revise':'forecast.create',$forecast,$before,$forecast->toArray());
   if($old) { $active=ForecastMarketing::current()->where('import_batch_id',$old->import_batch_id)->exists();$old->batch()->update(['status'=>$active?'partially_superseded':'superseded']); }
  });$request->session()->forget($key);
  return redirect()->route('forecast-marketing.index',['cycle'=>$p['data']['planning_cycle_id']])->with('success','Forecast tersimpan dengan versi baru.');
 }
 public function history(Request $request) {
  $query=ForecastMarketing::with(['partFg','period','batch.user'])->when($request->filled('cycle'),fn($q)=>$q->where('planning_cycle_id',$request->integer('cycle')));
  $forecasts=$query->latest()->paginate(30)->withQueryString();return view('forecast-marketing.history',compact('forecasts'));
 }
}

