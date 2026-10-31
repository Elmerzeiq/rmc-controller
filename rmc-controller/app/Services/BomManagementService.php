<?php
namespace App\Services;
use App\Models\{BomItem,PartFg,Material,Supplier,ImportBatch};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BomManagementService {
 public function __construct(private AuditLogService $audit,private BomMasterService $master) {}
 public function validate(array $data): array {
  $old=empty($data['bom_id'])?null:BomItem::findOrFail($data['bom_id']);
  if($old && (!$old->is_current || !$old->is_active))throw ValidationException::withMessages(['bom'=>'BOM bukan versi master aktif.']);
  $fields=[];$errors=[];$validator=app(ImportValidationService::class);
  foreach(ExcelHeaderMapper::BOM as $label=>$field) {
   $fields[$field]=in_array($field,['snp','use','rasio_ng'],true)
    ?$validator->number($data[$field]??null,$label,$errors,$field!=='use',true)
    :$validator->text($data[$field]??null,$label,$errors,in_array($field,['part_no_fg_erp','part_no_erp','source'],true));
  }
  $fields['source']=strtoupper($fields['source']??'');
  if(!in_array($fields['source'],['LOCAL','IMPORT'],true))$errors[]='SOURCE harus LOCAL atau IMPORT.';
  foreach([[PartFg::class,'part_no_fg_erp'],[Material::class,'part_no_erp'],[Supplier::class,'supplier_name']] as [$model,$field]) {
   $code=$fields[$field==='supplier_name'?'supplier_raw':$field]??null;
   if($code===null)continue;
   $record=$model::whereRaw('LOWER('.$field.') = ?',[mb_strtolower($code)])->first();
   if($record && $record->$field!==$code)$errors[]="Kode '$code' berbeda kapitalisasi dari master '".$record->$field."'.";
   elseif($record && !$record->is_active)$errors[]="Master '$code' nonaktif.";
  }
  if($errors)throw ValidationException::withMessages(['bom'=>$errors]);
  $duplicate=BomItem::currentMaster()->where('part_no_fg_erp',$fields['part_no_fg_erp'])->where('part_no_erp',$fields['part_no_erp'])->where('source',$fields['source'])->where('supplier_raw',$fields['supplier_raw'])->when($old,fn($q)=>$q->whereKeyNot($old->id))->exists();
  if($duplicate)throw ValidationException::withMessages(['bom'=>'Identitas FG, material, SOURCE dan supplier sudah dipakai master BOM aktif.']);
  return compact('old','fields');
 }
 public function save(array $data,int $revision): BomItem {
  return app(CycleLockService::class)->masters(fn()=>DB::transaction(function()use($data,$revision) {
   $this->master->assertRevision($revision);
   $ctx=$this->validate($data);$old=$ctx['old'];$fields=$ctx['fields'];$before=$old?->toArray();
   $raw=[];foreach(ExcelHeaderMapper::BOM as $field)$raw[]=$fields[$field]??null;
   $headers=array_keys(ExcelHeaderMapper::BOM);
   $batch=ImportBatch::create(['user_id'=>auth()->id(),'type'=>'BOM','mode'=>'master','status'=>'committed','filename'=>'Input manual master BOM','file_hash'=>hash('sha256',json_encode($data).microtime()),'bom_revision'=>$revision,'headers'=>$headers,'header_mapping'=>app(ExcelHeaderMapper::class)->map($headers,'BOM',[])['mapping'],'summary'=>['errors'=>[],'months'=>[],'ignored_headers'=>[],'totals'=>[],'removed_rows'=>[],'master_bom'=>true,'manual'=>true,'previous_item_id'=>$old?->id],'total_rows'=>1,'valid_rows'=>1,'failed_rows'=>0,'committed_at'=>now()]);
   $item=$this->master->saveImported($batch,$fields,$raw,true);
   if($old)$old->update(['is_current'=>false,'is_active'=>false]);
   $normalized=collect($fields)->only(array_values(ExcelHeaderMapper::BOM))->all();
   $batch->rows()->create(['line_number'=>2,'status'=>'committed','raw_values'=>$raw,'normalized_values'=>$normalized,'errors'=>[],'warnings'=>[],'differences'=>['before'=>$before,'after'=>$item->toArray()]]);
   $this->master->changed();$this->audit->record($old?'bom.revise':'bom.create',$item,$before,$item->toArray());
   return $item;
  },3));
 }
 public function deactivate(BomItem $item,int $revision): void {
  app(CycleLockService::class)->masters(fn()=>DB::transaction(function()use($item,$revision) {
   $this->master->assertRevision($revision);
   $item=BomItem::lockForUpdate()->findOrFail($item->id);
   if(!$item->is_current || !$item->is_active)throw ValidationException::withMessages(['bom'=>'BOM bukan versi master aktif.']);
   $before=$item->toArray();$item->update(['is_active'=>false]);
   $this->master->changed();$this->audit->record('bom.deactivate',$item,$before,$item->toArray());
  },3));
 }
}
