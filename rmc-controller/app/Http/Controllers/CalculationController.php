<?php
namespace App\Http\Controllers;
use App\Models\{PlanningCycle,Material,Supplier,CalculationInput,CalculationRun};
use App\Services\{CalculationService,ReportExportService};
use App\Http\Requests\{CalculationInputRequest,CalculationCommitRequest};
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
abstract class CalculationController extends Controller {
 protected string $source;
 protected function routeKey(): string { return 'calculations.'.strtolower($this->source); }
 protected function context(Request $request): array {
  $data=$request->validate(['cycle'=>'nullable|integer|exists:planning_cycles,id','period'=>'nullable|integer|exists:planning_periods,id','supplier'=>'nullable|integer|exists:suppliers,id','q'=>'nullable|string|max:255','basis'=>'nullable|in:SO,BOM,MARKETING']);
  $cycles=PlanningCycle::orderByDesc('id')->get();
  $cycle=$request->filled('cycle')?$cycles->firstWhere('id',(int)$request->cycle):$cycles->firstWhere('is_active',true);
  $basis=$data['basis']??'SO';
  $periods=$cycle?$cycle->periods()->orderBy('month')->get():collect();
  if($request->filled('period'))abort_unless($periods->contains('id',(int)$request->period),422,'Periode bukan anggota siklus terpilih.');
  return compact('cycles','cycle','basis','periods')+['source'=>$this->source,'routeKey'=>$this->routeKey(),'suppliers'=>Supplier::active()->orderBy('supplier_name')->get()];
 }
 public function index(Request $request,CalculationService $service,ReportExportService $exports) {
  $context=$this->context($request);$result=$context['cycle']?$service->build($context['cycle'],$this->source,$context['basis']):null;
  if($request->boolean('export')) { abort_unless($result,422);return $exports->calculation($result,$request->integer('period')?:null,$request->integer('supplier')?:null,$request->q); }
  $all=collect($result['rows']??[])->filter(function($periodRows)use($request) {
   $first=reset($periodRows);
   if($request->filled('q')&&!str_contains(mb_strtolower($first['material']->part_no_erp),mb_strtolower($request->q)))return false;
   if($request->filled('supplier')&&!collect($periodRows)->contains(fn($r)=>(int)($r['input']['supplier_id']??0)===$request->integer('supplier')))return false;
   return true;
  });
  $page=max(1,$request->integer('page',1));$rows=new LengthAwarePaginator($all->slice(($page-1)*12,12),$all->count(),12,$page,['path'=>$request->url(),'query'=>$request->query()]);
  $runs=$context['cycle']?CalculationRun::with('user')->where('planning_cycle_id',$context['cycle']->id)->source($this->source)->latest()->limit(8)->get():collect();
  return view('calculation.'.strtolower($this->source).'.index',$context+compact('result','rows','runs'));
 }
 public function edit(Request $request,Material $material,CalculationService $service) {
  $context=$this->context($request);abort_unless($context['cycle']&&$request->filled('period'),422,'Pilih siklus dan periode.');
  $period=$context['periods']->firstWhere('id',$request->integer('period'));
  $result=$service->build($context['cycle'],$this->source,$context['basis']);$row=$result['rows'][$material->id][$period->id]??null;abort_unless($row,404);
  $stocks=\App\Models\WarehouseStock::with('warehouse')->where('planning_cycle_id',$context['cycle']->id)->where('planning_period_id',$period->id)->where('material_id',$material->id)->source($this->source)->get()->keyBy(fn($s)=>$s->warehouse->warehouse_code);
  return view('calculation.input',$context+compact('row','period','material','stocks'));
 }
 public function preview(CalculationInputRequest $request,CalculationService $service) {
  $data=$request->validated();$cycle=PlanningCycle::findOrFail($data['planning_cycle_id']);$preview=$service->previewInput($cycle,$this->source,$data['basis'],$data);
  $token=(string)Str::uuid();$request->session()->put('calculation_previews.'.$token,['data'=>$data,'cycle'=>$cycle->id,'source'=>$this->source,'revision'=>$preview['revision'],'expires'=>now()->addMinutes(30)->timestamp]);
  return view('calculation.preview',$preview+['token'=>$token,'routeKey'=>$this->routeKey()]);
 }
 public function commit(CalculationCommitRequest $request,CalculationService $service) {
  $key='calculation_previews.'.$request->token;$preview=$request->session()->get($key);
  if(!$preview||$preview['expires']<now()->timestamp||$preview['source']!==$this->source)throw ValidationException::withMessages(['input'=>'Preview kadaluarsa. Ulangi pengisian.']);
  $cycle=PlanningCycle::active()->findOrFail($preview['cycle']);$service->commitInput($cycle,$this->source,$preview['data']['basis'],$preview['data'],(int)$preview['revision']);$request->session()->forget($key);
  return redirect()->route($this->routeKey().'.index',['cycle'=>$cycle->id,'basis'=>$preview['data']['basis']])->with('success','Input tersimpan. PO BEFORE seluruh bulan berikutnya dihitung kembali.');
 }
 public function run(Request $request,CalculationService $service) {
  $data=$request->validate(['planning_cycle_id'=>'required|integer|exists:planning_cycles,id','basis'=>'required|in:SO,BOM,MARKETING']);
  $cycle=PlanningCycle::active()->findOrFail($data['planning_cycle_id']);$run=$service->run($cycle,$this->source,$data['basis']);
  return redirect()->route('calculation-runs.show',$run)->with('success','Snapshot hasil kalkulasi berhasil disimpan.');
 }
}

