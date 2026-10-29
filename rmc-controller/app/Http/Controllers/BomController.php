<?php
namespace App\Http\Controllers;
use App\Models\{BomItem,PlanningCycle,PartFg,Material,Supplier,Unit};
use App\Http\Requests\{BomRequest,RevisionCommitRequest};
use App\Services\{BomManagementService,ReportExportService,ExcelHeaderMapper};
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
class BomController extends Controller {
 public function index(Request $request,ReportExportService $exports) {
  $request->validate(['cycle'=>'nullable|integer|exists:planning_cycles,id','source'=>'nullable|in:LOCAL,IMPORT','q'=>'nullable|string|max:255','active'=>'nullable|in:0,1']);
  $cycles=PlanningCycle::latest()->get();$cycle=$request->filled('cycle')?$cycles->firstWhere('id',$request->integer('cycle')):$cycles->firstWhere('is_active',true);$periods=$cycle?$cycle->periods()->orderBy('month')->get():collect();
  $query=BomItem::with(['material','partFg','supplier','periodValues'=>fn($q)=>$q->current()])->where('planning_cycle_id',$cycle?->id??0)->search($request->q,['part_no_fg_erp','part_no_erp','customer','supplier_raw']);
  if($request->active==='0')$query->where(fn($q)=>$q->where('is_active',false)->orWhereDoesntHave('periodValues',fn($v)=>$v->current()));
  else $query->where('is_active',true)->whereHas('periodValues',fn($q)=>$q->current());
  if($request->filled('source'))$query->source($request->source);
  if($request->boolean('export')) {
   $headers=array_keys(ExcelHeaderMapper::BOM);foreach(['FORECAST ',''] as $prefix)foreach($periods as $p)$headers[]=$prefix.$p->month->format('M-y');
   $rows=$query->orderBy('id')->get()->map(function($item)use($periods) {
    $row=[];foreach(ExcelHeaderMapper::BOM as $field)$row[]=$item->$field;
    $values=$item->periodValues->keyBy('planning_period_id');
    foreach(['forecast_fg','material_requirement'] as $field)foreach($periods as $p)$row[]=$values->get($p->id)?->$field;
    return $row;
   });
   return $exports->download('master-bom',$headers,$rows);
  }
  $records=$query->latest()->paginate(15)->withQueryString();return view('master.bom.index',compact('cycles','cycle','periods','records'));
 }
 private function formData(Request $request,?BomItem $bom=null): array {
  $cycles=PlanningCycle::active()->latest()->get();$cycle=$bom?$cycles->firstWhere('id',$bom->planning_cycle_id):($request->filled('cycle')?$cycles->firstWhere('id',$request->integer('cycle')):$cycles->first());
  return ['bom'=>$bom??new BomItem,'cycles'=>$cycles,'cycle'=>$cycle,'periods'=>$cycle?$cycle->periods()->orderBy('month')->get():collect(),'fgs'=>PartFg::active()->orderBy('part_no_fg_erp')->get(),'materials'=>Material::active()->orderBy('part_no_erp')->get(),'suppliers'=>Supplier::active()->orderBy('supplier_name')->get(),'units'=>Unit::active()->orderBy('unit_code')->get()];
 }
 public function create(Request $request) { return view('master.bom.create',$this->formData($request)); }
 public function edit(Request $request,BomItem $bom) { $bom->load(['periodValues'=>fn($q)=>$q->current()]);return view('master.bom.edit',$this->formData($request,$bom)); }
 public function show(BomItem $bom) { $bom->load(['periodValues.period','batch','partFg','material','supplier','unit']);return view('master.bom.show',compact('bom')); }
 public function preview(BomRequest $request,BomManagementService $service) {
  $data=$request->validated();$context=$service->validate($data);$token=(string)Str::uuid();
  $request->session()->put('bom_previews.'.$token,['data'=>$data,'revision'=>$context['cycle']->revision,'expires'=>now()->addMinutes(30)->timestamp]);
  return view('master.bom.preview',$context+compact('data','token'));
 }
 public function deactivatePreview(Request $request,BomItem $bom) {
  $cycle=$bom->cycle;$token=(string)Str::uuid();
  $request->session()->put('bom_previews.'.$token,['deactivate'=>$bom->id,'revision'=>$cycle->revision,'expires'=>now()->addMinutes(30)->timestamp]);
  return view('master.bom.preview',['old'=>$bom,'cycle'=>$cycle,'data'=>null,'fields'=>[],'token'=>$token]);
 }
 public function commit(RevisionCommitRequest $request,BomManagementService $service) {
  $key='bom_previews.'.$request->token;$p=$request->session()->get($key);
  if(!$p||$p['expires']<now()->timestamp)throw ValidationException::withMessages(['bom'=>'Preview kadaluarsa.']);
  if(isset($p['deactivate'])){$item=BomItem::findOrFail($p['deactivate']);$service->deactivate($item,(int)$p['revision']);}
  else $item=$service->save($p['data'],(int)$p['revision']);
  $request->session()->forget($key);return redirect()->route('bom.show',$item)->with('success','BOM tersimpan dengan riwayat perubahan.');
 }
}

