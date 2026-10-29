<?php
namespace App\Services;
use App\Models\{BomItem,BomPeriodValue,PartFg,Material,Unit,Supplier,PlanningCycle,ImportBatch};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
class BomManagementService {
 public function __construct(private AuditLogService $audit) {}
 public function validate(array $data): array {
  $cycle=PlanningCycle::active()->findOrFail($data['planning_cycle_id']);$old=empty($data['bom_id'])?null:BomItem::with(['periodValues'=>fn($q)=>$q->current()])->findOrFail($data['bom_id']);
  if($old) {
   if($old->planning_cycle_id!==$cycle->id||!$old->is_active||!$old->periodValues->count())throw ValidationException::withMessages(['bom'=>'BOM tidak aktif atau siklus berubah.']);
   if($old->periodValues->count()!==$cycle->periods()->count())throw ValidationException::withMessages(['bom'=>'BOM ini hanya aktif pada sebagian periode. Gunakan import revisi untuk mengubah periode terpilih.']);
  }
  $duplicate=BomItem::where('planning_cycle_id',$cycle->id)->where('part_fg_id',$data['part_fg_id'])->where('material_id',$data['material_id'])->where('source',$data['source'])->where('supplier_id',$data['supplier_id']??null)->where('is_active',true)->whereHas('periodValues',fn($q)=>$q->current())->when($old,fn($q)=>$q->whereKeyNot($old->id))->exists();
  if($duplicate)throw ValidationException::withMessages(['bom'=>'Identitas FG, material, SOURCE dan supplier sudah dipakai BOM aktif.']);
  $fg=PartFg::active()->findOrFail($data['part_fg_id']);$material=Material::active()->findOrFail($data['material_id']);$unit=Unit::active()->findOrFail($data['unit_id']);$supplier=empty($data['supplier_id'])?null:Supplier::active()->findOrFail($data['supplier_id']);
  $fields=[...collect($data)->except(['bom_id','months'])->all(),'part_no_fg_erp'=>$fg->part_no_fg_erp,'part_no_erp'=>$material->part_no_erp,'supplier_raw'=>$supplier?->supplier_name,'unit_raw'=>$unit->unit_code];
  return compact('cycle','old','fg','material','unit','supplier','fields');
 }
 public function save(array $data,int $revision): BomItem {
  return DB::transaction(function()use($data,$revision) {
   $cycle=PlanningCycle::lockForUpdate()->findOrFail($data['planning_cycle_id']);
   if((int)$cycle->revision!==$revision)throw ValidationException::withMessages(['bom'=>'Data berubah. Ulangi preview BOM.']);
   $ctx=$this->validate($data);$old=$ctx['old'];$fields=$ctx['fields'];$periods=$cycle->periods()->orderBy('month')->get();$before=$old?->toArray();
   $headers=array_keys(ExcelHeaderMapper::BOM);$raw=[];
   foreach(ExcelHeaderMapper::BOM as $field)$raw[]=$fields[$field]??null;
   foreach(['forecast','quantity'] as $group)foreach($periods as $p){$headers[]=($group==='forecast'?'FORECAST ':'').$p->month->format('M-y');$raw[]=$data['months'][$p->id][$group];}
   $batch=ImportBatch::create(['planning_cycle_id'=>$cycle->id,'user_id'=>auth()->id(),'type'=>'BOM','mode'=>$old?'revise':'continue','status'=>'committed','base_month'=>$cycle->base_month,'end_month'=>$cycle->end_month,'filename'=>'Input manual BOM','file_hash'=>hash('sha256',json_encode($data).microtime()),'cycle_revision'=>$revision,'headers'=>$headers,'header_mapping'=>app(ExcelHeaderMapper::class)->map($headers,'BOM',$periods->map(fn($p)=>$p->month->format('Y-m-d'))->all())['mapping'],'summary'=>['errors'=>[],'months'=>$periods->map(fn($p)=>$p->month->format('Y-m-d'))->all(),'ignored_headers'=>[],'totals'=>[],'removed_rows'=>[],'manual'=>true,'previous_item_id'=>$old?->id],'total_rows'=>1,'valid_rows'=>1,'failed_rows'=>0,'committed_at'=>now()]);
   if($old){$old->periodValues()->current()->update(['superseded_at'=>now()]);$old->update(['is_active'=>false]);}
   $item=BomItem::create([...$fields,'import_batch_id'=>$batch->id,'raw_values'=>$raw,'is_active'=>true]);
   $normalized=collect($fields)->except(['planning_cycle_id','part_fg_id','material_id','supplier_id','unit_id'])->all();$normalized['months']=[];
   foreach($periods as $p) {
    $v=$data['months'][$p->id];$item->periodValues()->create(['planning_period_id'=>$p->id,'forecast_fg'=>$v['forecast'],'material_requirement'=>$v['quantity']]);$normalized['months'][$p->month->format('Y-m-d')]=$v;
   }
   $batch->rows()->create(['line_number'=>2,'status'=>'committed','raw_values'=>$raw,'normalized_values'=>$normalized,'errors'=>[],'warnings'=>[],'differences'=>['before'=>$before,'after'=>$item->toArray()]]);
   if($old) {
    $active=BomPeriodValue::current()->whereHas('item',fn($q)=>$q->where('import_batch_id',$old->import_batch_id))->exists();
    $old->batch()->update(['status'=>$active?'partially_superseded':'superseded']);
   }
   $cycle->increment('revision');$this->audit->record($old?'bom.revise':'bom.create',$item,$before,$item->toArray());
   return $item;
  });
 }
 public function deactivate(BomItem $item,int $revision): void {
  DB::transaction(function()use($item,$revision) {
   $cycle=PlanningCycle::lockForUpdate()->findOrFail($item->planning_cycle_id);
   if((int)$cycle->revision!==$revision)throw ValidationException::withMessages(['bom'=>'Data berubah. Ulangi preview.']);
   $item=BomItem::lockForUpdate()->findOrFail($item->id);$before=$item->toArray();$item->update(['is_active'=>false]);$cycle->increment('revision');$this->audit->record('bom.deactivate',$item,$before,$item->toArray());
  });
 }
}

