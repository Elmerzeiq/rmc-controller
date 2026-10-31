<?php
namespace App\Http\Controllers;
use App\Models\{Unit,PlanningCycle};
use App\Services\{AuditLogService,CycleLockService,ReportExportService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
abstract class MasterController extends Controller {
 protected string $key;
 protected function config(): array { return config('masters.'.$this->key); }
 protected function model(): string { return 'App\\Models\\'.$this->config()['model']; }
 protected function context(array $extra=[]): array { return [...$extra,'meta'=>$this->config(),'routeKey'=>$this->key,'units'=>Unit::active()->orderBy('unit_code')->get()]; }
 public function index(Request $request) {
  $meta=$this->config(); $columns=array_keys($meta['fields']);
  $request->validate(['q'=>'nullable|string|max:255','active'=>'nullable|in:0,1','sort'=>['nullable',\Illuminate\Validation\Rule::in($columns)],'direction'=>'nullable|in:asc,desc','export'=>'nullable|boolean']);
  $sort=in_array($request->sort,$columns)?$request->sort:$meta['code'];
  $query=$this->model()::query()->search($request->string('q')->toString(),array_filter($columns,fn($c)=>$c!=='unit_id'));
  if(in_array($request->active,['0','1'],true)) $query->where('is_active',$request->active);
  if($request->boolean('export')) return app(ReportExportService::class)->download($this->key,[...array_column(array_values($meta['fields']),0),'Aktif'], $query->orderBy($sort)->get()->map(fn($row)=>[...array_map(fn($f)=>$row->$f,$columns),$row->is_active?'Ya':'Tidak'])->all());
  $records=$query->orderBy($sort,$request->direction==='desc'?'desc':'asc')->paginate(20)->withQueryString();
  return view('master.'.$meta['view'].'.index',$this->context(compact('records')));
 }
 public function create() { return view('master.'.$this->config()['view'].'.create',$this->context(['record'=>new ($this->model())])); }
 public function edit($record) { return view('master.'.$this->config()['view'].'.edit',$this->context(compact('record'))); }
 public function show($record) {
  $history=\App\Models\AuditLog::with('user')->where('entity_type',get_class($record))->where('entity_id',$record->id)->latest()->paginate(10);
  return view('master.'.$this->config()['view'].'.show',$this->context(compact('record','history')));
 }
 protected function persist(array $data, $record=null) {
  return app(CycleLockService::class)->masters(function () use ($data,$record) {
   return DB::transaction(function () use ($data,$record) {
    $record=$record?$record->newQuery()->lockForUpdate()->findOrFail($record->id):new ($this->model());
    $before=$record->exists?$record->toArray():null; $code=$this->config()['code'];
    if($record->exists && $record->$code!==$data[$code]) {
     $linked=match($this->key) {
      'customers'=>$record->salesOrderRows()->exists(),
      'part_fgs'=>$record->salesOrderRows()->exists()||$record->bomItems()->exists(),
      'materials','suppliers'=>$record->bomItems()->exists()||$record->calculationInputs()->exists(),
      'units'=>$record->materials()->exists()||$record->bomItems()->exists(),
      'warehouses'=>$record->stocks()->exists()||in_array($record->warehouse_code,['WH1','WH2']),default=>false
     };
     if($linked) throw ValidationException::withMessages([$code=>'Kode/nama kunci sudah dipakai. Buat master baru untuk mempertahankan referensi historis.']);
    }
    if($this->key==='warehouses' && in_array($record->warehouse_code,['WH1','WH2']) && !$data['is_active']) throw ValidationException::withMessages(['is_active'=>'WH1 dan WH2 diperlukan untuk input stok.']);
    if($this->key==='materials' && !empty($data['unit_id'])) $data['unit_raw']=Unit::findOrFail($data['unit_id'])->unit_code;
    $record->fill($data)->save(); app(\App\Services\BomMasterService::class)->changed();
    app(AuditLogService::class)->record($before?'master.update':'master.create',$record,$before,$record->toArray());
    return redirect()->route($this->key.'.show',$record)->with('success','Master berhasil disimpan.');
   });
  });
 }
 public function destroy($record) {
  return $this->persist([...collect($record->toArray())->only([...array_keys($this->config()['fields']),'is_active'])->all(),'is_active'=>false],$record);
 }
}

