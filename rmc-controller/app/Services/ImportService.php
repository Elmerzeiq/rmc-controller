<?php
namespace App\Services;
use App\Models\{ImportBatch,ImportBatchRow,PlanningCycle,PlanningPeriod,Customer,PartFg,Material,Supplier,Unit,SalesOrderRow,SalesOrderQuantity,BomItem,BomPeriodValue,ForecastMarketing};
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Storage,Log};
use Illuminate\Validation\ValidationException;
use Throwable;
class ImportService {
 public function __construct(protected ExcelHeaderMapper $mapper,protected PlanningPeriodService $periods,protected WorkbookService $workbook,protected ImportValidationService $validator,protected ImportDiffService $diff,protected AuditLogService $audit) {}
 protected function references(): array {
  return [
   'customers'=>Customer::all()->keyBy('customer_code'),'fgs'=>PartFg::all()->keyBy('part_no_fg_erp'),
   'materials'=>Material::all()->keyBy('part_no_erp'),'suppliers'=>Supplier::all()->keyBy('supplier_name'),'units'=>Unit::all()->keyBy('unit_code'),
  ];
 }
 public function preview(string $type,array $data,UploadedFile|string $file,?string $filename=null): ImportBatch {
  $path=is_string($file)?$file:$file->getRealPath(); $filename??=is_string($file)?basename($file):$file->getClientOriginalName();
  try { $book=$this->workbook->read($path); } catch(ValidationException $e){ throw $e; } catch(Throwable $e){ report($e);throw ValidationException::withMessages(['file'=>'Workbook tidak dapat dibaca. Pastikan format Excel valid dan tidak diproteksi.']); }
  $months=$this->periods->range($data['base_month'],$data['end_month']);
  $cycle=empty($data['planning_cycle_id'])?null:PlanningCycle::findOrFail($data['planning_cycle_id']);
  $header=$this->mapper->map($book['headers'],$type,$months);
  $errors=[...$header['errors'],...$this->periods->validateMode($type,$data,$cycle)];
  $hash=hash_file('sha256',$path); $duplicate=$cycle?ImportBatch::where('planning_cycle_id',$cycle->id)->where('type',$type)->where('file_hash',$hash)->whereDate('base_month',$months[0])->whereDate('end_month',end($months))->whereNotNull('committed_at')->exists():false;
  $allowDuplicate=($data['mode']==='revise'&&!empty($data['allow_duplicate']));
  if($duplicate&&!$allowDuplicate)$errors[]='File dan rentang ini sudah diimpor. Untuk mengembalikan versi lama, pilih revisi dan izinkan file duplikat secara eksplisit.';
  $refs=$this->references(); $caseRefs=[];
  foreach($refs as $kind=>$records)foreach($records as $code=>$record)$caseRefs[$kind][mb_strtolower((string)$code)]=$code;
  $old=$cycle?$this->diff->existing($type,$cycle->id,$months):[];
  $seen=[]; $rows=[]; $valid=0; $totals=[]; $incomingKeys=[];
  $soKeys=$cycle?SalesOrderRow::where('planning_cycle_id',$cycle->id)->whereHas('quantities',fn($q)=>$q->current())->pluck('erp_no')->flip()->all():[];
  foreach($book['rows'] as $row) {
   $values=[]; $rowErrors=$row['errors']; $warnings=[];
   foreach($header['mapping'] as $i=>$map) {
    $value=$this->workbook->scalar($row['raw'][$i]??null); $label=$map['header'];
    if(isset($map['field'])) {
     $field=$map['field'];
     if(in_array($field,['snp','use','rasio_ng']))$values[$field]=$this->validator->number($value,$label,$rowErrors,$field!=='use');
     else $values[$field]=$this->validator->text(is_numeric($value)&&!is_array($row['raw'][$i]??null)?($row['formatted'][$i]??$value):$value,$label,$rowErrors,in_array($field,$type==='SO'?['customer_code','customer_name','erp_no']:['part_no_fg_erp','part_no_erp','source','unit_raw']));
    } elseif(isset($map['month'])&&in_array($map['month'],$months,true)) {
     $values['months'][$map['month']][$map['group']]=$this->validator->number($value,$label,$rowErrors);
    }
   }
   if($type==='BOM') {
    $values['source']=strtoupper(trim($values['source']??''));
    if(!in_array($values['source'],['LOCAL','IMPORT'],true))$rowErrors[]='SOURCE harus LOCAL atau IMPORT.';
    if(!isset($soKeys[$values['part_no_fg_erp']??'']))$warnings[]='PART NO FG ERP belum cocok dengan SO aktif pada siklus ini.';
    foreach($values['months']??[] as $m=>$q) {
     if(isset($q['forecast'],$q['quantity'],$values['use']) && bccomp(bcmul($q['forecast'],$values['use'],6),$q['quantity'],6)!==0)$warnings[]="$m: kebutuhan sumber berbeda dari FORECAST × USE. Angka asli dipertahankan.";
    }
   }
   $needed=$type==='SO'?['customers'=>$values['customer_code']??null,'fgs'=>$values['erp_no']??null]:($type==='BOM'?['fgs'=>$values['part_no_fg_erp']??null,'materials'=>$values['part_no_erp']??null,'suppliers'=>$values['supplier_raw']??null,'units'=>$values['unit_raw']??null]:['fgs'=>$values['part_no_fg_erp']??null]);
   foreach($needed as $kind=>$code) {
    if(!$code)continue;
    $existing=$refs[$kind]->get($code);
    if(!$existing && isset($caseRefs[$kind][mb_strtolower($code)])) {
     $rowErrors[]="Referensi $kind '$code' berbeda kapitalisasi dari master '".$caseRefs[$kind][mb_strtolower($code)]."'. Samakan kode sumber secara persis.";
    } elseif(!$existing) {
     if(empty($data['create_masters'])||$type==='FORECAST')$rowErrors[]="Referensi $kind '$code' belum dikenal. Buat master atau izinkan pembentukan master dari sumber.";
     else $warnings[]="Master $kind '$code' akan dibuat dari sumber.";
    } elseif(!$existing->is_active)$rowErrors[]="Master $kind '$code' nonaktif.";
   }
   if($type==='SO' && ($known=$refs['customers']->get($values['customer_code']??'')) && $known->customer_name!==($values['customer_name']??null))$warnings[]='Customer Name berbeda dari master; nilai SO asli tetap disimpan.';
   $key=$this->diff->identity($type,$values);
   if(isset($seen[$key]))$rowErrors[]='Identitas baris duplikat dengan baris '.$seen[$key].'. Gabungkan kuantitas atau bedakan identitas sumber.';
   $seen[$key]=$row['line'];$incomingKeys[]=$key;
   $differences=[];
   foreach($months as $m) {
    $incoming=$values['months'][$m]??[];
    $previous=$old[$key]['months'][$m]??null;
    if($previous!==null||$data['mode']==='revise')$differences[$m]=['before'=>$previous,'after'=>$incoming];
    if(isset($incoming['quantity']))$totals[$m]['after']=bcadd($totals[$m]['after']??'0',$incoming['quantity'],6);
   }
   if(!$rowErrors)$valid++;
   $rows[]=['line_number'=>$row['line'],'status'=>$rowErrors?'invalid':'valid','raw_values'=>$row['raw'],'normalized_values'=>$values,'errors'=>$rowErrors,'warnings'=>$warnings,'differences'=>$differences];
  }
  foreach($old as $item)foreach($item['months'] as $m=>$q)$totals[$m]['before']=bcadd($totals[$m]['before']??'0',$q['quantity'],6);
  $removed=array_values(array_map(fn($x)=>$x['identity'],array_diff_key($old,array_flip($incomingKeys))));
  $summary=['errors'=>array_values(array_unique($errors)),'months'=>$months,'ignored_headers'=>$header['ignored'],'totals'=>$totals,'removed_rows'=>$removed,'create_masters'=>!empty($data['create_masters']),'allow_duplicate'=>$allowDuplicate,'duplicate_detected'=>$duplicate,'sheet'=>'Worksheet pertama; header pada baris 1.','roll_forward_affected'=>$cycle?$cycle->periods()->where('month','>=',$months[0])->orderBy('month')->pluck('month')->map(fn($m)=>$m->format('Y-m-d'))->all():$months];
  $stored='imports/'.\Illuminate\Support\Str::uuid().'.'.strtolower(pathinfo($filename,PATHINFO_EXTENSION));
  if(!Storage::disk('local')->put($stored,file_get_contents($path)))throw ValidationException::withMessages(['file'=>'Berkas sumber tidak dapat disimpan. Periksa izin storage sebelum mengimpor.']);
  try {
   return DB::transaction(function ()use($cycle,$type,$data,$months,$filename,$hash,$stored,$book,$header,$summary,$rows,$valid) {
    $batch=ImportBatch::create(['planning_cycle_id'=>$cycle?->id,'user_id'=>auth()->id(),'type'=>$type,'mode'=>$data['mode'],'status'=>($summary['errors']||$valid!==count($rows))?'invalid':'preview','base_month'=>$months[0],'end_month'=>end($months),'cycle_name'=>$data['cycle_name']??null,'filename'=>$filename,'stored_path'=>$stored,'file_hash'=>$hash,'cycle_revision'=>$cycle?->revision,'headers'=>$book['headers'],'header_mapping'=>$header['mapping'],'summary'=>$summary,'total_rows'=>count($rows),'valid_rows'=>$valid,'failed_rows'=>count($rows)-$valid]);
    foreach($rows as $row)$batch->rows()->create($row);
    $this->audit->record('import.preview',$batch,null,['type'=>$type,'valid'=>$valid,'failed'=>count($rows)-$valid]);
    return $batch;
   });
  } catch(Throwable $e) { Storage::disk('local')->delete($stored); throw $e; }
 }
 public function commit(ImportBatch $batch): ImportBatch {
  try {
   return app(CycleLockService::class)->masters(fn()=>DB::transaction(function ()use($batch) {
    // Lock the cycle before the batch: all writes share this ordering.
    $cycle=$batch->planning_cycle_id?PlanningCycle::lockForUpdate()->findOrFail($batch->planning_cycle_id):null;
    $batch=ImportBatch::lockForUpdate()->findOrFail($batch->id);
    if($batch->status!=='preview')throw ValidationException::withMessages(['import'=>'Batch bukan preview valid atau sudah diproses.']);
    if($cycle&&(int)$cycle->revision!==(int)$batch->cycle_revision)throw ValidationException::withMessages(['import'=>'Data berubah setelah preview. Lakukan reprocess untuk preview terbaru.']);
    $data=['mode'=>$batch->mode,'base_month'=>$batch->base_month->format('Y-m-d'),'end_month'=>$batch->end_month->format('Y-m-d'),'cycle_name'=>$batch->cycle_name];
    if($errors=$this->periods->validateMode($batch->type,$data,$cycle))throw ValidationException::withMessages(['import'=>$errors]);
    if(!$cycle) $cycle=PlanningCycle::create(['name'=>$batch->cycle_name,'base_month'=>$batch->base_month,'end_month'=>$batch->end_month,'created_by'=>auth()->id()]);
    $months=$batch->summary['months']; $this->periods->extend($cycle,$months);
    $periods=$cycle->periods()->whereIn('month',$months)->get()->keyBy(fn($p)=>$p->month->format('Y-m-d'));
    $oldBatchIds=[];
    if($batch->mode==='revise') {
     $old=match($batch->type) {
      'SO'=>SalesOrderQuantity::current()->whereHas('row',fn($q)=>$q->where('planning_cycle_id',$cycle->id)),
      'BOM'=>BomPeriodValue::current()->whereHas('item',fn($q)=>$q->where('planning_cycle_id',$cycle->id)),
      default=>ForecastMarketing::current()->where('planning_cycle_id',$cycle->id)
     };
     $old->whereIn('planning_period_id',$periods->pluck('id'));
     $oldBatchIds=match($batch->type) {
      'SO'=>SalesOrderRow::whereIn('id',(clone $old)->select('sales_order_row_id'))->pluck('import_batch_id')->all(),
      'BOM'=>BomItem::whereIn('id',(clone $old)->select('bom_item_id'))->pluck('import_batch_id')->all(),
      default=>(clone $old)->pluck('import_batch_id')->all()
     };
     $old->update(['superseded_at'=>now()]);
    }
    foreach($batch->rows()->orderBy('line_number')->cursor() as $row) {
     if($row->status!=='valid')throw ValidationException::withMessages(['import'=>'Batch mengandung baris invalid.']);
     $v=$row->normalized_values; $raw=$row->raw_values; $allow=$batch->summary['create_masters'];
     if($batch->type==='SO')$this->saveSo($batch,$cycle,$periods,$row->line_number,$v,$raw,$allow);
     elseif($batch->type==='BOM')$this->saveBom($batch,$cycle,$periods,$v,$raw,$allow);
     else $this->saveForecast($batch,$cycle,$periods,$v,$raw);
     $row->update(['status'=>'committed']);
    }
    $batch->update(['planning_cycle_id'=>$cycle->id,'status'=>'committed','committed_at'=>now(),'failure_message'=>null]);
    foreach(array_unique($oldBatchIds) as $id) {
     $oldBatch=ImportBatch::findOrFail($id);
     $active=match($oldBatch->type) {
      'SO'=>SalesOrderQuantity::current()->whereHas('row',fn($q)=>$q->where('import_batch_id',$id))->exists(),
      'BOM'=>BomPeriodValue::current()->whereHas('item',fn($q)=>$q->where('import_batch_id',$id))->exists(),
      default=>ForecastMarketing::current()->where('import_batch_id',$id)->exists()
     };
     $oldBatch->update(['status'=>$active?'partially_superseded':'superseded']);
    }
    $cycle->increment('revision');
    $this->audit->record('import.commit',$batch,null,['cycle'=>$cycle->id,'mode'=>$batch->mode,'superseded_batches'=>array_values(array_unique($oldBatchIds)),'months'=>$months]);
    return $batch;
   },3));
  } catch(ValidationException $e){
   $this->audit->record('import.commit_rejected',$batch,null,['errors'=>$e->errors()]);
   throw $e;
  } catch(Throwable $e) {
   report($e);
   $batch->fresh()?->update(['status'=>'failed','failure_message'=>'Commit gagal. Seluruh perubahan operasional dibatalkan. Reprocess untuk mencoba kembali.']);
   $this->audit->record('import.failed',$batch,null,['message'=>'Database transaction rolled back']);
   throw ValidationException::withMessages(['import'=>'Commit gagal dan transaksi dibatalkan. Periksa log internal, lalu reprocess batch.']);
  }
 }
 protected function reference(string $model,string $field,string $code,array $defaults,bool $allow) {
  $record=$model::where($field,$code)->first();
  if($record && $record->$field!==$code)throw ValidationException::withMessages(['import'=>"Kode '$code' berbeda kapitalisasi dari master. Samakan kode persis sebelum impor."]);
  if(!$record && $allow) {
   $record=$model::create([$field=>$code,...$defaults,'is_active'=>true]);
   $this->audit->record('master.import.create',$record,null,$record->toArray());
  }
  if(!$record||!$record->is_active)throw ValidationException::withMessages(['import'=>"Master '$code' tidak tersedia/aktif. Ulangi preview."]);
  return $record;
 }
 protected function saveSo($batch,$cycle,$periods,int $line,array $v,array $raw,bool $allow): void {
  $customer=$this->reference(Customer::class,'customer_code',$v['customer_code'],['customer_name'=>$v['customer_name']],$allow);
  $fg=$this->reference(PartFg::class,'part_no_fg_erp',$v['erp_no'],['model_name'=>$v['model_name']??null,'model_code'=>$v['model_code']??null,'part_no_fg'=>$v['part_no']??null,'part_name'=>$v['part_name']??null,'raw_values'=>$raw],$allow);
  $row=SalesOrderRow::create([...collect($v)->except('months')->all(),'import_batch_id'=>$batch->id,'planning_cycle_id'=>$cycle->id,'customer_id'=>$customer->id,'part_fg_id'=>$fg->id,'source_line'=>$line,'raw_values'=>$raw]);
  foreach($v['months'] as $m=>$q)$row->quantities()->create(['planning_period_id'=>$periods[$m]->id,'quantity'=>$q['quantity']]);
 }
 protected function saveBom($batch,$cycle,$periods,array $v,array $raw,bool $allow): void {
  $fg=$this->reference(PartFg::class,'part_no_fg_erp',$v['part_no_fg_erp'],collect($v)->only(['div','model_name','model_code','part_no_fg'])->all()+['raw_values'=>$raw],$allow);
  $unit=empty($v['unit_raw'])?null:$this->reference(Unit::class,'unit_code',$v['unit_raw'],[],$allow);
  $material=$this->reference(Material::class,'part_no_erp',$v['part_no_erp'],collect($v)->only(['part_no_old','category','status','snp','unit_raw'])->all()+['unit_id'=>$unit?->id],$allow);
  $supplier=empty($v['supplier_raw'])?null:$this->reference(Supplier::class,'supplier_name',$v['supplier_raw'],[],$allow);
  $item=BomItem::create([...collect($v)->except('months')->all(),'import_batch_id'=>$batch->id,'planning_cycle_id'=>$cycle->id,'part_fg_id'=>$fg->id,'material_id'=>$material->id,'unit_id'=>$unit?->id,'supplier_id'=>$supplier?->id,'raw_values'=>$raw]);
  foreach($v['months'] as $m=>$q)$item->periodValues()->create(['planning_period_id'=>$periods[$m]->id,'forecast_fg'=>$q['forecast'],'material_requirement'=>$q['quantity']]);
 }
 protected function saveForecast($batch,$cycle,$periods,array $v,array $raw): void {
  $fg=$this->reference(PartFg::class,'part_no_fg_erp',$v['part_no_fg_erp'],[],false);
  foreach($v['months'] as $m=>$q)ForecastMarketing::create(['planning_cycle_id'=>$cycle->id,'planning_period_id'=>$periods[$m]->id,'part_fg_id'=>$fg->id,'import_batch_id'=>$batch->id,'quantity'=>$q['quantity'],'raw_values'=>$raw]);
 }
 public function reprocess(ImportBatch $batch): ImportBatch {
  if(!$batch->stored_path||!Storage::disk('local')->exists($batch->stored_path))throw ValidationException::withMessages(['import'=>'Berkas sumber tidak tersedia. Upload ulang.']);
  $mode=$batch->mode;
  if($batch->committed_at)$mode='revise';
  return $this->preview($batch->type,['mode'=>$mode,'planning_cycle_id'=>$batch->planning_cycle_id,'base_month'=>$batch->base_month->format('Y-m-d'),'end_month'=>$batch->end_month->format('Y-m-d'),'cycle_name'=>$batch->cycle_name,'create_masters'=>$batch->summary['create_masters']??false,'allow_duplicate'=>(bool)$batch->committed_at],Storage::disk('local')->path($batch->stored_path),$batch->filename);
 }
}

