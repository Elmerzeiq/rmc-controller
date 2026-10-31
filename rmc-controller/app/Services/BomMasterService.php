<?php
namespace App\Services;

use App\Models\{BomItem,ImportBatch,PartFg,Material,Supplier};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BomMasterService {
 public function revision(): int { return (int)DB::table('bom_master_state')->where('id',1)->value('revision'); }

 public function assertRevision(?int $revision): void {
  $current=DB::table('bom_master_state')->where('id',1)->lockForUpdate()->value('revision');
  if($revision===null || (int)$current!==$revision)throw ValidationException::withMessages(['bom'=>'Master BOM berubah sejak preview. Buat preview baru atau reprocess.']);
 }

 public function changed(): void {
  DB::table('bom_master_state')->where('id',1)->increment('revision');
  app(CycleLockService::class)->invalidateAll();
 }

 public function reference(string $model,string $field,string $code,array $defaults,bool $allow) {
  $record=$model::where($field,$code)->first();
  if($record && $record->$field!==$code)throw ValidationException::withMessages(['bom'=>"Kode '$code' berbeda kapitalisasi dari master."]);
  if(!$record && $allow) {
   $record=$model::create([$field=>$code,...$defaults,'is_active'=>true]);
   app(AuditLogService::class)->record('master.import.create',$record,null,$record->toArray());
  }
  if(!$record || !$record->is_active)throw ValidationException::withMessages(['bom'=>"Master '$code' tidak tersedia/aktif. Ulangi preview."]);
  return $record;
 }

 public function saveImported(ImportBatch $batch,array $values,array $raw,bool $allow): BomItem {
  $values=collect($values)->only(array_values(ExcelHeaderMapper::BOM))->all();
  $fg=$this->reference(PartFg::class,'part_no_fg_erp',$values['part_no_fg_erp'],collect($values)->only(['div','model_name','model_code','part_no_fg'])->all()+['raw_values'=>$raw],$allow);
  $material=$this->reference(Material::class,'part_no_erp',$values['part_no_erp'],collect($values)->only(['part_no_old','category','status','snp'])->all(),$allow);
  $supplier=($values['supplier_raw']??null)===null?null:$this->reference(Supplier::class,'supplier_name',$values['supplier_raw'],[],$allow);
  $old=BomItem::where('is_current',true)->where('part_fg_id',$fg->id)->where('material_id',$material->id)->where('source',$values['source'])->where('supplier_id',$supplier?->id)->get();
  $previous=$old->first();
  $unitId=$material->unit_id??$previous?->unit_id;
  $unitRaw=$material->unit_raw??$material->unit?->unit_code??$previous?->unit_raw;
  foreach($old as $item)$item->update(['is_current'=>false,'is_active'=>false]);
  return BomItem::create([...$values,'planning_cycle_id'=>null,'import_batch_id'=>$batch->id,'part_fg_id'=>$fg->id,'material_id'=>$material->id,'supplier_id'=>$supplier?->id,'unit_id'=>$unitId,'unit_raw'=>$unitRaw,'raw_values'=>$raw,'is_current'=>true,'is_active'=>true]);
 }
}
