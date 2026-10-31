<?php
// Integration checks use only an in-memory database and a private temporary directory.
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/vendor/autoload.php';
$app=require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\{User,PartFg,Material,Unit,BomItem,BomPeriodValue,PlanningCycle,ImportBatch,CalculationInput,Warehouse,WarehouseStock,ForecastMarketing};
use App\Services\{ImportService,BomMasterService,BomManagementService,MaterialRequirementService,CalculationService,ExcelHeaderMapper,CycleLockService};
use Illuminate\Support\Facades\{DB,Storage};
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\{Spreadsheet,Writer\Xlsx};

config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:','database.connections.sqlite.url'=>null,'session.driver'=>'array','cache.default'=>'array','logging.default'=>'null']);
DB::purge('sqlite');
$app->instance(CycleLockService::class,new class extends CycleLockService {
 public function masters(callable $callback): mixed { return $callback(); }
});
$temp=sys_get_temp_dir().'/rmc-bom-check-'.bin2hex(random_bytes(8));
mkdir($temp);
config(['filesystems.disks.local.root'=>$temp]);
Storage::forgetDisk('local');
$checks=0;$fixture=0;
$check=function(bool $condition,string $message)use(&$checks) {
 if(!$condition)throw new RuntimeException($message);
 $checks++;
};
$reject=function(callable $action,string $message)use($check) {
 try { $action(); }catch(ValidationException $e) { $check(true,$message);return; }
 throw new RuntimeException($message);
};
$workbook=function(array $headers,array $rows)use($temp,&$fixture) {
 $path=$temp.'/fixture-'.(++$fixture).'.xlsx';$book=new Spreadsheet;
 $book->getActiveSheet()->fromArray([$headers,...$rows],null,'A1',true);
 (new Xlsx($book))->save($path);$book->disconnectWorksheets();return $path;
};
$bomRow=function(string $fg,string $material,string $source,string $use): array {
 $values=['part_no_fg_erp'=>$fg,'part_no_erp'=>$material,'source'=>$source,'use'=>$use,'supplier_raw'=>'CHECK-SUPPLIER'];
 return array_map(fn($field)=>$values[$field]??null,array_values(ExcelHeaderMapper::BOM));
};
$soRow=function(string $fg,string $destination,array $quantities): array {
 return ['CHECK-CUSTOMER','Check customer',$destination,'Check model','MODEL','external-part',$fg,...$quantities];
};

