<?php
namespace App\Http\Controllers;
use App\Models\BomItem;
use App\Http\Requests\{BomRequest,RevisionCommitRequest};
use App\Services\{BomManagementService,BomMasterService,ReportExportService,ExcelHeaderMapper};
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
class BomController extends Controller {
 public function index(Request $request,ReportExportService $exports) {
  $request->validate(['source'=>'nullable|in:LOCAL,IMPORT','q'=>'nullable|string|max:255','active'=>'nullable|in:0,1']);
  $query=BomItem::with(['material','partFg','supplier'])->search($request->q,['part_no_fg_erp','part_no_erp','customer','supplier_raw']);
  if($request->active==='0')$query->where(fn($q)=>$q->where('is_current',false)->orWhere('is_active',false));
  else $query->currentMaster();
  if($request->filled('source'))$query->source($request->source);
  if($request->boolean('export'))return $exports->download('master-bom',array_keys(ExcelHeaderMapper::BOM),$query->orderBy('id')->get()->map(fn($item)=>array_map(fn($field)=>$item->$field,array_values(ExcelHeaderMapper::BOM))),[13,14,15]);
  $records=$query->orderBy('part_no_fg_erp')->orderBy('part_no_erp')->paginate(15)->withQueryString();
  return view('master.bom.index',compact('records'));
 }
 private function formData(?BomItem $bom=null): array {
  return ['bom'=>$bom??new BomItem];
 }
 public function create() { return view('master.bom.create',$this->formData()); }
 public function edit(BomItem $bom) { abort_unless($bom->is_current&&$bom->is_active,422,'BOM bukan versi master aktif.');return view('master.bom.edit',$this->formData($bom)); }
 public function show(BomItem $bom) { $bom->load(['periodValues.period','batch','partFg','material','supplier','unit']);return view('master.bom.show',compact('bom')); }
 public function preview(BomRequest $request,BomManagementService $service,BomMasterService $master) {
  $revision=$master->revision();$data=$request->validated();$context=$service->validate($data);$token=(string)Str::uuid();
  $request->session()->put('bom_previews.'.$token,['data'=>$data,'revision'=>$revision,'expires'=>now()->addMinutes(30)->timestamp]);
  return view('master.bom.preview',$context+compact('data','token'));
 }
 public function deactivatePreview(Request $request,BomItem $bom,BomMasterService $master) {
  abort_unless($bom->is_current&&$bom->is_active,422,'BOM bukan versi master aktif.');$token=(string)Str::uuid();
  $request->session()->put('bom_previews.'.$token,['deactivate'=>$bom->id,'revision'=>$master->revision(),'expires'=>now()->addMinutes(30)->timestamp]);
  return view('master.bom.preview',['old'=>$bom,'data'=>null,'fields'=>[],'token'=>$token]);
 }
 public function commit(RevisionCommitRequest $request,BomManagementService $service) {
  $key='bom_previews.'.$request->token;$p=$request->session()->get($key);
  if(!$p||$p['expires']<now()->timestamp)throw ValidationException::withMessages(['bom'=>'Preview kedaluwarsa.']);
  if(isset($p['deactivate'])){$item=BomItem::findOrFail($p['deactivate']);$service->deactivate($item,(int)$p['revision']);}
  else $item=$service->save($p['data'],(int)$p['revision']);
  $request->session()->forget($key);return redirect()->route('bom.show',$item)->with('success','Master BOM tersimpan dan berlaku untuk seluruh siklus.');
 }
}