try {
 $migration=null;
 foreach(glob(dirname(__DIR__).'/database/migrations/*.php') as $path) {
  if(str_contains($path,'make_bom_a_reusable_master')){$migration=require $path;continue;}
  (require $path)->up();
 }
 $user=User::create(['name'=>'BOM check','email'=>'bom-check@example.invalid','password'=>bin2hex(random_bytes(20)),'is_active'=>true]);
 auth()->login($user);
 $numbers=app(App\Services\ImportValidationService::class);
 foreach([['2,344','2.344000'],['1,05','1.050000'],['2.344','2.344000'],['3000','3000.000000'],[chr(194).chr(160).'2,344'.chr(194).chr(160),'2.344000']] as [$raw,$expected]) {
  $errors=[];$value=$numbers->number($raw,'USE',$errors,false,true);
  $check($value===$expected&&!$errors,'BOM numbers must support decimal commas and points without losing precision.');
 }
 foreach(['1.234,56','1,234.56','2,,344','2,3440000','-1,05','1000000000000'] as $raw) {
  $errors=[];$value=$numbers->number($raw,'USE',$errors,false,true);
  $check($value===null&&(bool)$errors,'Mixed separators, invalid precision, negative values and excessive quantities must be rejected.');
 }
 $errors=[];$value=$numbers->number('2,344','SO quantity',$errors);
 $check($value===null&&(bool)$errors,'BOM decimal comma support must not silently change the SO numeric format.');
 $errors=[];$value=$numbers->text(chr(194).chr(160),'MODEL CODE',$errors);
 $check($value===null&&!$errors,'A nonbreaking space in an optional BOM field must be treated as blank.');
 $unit=Unit::create(['unit_code'=>'PCS','is_active'=>true]);
 $legacyFg=PartFg::create(['part_no_fg_erp'=>'LEGACY-FG','is_active'=>true]);
 $legacyMaterial=Material::create(['part_no_erp'=>'LEGACY-MAT','unit_id'=>$unit->id,'unit_raw'=>'PCS','is_active'=>true]);
 $removedMaterial=Material::create(['part_no_erp'=>'LEGACY-REMOVED','unit_id'=>$unit->id,'unit_raw'=>'PCS','is_active'=>true]);
 $legacyCycle=PlanningCycle::create(['name'=>'Legacy','base_month'=>'2025-01-01','end_month'=>'2025-02-01','created_by'=>$user->id]);
 $jan=$legacyCycle->periods()->create(['month'=>'2025-01-01']);$feb=$legacyCycle->periods()->create(['month'=>'2025-02-01']);
 $legacyBatch=ImportBatch::create(['planning_cycle_id'=>$legacyCycle->id,'user_id'=>$user->id,'type'=>'BOM','mode'=>'new','status'=>'committed','base_month'=>'2025-01-01','end_month'=>'2025-02-01','filename'=>'legacy.xlsx','file_hash'=>str_repeat('a',64),'headers'=>[],'header_mapping'=>[],'summary'=>[]]);
 foreach([[$jan,$legacyMaterial,'1'],[$jan,$removedMaterial,'7'],[$feb,$legacyMaterial,'9']] as [$period,$material,$use]) {
  $item=BomItem::create(['planning_cycle_id'=>$legacyCycle->id,'import_batch_id'=>$legacyBatch->id,'part_fg_id'=>$legacyFg->id,'material_id'=>$material->id,'part_no_fg_erp'=>'LEGACY-FG','part_no_erp'=>$material->part_no_erp,'source'=>'LOCAL','use'=>$use,'unit_raw'=>'PCS','raw_values'=>[],'is_active'=>true]);
  $item->periodValues()->create(['planning_period_id'=>$period->id,'forecast_fg'=>'10','material_requirement'=>bcmul('10',$use,6)]);
 }
 $migration->up();
 $check(BomItem::count()===3 && BomPeriodValue::count()===3,'Migration must preserve legacy records.');
 $check(BomItem::currentMaster()->count()===1 && BomItem::currentMaster()->first()->use==='9.000000','Migration must select the latest complete dataset without resurrecting removed material.');

 $imports=app(ImportService::class);$master=app(BomMasterService::class);$requirements=app(MaterialRequirementService::class);
 $expectedHeaders=['Div','CUSTOMER','MODEL NAME','MODEL CODE','PART NO FG','PART NO FG ERP','VALIDASI SO','SOURCE','SUPPLIER','STATUS','CATEGORY','PART NO ERP','PART NO OLD','SNP','USE','RASIO NG'];
 $check(array_keys(ExcelHeaderMapper::BOM)===$expectedHeaders,'BOM headers must match the exact 16 columns and order requested by the user.');
 $expectedSoHeaders=['Customer Code','Customer Name','Destination','Model Name','Model Code','PART NO.','Erp No'];
 $check(array_keys(ExcelHeaderMapper::SO)===$expectedSoHeaders,'SO must use exactly the seven identity columns in the requested order.');
 $bomFile=$workbook(array_keys(ExcelHeaderMapper::BOM),[
  $bomRow('FG-A','MAT-L1','LOCAL','2'),$bomRow('FG-A','MAT-L2','LOCAL','0.5'),
  $bomRow('FG-A','MAT-I','IMPORT','3'),$bomRow('FG-B','MAT-L1','LOCAL','4'),
 ]);
 $batch=$imports->preview('BOM',['create_masters'=>true],$bomFile);
 $check($batch->status==='preview' && $batch->base_month===null && $batch->planning_cycle_id===null,'Master BOM preview must work without cycle or month.');
 $imports->commit($batch);
 $check(PlanningCycle::count()===1 && BomPeriodValue::count()===3,'BOM import must not create cycles or monthly values.');
 $check(BomItem::currentMaster()->where('part_no_fg_erp','FG-A')->count()===3,'One FG must retain all three material rows.');
 $fgCount=PartFg::count();$bomCount=BomItem::currentMaster()->count();
 $soFile=$workbook([...array_keys(ExcelHeaderMapper::SO),'Nov-26','Dec-26'],[
  $soRow('FG-A','A',[100,10]),$soRow('FG-A','B',[20,0]),$soRow('FG-B','A',[3,4]),
 ]);
 $soData=['mode'=>'new','cycle_name'=>'SO cycle','base_month'=>'2026-11','end_month'=>'2026-12','create_masters'=>true];
 $reject(fn()=>$imports->preview('SO',['mode'=>'new','cycle_name'=>'Missing month'],$soFile),'SO import must reject an upload without a selected forecast month.');
 $missingQuantity=$imports->preview('SO',[...$soData,'cycle_name'=>'Missing quantity'],$workbook($expectedSoHeaders,[$soRow('FG-A','A',[])]));
 $check($missingQuantity->status==='invalid','SO must require quantity columns for the selected forecast months.');
 $so=$imports->preview('SO',$soData,$soFile);
 $check($so->status==='preview','Known FG SO must pass validation: '.json_encode([$so->summary['errors'],$so->rows()->pluck('errors')->all()]));$so=$imports->commit($so);
 $cycle=$so->cycle;$periods=$cycle->periods()->orderBy('month')->get();$nov=$periods[0];$dec=$periods[1];
 $mat1=Material::where('part_no_erp','MAT-L1')->firstOrFail();$mat2=Material::where('part_no_erp','MAT-L2')->firstOrFail();$matI=Material::where('part_no_erp','MAT-I')->firstOrFail();
 $check($mat1->unit_id===null && $mat1->unit_raw===null && Unit::count()===1,'Sixteen-column BOM import must work without inventing units for new materials.');
 $local=$requirements->calculate($cycle,'LOCAL');$import=$requirements->calculate($cycle,'IMPORT');
 $check(!$local['issues'] && !$import['issues'],'Unused global BOM and absent monthly BOM must not produce demand errors.');
 $check($local['materials']->count()===2,'Unrelated master FG materials must not require calculation inputs for this SO cycle.');
 $check($local['requirements'][$nov->id][$mat1->id]==='252.000000','SO destinations and shared materials must aggregate correctly.');
 $check($local['requirements'][$nov->id][$mat2->id]==='60.000000' && $import['requirements'][$nov->id][$matI->id]==='360.000000','Every material must use its own USE and SOURCE.');
 $check($local['requirements'][$dec->id][$mat1->id]==='36.000000' && $local['requirements'][$dec->id][$mat2->id]==='5.000000','One master must work across all SO months.');
 $check(PartFg::count()===$fgCount,'SO must never create new FG masters.');
 $conversion=app(App\Services\BomConversionService::class);$periodIds=$periods->pluck('id')->all();
 $conversionRows=$conversion->convert($conversion->items($cycle,$periodIds)->get(),$cycle,$periodIds);
 $check($conversionRows->count()===4,'BOM conversion must list each ordered FG/material relation once across SO destinations.');
 $detail=$conversionRows->first(fn($row)=>$row['bom']->part_no_fg_erp==='FG-A'&&$row['bom']->part_no_erp==='MAT-L2');
 $check($detail['months'][$nov->id]===['quantity'=>'120.000000','requirement'=>'60.000000']&&$detail['months'][$dec->id]['requirement']==='5.000000','Conversion must sum SO quantities per FG/month before multiplying each BOM material USE.');
 $combined=$conversionRows->filter(fn($row)=>$row['bom']->part_no_erp==='MAT-L1')->reduce(fn($total,$row)=>bcadd($total,$row['months'][$nov->id]['requirement'],6),'0.000000');
 $check($combined===$local['requirements'][$nov->id][$mat1->id],'Conversion contributions from destinations and shared materials must agree with material requirements.');
 $check($conversion->items($cycle,$periodIds,'LOCAL')->count()===3&&$conversion->items($cycle,$periodIds,'IMPORT')->count()===1,'Conversion must support both sources without mixing or duplicating BOM rows.');
 $check($conversion->items($cycle,$periodIds,null,'MAT-L2')->count()===1&&$conversion->items($cycle,$periodIds,null,'CHECK-SUPPLIER')->count()===4&&$conversion->items($cycle,$periodIds,null,'NO-MATCH')->count()===0,'Conversion search must filter by BOM material and supplier.');
 $coverage=$conversion->coverage($cycle,$periodIds);
 $check($coverage['unmatched']->isEmpty()&&!$coverage['missing_period_ids'],'Complete SO/BOM coverage must have no missing references or months.');
 $check($conversion->items($legacyCycle,$legacyCycle->periods()->pluck('id')->all())->count()===0,'Conversion must not include SO demand from another planning cycle.');
 DB::beginTransaction();
 try {
  $tube=BomItem::currentMaster()->where('part_no_erp','MAT-I')->firstOrFail();$tube->update(['use'=>'2.344','rasio_ng'=>'1.05']);
  $tubeRows=$conversion->convert($conversion->items($cycle,[$nov->id],'IMPORT')->get(),$cycle,[$nov->id]);
  $check($tubeRows->first()['months'][$nov->id]['requirement']==='281.280000','Conversion must preserve decimal USE and must not multiply RASIO NG into total qty SO times USE.');
  $original=App\Models\SalesOrderRow::where('import_batch_id',$so->id)->where('destination','A')->where('erp_no','FG-A')->firstOrFail();
  $fake=$original->replicate();$fake->import_batch_id=$missingQuantity->id;$fake->save();$fake->quantities()->create(['planning_period_id'=>$nov->id,'quantity'=>'999']);
  $withoutPreview=$conversion->convert($conversion->items($cycle,$periodIds,'IMPORT')->get(),$cycle,$periodIds);
  $check($withoutPreview->first()['months'][$nov->id]['quantity']==='120.000000','Preview or invalid import quantities must not enter BOM conversion.');
  $original->update(['erp_no'=>'UNMATCHED-ERP']);
  $unmatchedConversion=$conversion->convert($conversion->items($cycle,$periodIds,'IMPORT')->get(),$cycle,$periodIds);
  $check($unmatchedConversion->first()['months'][$nov->id]['quantity']==='20.000000'&&$conversion->coverage($cycle,$periodIds)['unmatched']->all()===['UNMATCHED-ERP'],'Matching must require Erp No equal to PART NO FG ERP, and unmatched SO must not inflate material totals.');
 }finally{DB::rollBack();}
 DB::beginTransaction();
 try {
  App\Models\SalesOrderQuantity::where('planning_period_id',$dec->id)->whereHas('row',fn($q)=>$q->where('erp_no','FG-A'))->update(['quantity'=>'0']);
  $zero=$conversion->convert($conversion->items($cycle,[$dec->id],null,'MAT-L2')->get(),$cycle,[$dec->id])->first();
  $check($zero['months'][$dec->id]===['quantity'=>'0.000000','requirement'=>'0.000000'],'Explicit zero SO totals must remain zero instead of missing in the monthly BOM result.');
  App\Models\SalesOrderQuantity::where('planning_period_id',$nov->id)->whereHas('row',fn($q)=>$q->where('erp_no','FG-A'))->update(['quantity'=>'0.000001']);
  $precise=$conversion->convert($conversion->items($cycle,[$nov->id],null,'MAT-L2')->get(),$cycle,[$nov->id])->first();
  $check($precise['months'][$nov->id]['requirement']==='0.000001','SO quantities must be summed before multiplication to avoid losing six-decimal contributions.');
  $missingPeriod=$cycle->periods()->create(['month'=>'2027-03-01']);$withMissing=[...$periodIds,$missingPeriod->id];
  $missingMonths=$conversion->convert($conversion->items($cycle,$withMissing,null,'MAT-L2')->get(),$cycle,$withMissing)->first();
  $check($missingMonths['months'][$missingPeriod->id]===['quantity'=>null,'requirement'=>null]&&$conversion->coverage($cycle,$withMissing)['missing_period_ids']===[$missingPeriod->id],'A forecast month with no SO must remain missing and be reported.');
  $alternative=BomItem::currentMaster()->where('part_no_erp','MAT-L2')->firstOrFail()->replicate();$alternative->supplier_id=null;$alternative->supplier_raw='ALTERNATE-SUPPLIER';$alternative->use='2';$alternative->save();
  $check($conversion->items($cycle,$periodIds,null,'MAT-L2')->count()===2,'Distinct BOM suppliers/USE must remain separate BOM rows.');
 }finally{DB::rollBack();}
 DB::beginTransaction();
 try {
  $original=App\Models\SalesOrderRow::where('import_batch_id',$so->id)->where('destination','A')->where('erp_no','FG-A')->firstOrFail();
  $legacyRow=$original->replicate();$legacyRow->status_1='LEGACY';$legacyRow->save();$legacyRow->quantities()->create(['planning_period_id'=>$nov->id,'quantity'=>'7']);
  $diff=app(App\Services\ImportDiffService::class);$old=$diff->existing('SO',$cycle->id,['2026-11-01']);
  $check($old[$diff->identity('SO',$original->toArray())]['months']['2026-11-01']['quantity']==='107.000000','Revision preview must sum legacy SO rows that differed only in removed status columns.');
 } finally { DB::rollBack(); }

 $futureFile=$workbook([...array_keys(ExcelHeaderMapper::SO),'Jan-27'],[$soRow('FG-A','A',[2])]);
 $futureData=['mode'=>'new','cycle_name'=>'Future cycle','base_month'=>'2027-01','create_masters'=>true];
 $wrongMonth=$imports->preview('SO',[...$futureData,'cycle_name'=>'Wrong month'],$soFile);
 $check($wrongMonth->status==='invalid','SO with different month columns must be rejected for the selected forecast month.');
 $legacyDuplicates=$imports->preview('SO',[...$futureData,'cycle_name'=>'Duplicate identities'],$workbook([...$expectedSoHeaders,'Jan-27','Status 1'],[[...$soRow('FG-A','A',[1]),'OLD-A'],[...$soRow('FG-A','A',[2]),'OLD-B']]));
 $check($legacyDuplicates->status==='invalid','Removed legacy status fields must not create separate SO identities.');
 $future=$imports->commit($imports->preview('SO',$futureData,$futureFile));
 $check($future->base_month->equalTo($future->end_month),'Selecting one forecast month must default the end month to that same month.');
 $futureResult=$requirements->calculate($future->cycle,'LOCAL');$futurePeriod=$futureResult['periods']->first();
 $check($futureResult['requirements'][$futurePeriod->id][$mat1->id]==='4.000000' && !$futureResult['issues'],'A new cycle must reuse the global BOM without reimport.');
 $continued=$imports->commit($imports->preview('SO',['mode'=>'continue','planning_cycle_id'=>$future->planning_cycle_id,'base_month'=>'2027-02','end_month'=>'2027-02'], $workbook([...array_keys(ExcelHeaderMapper::SO),'Feb-27'],[$soRow('FG-A','A',[3])])));
 $futureFebruary=$future->cycle->periods()->whereDate('month','2027-02-01')->firstOrFail();
 $revised=$imports->commit($imports->preview('SO',['mode'=>'revise','planning_cycle_id'=>$future->planning_cycle_id,'base_month'=>'2027-01','end_month'=>'2027-01'], $workbook([...array_keys(ExcelHeaderMapper::SO),'Jan-27'],[$soRow('FG-A','A',[4])])));
 $revisedDemand=$requirements->calculate($future->cycle,'LOCAL');
 $check($revisedDemand['requirements'][$futurePeriod->id][$mat1->id]==='8.000000' && $revisedDemand['requirements'][$futureFebruary->id][$mat1->id]==='6.000000','SO continuation and partial revision must preserve other months and reuse the master.');
 $futureIds=$future->cycle->periods()->pluck('id')->all();$futureConversions=$conversion->convert($conversion->items($future->cycle,$futureIds)->get(),$future->cycle,$futureIds);
 $futureMaterial=$futureConversions->first(fn($row)=>$row['bom']->part_no_erp==='MAT-L1');
 $check($futureConversions->count()===3&&$futureMaterial['months'][$futurePeriod->id]['requirement']==='8.000000'&&$futureMaterial['months'][$futureFebruary->id]['requirement']==='6.000000','Continuation and partial-month revision must update columns on a single BOM row using only current SO quantities.');
 $check($conversion->items($future->cycle,[$futurePeriod->id])->count()===3,'Filtering a month must use active quantities and exclude superseded demand.');

 $unknownFile=$workbook([...array_keys(ExcelHeaderMapper::SO),'Jan-27'],[$soRow('UNKNOWN-FG','A',[1])]);
 $unknown=$imports->preview('SO',[...$futureData,'cycle_name'=>'Unknown FG'],$unknownFile);
 $check($unknown->status==='invalid' && PartFg::count()===$fgCount,'Unknown FG must be rejected even when master creation is enabled.');
 $reject(fn()=>$imports->commit($unknown),'Invalid SO commit must be rejected.');
 PartFg::create(['part_no_fg_erp'=>'ORPHAN-FG','is_active'=>true]);
 $orphan=$imports->preview('SO',[...$futureData,'cycle_name'=>'Orphan FG'],$workbook([...array_keys(ExcelHeaderMapper::SO),'Jan-27'],[$soRow('ORPHAN-FG','A',[1])]));
 $check($orphan->status==='invalid','An existing FG master without BOM must also be rejected.');
 $duplicate=$imports->preview('BOM',['create_masters'=>true],$workbook(array_keys(ExcelHeaderMapper::BOM),[$bomRow('FG-A','MAT-L1','LOCAL','2'),$bomRow('FG-A','MAT-L1','LOCAL','2')]));
 $check($duplicate->status==='invalid','Duplicate BOM identities must be rejected.');
 $badCase=$imports->preview('BOM',['create_masters'=>true],$workbook(array_keys(ExcelHeaderMapper::BOM),[$bomRow('new-fg','NEW-MAT','LOCAL','1'),$bomRow('NEW-FG','NEW-MAT2','LOCAL','1')]));
 $check($badCase->status==='invalid','New masters differing only by case must be rejected before commit.');

 $fgA=PartFg::where('part_no_fg_erp','FG-A')->firstOrFail();$fgB=PartFg::where('part_no_fg_erp','FG-B')->firstOrFail();
 $forecast=$imports->preview('FORECAST',['mode'=>'continue','planning_cycle_id'=>$cycle->id,'base_month'=>'2026-11','end_month'=>'2026-12'], $workbook(['PART NO FG ERP','Nov-26','Dec-26'],[['FG-A',0,10],['FG-B',0,20]]));
 $imports->commit($forecast);
 $marketing=$requirements->calculate($cycle,'LOCAL','MARKETING');
 $check($marketing['requirements'][$dec->id][$mat1->id]==='100.000000','Marketing demand must use the same reusable BOM.');
 $reject(fn()=>$requirements->calculate($cycle,'LOCAL','BOM'),'BOM must not act as monthly demand.');

 foreach(['WH1','WH2'] as $code)Warehouse::create(['warehouse_code'=>$code,'warehouse_name'=>$code,'is_active'=>true]);
 foreach($local['materials'] as $material)foreach($periods as $period) {
  CalculationInput::create(['planning_cycle_id'=>$cycle->id,'planning_period_id'=>$period->id,'material_id'=>$material->id,'source'=>'LOCAL','initial_po_before'=>$period->id===$nov->id?'0':null,'po'=>'10','add'=>'0','updated_by'=>$user->id]);
  foreach(Warehouse::all() as $warehouse)WarehouseStock::create(['planning_cycle_id'=>$cycle->id,'planning_period_id'=>$period->id,'material_id'=>$material->id,'source'=>'LOCAL','warehouse_id'=>$warehouse->id,'quantity'=>'0']);
 }
 $run=app(CalculationService::class)->run($cycle,'LOCAL','SO');$snapshot=$run->items()->pluck('values','id')->all();
 $staleSo=$imports->preview('SO',[...$futureData,'cycle_name'=>'Stale SO'],$futureFile);
 $staleBom=$imports->preview('BOM',['create_masters'=>true],$bomFile);
 $revisionBefore=$cycle->fresh()->revision;
 $update=$imports->preview('BOM',['create_masters'=>true],$workbook([...array_keys(ExcelHeaderMapper::BOM),'FORECAST Jan-30','Jan-30'],[[...$bomRow('FG-A','MAT-L1','LOCAL','5'),99,495]]));
 $check($update->status==='preview' && count($update->summary['ignored_headers'])===2,'Legacy month columns must be ignored by master import.');
 $imports->commit($update);
 $check(BomItem::currentMaster()->count()===$bomCount,'Updating one identity must preserve other master material rows.');
 $check($requirements->calculate($cycle,'LOCAL')['requirements'][$nov->id][$mat1->id]==='612.000000','Changed USE must affect active demand across cycles.');
 $updatedConversions=$conversion->convert($conversion->items($cycle,[$nov->id],'LOCAL','MAT-L1')->get(),$cycle,[$nov->id]);
 $check($updatedConversions->where('bom.part_no_fg_erp','FG-A')->sum(fn($row)=>(float)$row['months'][$nov->id]['requirement'])===600.0,'Conversion must use the latest active BOM USE and exclude superseded BOM versions.');
 $check($cycle->fresh()->revision>$revisionBefore && $run->items()->pluck('values','id')->all()===$snapshot,'Master change must invalidate cycles while preserving snapshots.');
 $reject(fn()=>$imports->commit($staleSo),'A new-cycle SO preview must expire when the master changes.');
 $reject(fn()=>$imports->commit($staleBom),'A stale BOM preview must not overwrite a newer master.');
 $check(!PlanningCycle::where('name','Stale SO')->exists(),'Rejected stale SO must not leave a partial cycle.');

 $manual=app(BomManagementService::class);
 $manualData=['div'=>'DIV-A','customer'=>'Manual customer','model_name'=>'Manual model','model_code'=>'MODEL-M','part_no_fg'=>'EXTERNAL-M','part_no_fg_erp'=>'MANUAL-FG','validasi_so'=>'VALID','source'=>'LOCAL','supplier_raw'=>'MANUAL-SUPPLIER','status'=>'ACTIVE','category'=>'RAW','part_no_erp'=>'MANUAL-MAT','part_no_old'=>'OLD-M','snp'=>'10','use'=>'1','rasio_ng'=>'0.25'];
 $manualRevision=$master->revision();$manualItem=$manual->save($manualData,$manualRevision);
 $manualFg=$manualItem->partFg;
 $check($manualFg->part_no_fg_erp==='MANUAL-FG' && $manualItem->material->part_no_erp==='MANUAL-MAT' && $manualItem->supplier->supplier_name==='MANUAL-SUPPLIER','Manual entry must create FG, material and supplier directly from the BOM fields.');
 $check($manualItem->div==='DIV-A' && $manualItem->customer==='Manual customer' && $manualItem->snp==='10.000000' && $manualItem->rasio_ng==='0.250000','Manual entry must retain the submitted BOM metadata and decimal values.');
 $check($manualItem->planning_cycle_id===null && !$manualItem->periodValues()->exists(),'Manual BOM must not require a cycle or monthly data.');
 $reject(fn()=>$manual->save($manualData,$master->revision()),'Duplicate manual BOM identity must be rejected.');
 $reject(fn()=>$manual->validate([...$manualData,'part_no_fg_erp'=>'manual-fg']),'Manual entry must reject master codes with different capitalization.');
 $reject(fn()=>$manual->save($manualData,$manualRevision),'Stale manual BOM previews must be rejected.');
 $manualUpdated=$manual->save([...$manualData,'bom_id'=>$manualItem->id,'use'=>'2'],$master->revision());
 $check(!$manualItem->fresh()->is_current && $manualUpdated->is_current,'Manual revision must preserve history and replace its current version.');
 $manual->deactivate($manualUpdated,$master->revision());
 $check(!BomItem::currentMaster()->where('part_fg_id',$manualFg->id)->exists(),'Manual deactivation must remove the global active relation.');
 $localizedData=[...$manualData,'use'=>'2,344','rasio_ng'=>'1,05'];
 $localizedItem=$manual->save($localizedData,$master->revision());
 $check($localizedItem->use==='2.344000'&&$localizedItem->rasio_ng==='1.050000','Manual BOM entry must store comma decimals exactly.');
 $commaValues=['part_no_fg_erp'=>'COMMA-FG','part_no_erp'=>'COMMA-MAT','source'=>'IMPORT','supplier_raw'=>'CHECK-SUPPLIER','model_code'=>chr(194).chr(160),'snp'=>'25','use'=>'2,344','rasio_ng'=>'1,05'];
 $commaBatch=$imports->preview('BOM',['create_masters'=>true],$workbook(array_keys(ExcelHeaderMapper::BOM),[array_map(fn($field)=>$commaValues[$field]??null,array_values(ExcelHeaderMapper::BOM))]));
 $check($commaBatch->status==='preview','Excel BOM import must accept comma decimal text and blank model codes.');
 $imports->commit($commaBatch);$commaItem=BomItem::currentMaster()->where('part_no_fg_erp','COMMA-FG')->firstOrFail();
 $check($commaItem->use==='2.344000'&&$commaItem->rasio_ng==='1.050000'&&$commaItem->model_code===null,'Excel BOM import must normalize decimal commas and optional nonbreaking spaces.');
 $legacyItem=BomItem::currentMaster()->where('part_fg_id',$legacyFg->id)->firstOrFail();
 $legacyUpdated=$manual->save(['bom_id'=>$legacyItem->id,'part_no_fg_erp'=>'LEGACY-FG','part_no_erp'=>'LEGACY-MAT','source'=>'LOCAL','use'=>'9'],$master->revision());
 $check($legacyUpdated->unit_raw==='PCS' && $legacyUpdated->unit_id===$unit->id,'Editing an existing material must retain its unit without requiring a UNIT input.');
 $missing=$requirements->calculate($cycle,'LOCAL');
 $check(!$missing['issues'],'An unused inactive FG must not generate missing demand warnings.');
 $manual->deactivate(BomItem::currentMaster()->where('part_fg_id',$fgB->id)->firstOrFail(),$master->revision());
 $missing=$requirements->calculate($cycle,'LOCAL');
 $check((bool)array_filter($missing['issues'],fn($issue)=>str_contains($issue['message'],'FG-B')&&$issue['severity']==='error'),'Removing the last active BOM for an ordered FG must appear as a demand error.');
 $check($conversion->coverage($cycle,$periodIds)['unmatched']->all()===['FG-B'],'Conversion must flag an ordered FG after its last active BOM is removed.');
 $reject(fn()=>app(CalculationService::class)->run($cycle,'LOCAL','SO'),'Incomplete BOM coverage must block new calculation snapshots.');
 $check($run->items()->pluck('values','id')->all()===$snapshot,'Deactivating master BOM must preserve existing snapshot values.');

 // Force a commit-time reference failure after the first row has been written.
 $rollback=$imports->preview('BOM',['create_masters'=>true],$workbook(array_keys(ExcelHeaderMapper::BOM),[$bomRow('ROLLBACK-FG','ROLLBACK-MAT','LOCAL','1'),$bomRow('FG-A','MAT-L2','LOCAL','1')]));
 $revision=$master->revision();$mat2->update(['is_active'=>false]);
 $reject(fn()=>$imports->commit($rollback),'Commit-time failure must reject the complete batch.');
 $check(!PartFg::where('part_no_fg_erp','ROLLBACK-FG')->exists() && $master->revision()===$revision && $rollback->fresh()->status==='preview','Failed BOM commit must roll back references, versions and revision.');
 $mat2->update(['is_active'=>true]);

 $role=new App\Models\Role(['name'=>'Admin']);$role->setRelation('permissions',collect(['dashboard.view','master.view','master.manage','import.view','import.manage','planning.view','calculation.view','forecast.view','report.view','audit.view'])->map(fn($name)=>new App\Models\Permission(['name'=>$name])));$user->setRelation('roles',collect([$role]));
 view()->share('errors',new Illuminate\Support\ViewErrorBag);
 $request=Illuminate\Http\Request::create('/bom');$app->instance('request',$request);
 $bomController=app(App\Http\Controllers\BomController::class);$exports=app(App\Services\ReportExportService::class);
 $active=BomItem::currentMaster()->first();
 foreach([$bomController->index($request,$exports),$bomController->create(),$bomController->edit($active),$bomController->show($active),view('master.bom.preview',['data'=>$manualData,'old'=>null,'fields'=>$manualData,'token'=>(string)Illuminate\Support\Str::uuid()]),view('master.bom.preview',['data'=>null,'old'=>$active,'fields'=>[],'token'=>(string)Illuminate\Support\Str::uuid()])] as $view)$check(strlen($view->render())>0,'Master BOM pages must render without cycle data.');
 $importController=app(App\Http\Controllers\BomImportController::class);
 foreach([$importController->index(),$importController->show($update->fresh()),$importController->show($rollback->fresh()),$importController->show($legacyBatch->fresh()),$importController->history($request),app(App\Http\Controllers\DashboardController::class)($request,$requirements)] as $view)$check(strlen($view->render())>0,'Import and dashboard pages must render global and historical BOM batches.');
 $requestRules=App\Http\Requests\ImportPreviewRequest::create('/imports/bom/preview','POST');$route=new Illuminate\Routing\Route('POST','imports/bom/preview',fn()=>null);$route->name('imports.bom.preview');$requestRules->setRouteResolver(fn()=>$route);
 $check(!isset($requestRules->rules()['base_month'])&&!isset($requestRules->rules()['mode']),'BOM HTTP validation must not require period or mode.');
 $manualRules=(new App\Http\Requests\BomRequest)->rules();
 $check(!isset($manualRules['part_fg_id'])&&!isset($manualRules['material_id'])&&!isset($manualRules['unit_id'])&&isset($manualRules['part_no_fg_erp'],$manualRules['part_no_erp']),'Manual BOM validation must accept raw codes without requiring pre-existing master IDs or units.');
 $check(Illuminate\Support\Facades\Validator::make($manualData,$manualRules)->passes(),'The 16-column manual payload must pass HTTP field validation without any master IDs or unit fields.');
 $bomRequest=new class extends App\Http\Requests\BomRequest { public function normalizeNumbers(): void { $this->prepareForValidation(); } };
 $bomRequest->initialize([],$localizedData);$bomRequest->setMethod('POST');$bomRequest->normalizeNumbers();
 $check($bomRequest->input('use')==='2.344'&&$bomRequest->input('rasio_ng')==='1.05'&&Illuminate\Support\Facades\Validator::make($bomRequest->all(),$manualRules)->passes(),'Manual HTTP validation must normalize comma decimals before numeric validation.');
 $manualForm=$bomController->create()->render();$dom=new DOMDocument;@$dom->loadHTML($manualForm);$xpath=new DOMXPath($dom);$fieldNames=[];
 foreach($xpath->query('//form[@action="'.route('bom.preview').'"]//input[not(@type="hidden")]|//form[@action="'.route('bom.preview').'"]//select') as $field)$fieldNames[]=$field->getAttribute('name');
 $check($fieldNames===array_values(ExcelHeaderMapper::BOM),'Manual form must display exactly the 16 BOM fields in the requested order.');
 $soController=app(App\Http\Controllers\SoImportController::class);
 $soPage=$soController->index()->render();$soDom=new DOMDocument;@$soDom->loadHTML($soPage);$soXpath=new DOMXPath($soDom);
 $check($soXpath->query('//form[@data-import-form and @data-default-single-month]//input[@type="month"]')->item(0)?->getAttribute('name')==='base_month','SO import must present the forecast month first.');
 $check($soXpath->query('//form[@data-import-form]//fieldset[@data-upload-fields and @disabled]')->length===1,'SO upload must remain locked before choosing the forecast month and cycle.');
 $soRoute=new Illuminate\Routing\Route('POST','imports/so/preview',fn()=>null);$soRoute->name('imports.so.preview');
 $soRequest=new class extends App\Http\Requests\ImportPreviewRequest { public function normalizeMonth(): void { $this->prepareForValidation(); } };
 $soRequest->initialize([],['base_month'=>'2027-01']);$soRequest->setMethod('POST');$soRequest->setRouteResolver(fn()=>$soRoute);$soRequest->normalizeMonth();
 $monthRules=array_intersect_key($soRequest->rules(),['base_month'=>true,'end_month'=>true]);
 $check($soRequest->input('end_month')==='2027-01'&&Illuminate\Support\Facades\Validator::make($soRequest->all(),$monthRules)->passes(),'SO HTTP validation must accept a single forecast month and default its end month.');
 $check(Illuminate\Support\Facades\Validator::make([],$monthRules)->fails(),'SO HTTP validation must require a forecast month.');
 $reject(fn()=>$soController->template(Illuminate\Http\Request::create('/imports/so/template'),app(App\Services\PlanningPeriodService::class),$exports),'SO template must require choosing a forecast month.');
 foreach([['2027-01',null,['Jan-27']],['2026-12','2027-01',['Dec-26','Jan-27']]] as [$base,$end,$labels]) {
  $query=['base_month'=>$base];if($end!==null)$query['end_month']=$end;
  $response=$soController->template(Illuminate\Http\Request::create('/imports/so/template','GET',$query),app(App\Services\PlanningPeriodService::class),$exports);
  ob_start();$response->sendContent();$binary=ob_get_clean();$path=$temp.'/so-template-'.(++$fixture).'.xlsx';file_put_contents($path,$binary);
  $book=PhpOffice\PhpSpreadsheet\IOFactory::load($path);$sheet=$book->getActiveSheet();$last=$sheet->getHighestDataColumn();
  $headers=$sheet->rangeToArray('A1:'.$last.'1',null,false,false)[0];
  $check($headers===[...$expectedSoHeaders,...$labels],'SO template must contain the seven identity columns followed by the selected month quantities, including across years.');$book->disconnectWorksheets();
 }
 foreach([$importController->template(Illuminate\Http\Request::create('/imports/bom/template'),app(App\Services\PlanningPeriodService::class),$exports),$bomController->index(Illuminate\Http\Request::create('/bom?export=1'),$exports)] as $response) {
  ob_start();$response->sendContent();$binary=ob_get_clean();$path=$temp.'/export-'.(++$fixture).'.xlsx';file_put_contents($path,$binary);
  $book=PhpOffice\PhpSpreadsheet\IOFactory::load($path);$sheet=$book->getActiveSheet();
  $headers=$sheet->rangeToArray('A1:P1',null,false,false)[0];
  $check($sheet->getHighestDataColumn()==='P' && $headers===$expectedHeaders,'Master BOM templates and exports must contain exactly the requested 16 columns in order.');
  if($sheet->getHighestDataRow()>1)$check($sheet->getCell('O2')->getDataType()==='n','Exported USE must remain numeric in the new column position.');
  $book->disconnectWorksheets();
 }
 $conversionController=app(App\Http\Controllers\BomConversionController::class);
 $conversionRequest=Illuminate\Http\Request::create('/bom-conversion','GET',['cycle'=>$cycle->id]);
 $conversionRoute=new Illuminate\Routing\Route('GET','bom-conversion',fn()=>null);$conversionRoute->name('bom-conversion.index');
 $conversionRoute->bind($conversionRequest);$conversionRequest->setRouteResolver(fn()=>$conversionRoute);$app->instance('request',$conversionRequest);
 $conversionView=$conversionController->index($conversionRequest,$conversion,$exports);$conversionPage=$conversionView->render();
 $check($conversionView->getData()['rows']->total()===3&&$conversionView->getData()['summary']===['fg'=>1,'materials'=>3],'Conversion summary and pagination must count each matching BOM relation once.');
 $check(str_contains($conversionPage,'Kebutuhan material = qty SO')&&str_contains($conversionPage,'MAT-L1')&&str_contains($conversionPage,'FG-B'),'Conversion page must render material quantities and unmatched FG notices.');
 $conversionDom=new DOMDocument;@$conversionDom->loadHTML($conversionPage);$conversionXpath=new DOMXPath($conversionDom);
 $tableHeaders=[];foreach($conversionXpath->query('//*[@data-bom-conversion-table]//thead//th') as $cell)$tableHeaders[]=trim($cell->textContent);
 $check($tableHeaders===[...$expectedHeaders,'Nov-26','Dec-26'],'Conversion table must contain exactly the sixteen BOM columns followed by one result column per forecast month.');
 $check($conversionXpath->query('//a[contains(@class,"nav-link") and @aria-current="page" and contains(text(),"BOM Conversion")]')->length===1,'The BOM Conversion sidebar link must be visible and active.');
 $check($conversionXpath->query('//select[@name="cycle" and @data-cycle-reload]')->length===1,'Changing the conversion cycle must use the existing reload behavior that clears the old month filter.');
 $emptyRequest=Illuminate\Http\Request::create('/bom-conversion','GET',['cycle'=>$legacyCycle->id]);$app->instance('request',$emptyRequest);
 $emptyView=$conversionController->index($emptyRequest,$conversion,$exports);
 $check($emptyView->getData()['rows']->isEmpty()&&str_contains($emptyView->render(),'Belum ada hasil konversi'),'A cycle without committed SO must render an empty conversion state.');
 try {
  $conversionController->index(Illuminate\Http\Request::create('/bom-conversion','GET',['cycle'=>$cycle->id,'period'=>$futurePeriod->id]),$conversion,$exports);
  throw new RuntimeException('A month from another cycle must be rejected.');
 }catch(Symfony\Component\HttpKernel\Exception\HttpException $e){$check($e->getStatusCode()===422,'A month from another cycle must be rejected.');}
 $reject(fn()=>$conversionController->index(Illuminate\Http\Request::create('/bom-conversion','GET',['cycle'=>$cycle->id,'source'=>'INVALID']),$conversion,$exports),'Conversion must validate source filters.');
 $exportRequest=Illuminate\Http\Request::create('/bom-conversion','GET',['cycle'=>$cycle->id,'period'=>$dec->id,'source'=>'LOCAL','q'=>'MAT-L2','page'=>999,'export'=>1]);$app->instance('request',$exportRequest);
 $response=$conversionController->index($exportRequest,$conversion,$exports);ob_start();$response->sendContent();$binary=ob_get_clean();
 $exportPath=$temp.'/bom-conversion.xlsx';file_put_contents($exportPath,$binary);$book=PhpOffice\PhpSpreadsheet\IOFactory::load($exportPath);$sheet=$book->getActiveSheet();
 $exportHeaders=[...$expectedHeaders,'Dec-26'];
 $check($sheet->getHighestDataColumn()==='Q'&&$sheet->rangeToArray('A1:Q1',null,false,false)[0]===$exportHeaders,'Conversion export must contain exactly the sixteen BOM headers and selected month result columns.');
 $check($sheet->getHighestDataRow()===2&&$sheet->getCell('L2')->getValue()==='MAT-L2','Export must honor source, month and BOM search filters and combine matching SO destinations on one row.');
 $check($sheet->getCell('F2')->getDataType()==='s'&&$sheet->getCell('O2')->getDataType()==='n'&&$sheet->getCell('Q2')->getDataType()==='n'&&(float)$sheet->getCell('Q2')->getValue()===5.0,'Export must retain ERP codes as text and preserve numeric USE and total converted demand.');
 $book->disconnectWorksheets();
 $horizonLabels=['Oct-26','Nov-26','Dec-26','Jan-27','Feb-27'];
 $horizon=$imports->commit($imports->preview('SO',['mode'=>'new','cycle_name'=>'Conversion horizon','base_month'=>'2026-10','end_month'=>'2027-02','create_masters'=>true],$workbook([...$expectedSoHeaders,...$horizonLabels],[$soRow('FG-A','A',[1000,1100,1200,1000,1150])])));
 $horizonRequest=Illuminate\Http\Request::create('/bom-conversion','GET',['cycle'=>$horizon->planning_cycle_id]);$app->instance('request',$horizonRequest);
 $horizonPage=$conversionController->index($horizonRequest,$conversion,$exports)->render();$horizonDom=new DOMDocument;@$horizonDom->loadHTML($horizonPage);$horizonXpath=new DOMXPath($horizonDom);$horizonHeaders=[];
 foreach($horizonXpath->query('//*[@data-bom-conversion-table]//thead//th') as $cell)$horizonHeaders[]=trim($cell->textContent);
 $check($horizonHeaders===[...$expectedHeaders,...$horizonLabels],'Conversion must display the requested sixteen BOM columns followed by Oct-26 through Feb-27 in order.');
 $horizonExport=Illuminate\Http\Request::create('/bom-conversion','GET',['cycle'=>$horizon->planning_cycle_id,'export'=>1]);$app->instance('request',$horizonExport);
 $response=$conversionController->index($horizonExport,$conversion,$exports);ob_start();$response->sendContent();$binary=ob_get_clean();$horizonPath=$temp.'/conversion-horizon.xlsx';file_put_contents($horizonPath,$binary);
 $book=PhpOffice\PhpSpreadsheet\IOFactory::load($horizonPath);$sheet=$book->getActiveSheet();
 $check($sheet->getHighestDataColumn()==='U'&&$sheet->rangeToArray('A1:U1',null,false,false)[0]===[...$expectedHeaders,...$horizonLabels]&&$sheet->getHighestDataRow()===4,'Full-horizon Excel must match the table layout and keep one row per active BOM relation.');
 $horizonValues=[];foreach($sheet->rangeToArray('A2:U4',null,false,false) as $values)$horizonValues[$values[11]]=array_map('floatval',array_slice($values,16));
 $check($horizonValues['MAT-L2']===[500.0,550.0,600.0,500.0,575.0]&&$horizonValues['MAT-I']===[3000.0,3300.0,3600.0,3000.0,3450.0],'Each forecast column must contain the material quantity calculated with that BOM row USE.');
 $book->disconnectWorksheets();
 $app->instance('request',$conversionRequest);
 $check(str_contains($soController->show($so->fresh())->render(),'Lihat BOM Conversion'),'A committed SO batch must link directly to conversion for its planning cycle.');
 $httpKernel=$app->make(Illuminate\Contracts\Http\Kernel::class);
 $httpPage=$httpKernel->handle(Illuminate\Http\Request::create('/bom-conversion','GET',['cycle'=>$cycle->id]));
 $check($httpPage->getStatusCode()===200,'An import viewer must be able to open the conversion HTTP route.');
 $httpExport=$httpKernel->handle(Illuminate\Http\Request::create('/bom-conversion','GET',['cycle'=>$cycle->id,'export'=>1]));
 $check($httpExport->getStatusCode()===200&&str_contains($httpExport->headers->get('Content-Disposition'),'bom-conversion'),'An import viewer must be able to download conversion Excel through the HTTP route.');
 auth()->logout();auth()->forgetGuards();
 $guest=$httpKernel->handle(Illuminate\Http\Request::create('/bom-conversion'));
 $check($guest->getStatusCode()===302&&str_contains($guest->headers->get('Location'),'login'),'Conversion must require authentication.');
 $denied=new User(['name'=>'Denied','is_active'=>true]);$denied->setRelation('roles',collect());auth()->guard('web')->setUser($denied);
 foreach([[],['export'=>1]] as $query)$check($httpKernel->handle(Illuminate\Http\Request::create('/bom-conversion','GET',$query))->getStatusCode()===403,'Conversion and export must require import.view permission.');
 echo "PASS: $checks checks; SQLite :memory: only, no operational database changes.\n";
} catch(Throwable $e) {
 fwrite(STDERR,get_class($e).': '.$e->getMessage()."\n".$e->getTraceAsString()."\n");$failed=true;
} finally {
 foreach(glob($temp.'/imports/*')?:[] as $path)unlink($path);
 foreach(glob($temp.'/*')?:[] as $path)if(is_file($path))unlink($path);
 if(is_dir($temp.'/imports'))rmdir($temp.'/imports');
 rmdir($temp);
}
exit(empty($failed)?0:1);
