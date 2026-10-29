<?php
namespace App\Services;
use App\Models\{PlanningCycle,CalculationInput,WarehouseStock,Warehouse,CalculationRun,Material};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
class CalculationService {
 public function __construct(private MaterialRequirementService $requirements,private PoBeforeRollForwardService $roll,private AuditLogService $audit) {}
 public function formulas(array $input): array {
  foreach(['wh1','wh2','so_plan','po','add','po_before'] as $key)if(!isset($input[$key]))throw new \InvalidArgumentException("Input $key belum lengkap.");
  $scale=12;
  $stock=bcadd($input['wh1'],$input['wh2'],$scale);
  $balance=bcsub($stock,$input['so_plan'],$scale);
  $total=bcadd($input['po'],$input['add'],$scale);
  $estimate=bcadd($total,$balance,$scale);
  $day=bcdiv($input['so_plan'],'21',$scale);
  return [...$input,'total_stock_end'=>$stock,'balance'=>$balance,'total'=>$total,'estimasi_stock_end'=>$estimate,'use_day'=>$day,
   'level_stock_day'=>bccomp($day,'0',$scale)===0?'0':bcdiv($estimate,$day,$scale),
   'presentase'=>bccomp($input['po_before'],'0',$scale)===0?'0':bcmul(bcdiv(bcsub($input['so_plan'],$input['po_before'],$scale),$input['po_before'],$scale),'100',$scale)];
 }
 public function build(PlanningCycle $cycle,string $source,string $basis='SO',array $overrides=[]): array {
  $demand=$this->requirements->calculate($cycle,$source,$basis); $periods=$demand['periods'];
  $inputs=CalculationInput::with('supplier')->where('planning_cycle_id',$cycle->id)->source($source)->get()->keyBy(fn($x)=>$x->material_id.':'.$x->planning_period_id);
  $stocks=WarehouseStock::with('warehouse')->where('planning_cycle_id',$cycle->id)->source($source)->get()->groupBy(fn($x)=>$x->material_id.':'.$x->planning_period_id);
  $rows=[]; $missing=[]; $issues=$demand['issues'];
  foreach($demand['materials'] as $material) {
   $previous=null; $previousPeriod=null; $previousMonth=null;
   foreach($periods as $period) {
    $key=$material->id.':'.$period->id; $model=$inputs->get($key);
    $input=isset($overrides[$key])?$overrides[$key]:$model?->toArray();
    $wh=[]; foreach($stocks->get($key,collect()) as $stock)$wh[$stock->warehouse->warehouse_code]=$stock->quantity;
    if(isset($overrides[$key]))$wh=['WH1'=>$input['wh1'],'WH2'=>$input['wh2']];
    $base=$period->month->equalTo($cycle->base_month);
    $roll=$this->roll->resolve($base,$previous,$input['initial_po_before']??null,$previousPeriod);
    $errors=[];
    if(!$input)$errors[]='PO, ADD dan stok belum diisi.';
    if(!isset($wh['WH1'],$wh['WH2']))$errors[]='Stok WH1 / WH2 belum lengkap.';
    if($roll['error'])$errors[]=$roll['error'];
    if(!$base && (!$previousMonth||!$previousMonth->addMonth()->equalTo($period->month)))$errors[]='Periode tidak berurutan.';
    $month=$period->month->format('Y-m-d');
    $demandErrors=[];
    foreach($issues as $issue)if($issue['severity']==='error'&&($issue['period']===null||$issue['period']===$month))$demandErrors[]=$issue['message'];
    $errors=[...$errors,...$demandErrors];
    // An explicitly zero demand is allowed for an unused material, only with complete source coverage.
    $plan=$demandErrors?null:($demand['requirements'][$period->id][$material->id]??'0');
    $values=$errors?null:$this->formulas(['so_plan'=>$plan,'wh1'=>$wh['WH1'],'wh2'=>$wh['WH2'],'po'=>$input['po'],'add'=>$input['add'],'po_before'=>$roll['value']]);
    $rows[$material->id][$period->id]=['material'=>$material,'period'=>$period,'input'=>$input,'supplier'=>$model?->supplier,'po_before'=>$roll['value'],'origin'=>$roll['origin'],'origin_period_id'=>$roll['period_id'],'values'=>$values,'errors'=>array_values(array_unique($errors)),'so_plan'=>$plan];
    if($errors)$missing[]=$material->part_no_erp.' / '.$period->month->format('M Y').': '.implode(' ',$errors);
    // Roll-forward depends on operational TOTAL, regardless of demand availability.
    $previous=$input&&isset($input['po'],$input['add'])&&(!$roll['error'])?['total'=>bcadd($input['po'],$input['add'],12)]:null;
    $previousPeriod=$period->id;$previousMonth=$period->month;
   }
  }
  return [...$demand,'rows'=>$rows,'missing'=>$missing,'source'=>$source,'basis'=>$basis];
 }
 public function previewInput(PlanningCycle $cycle,string $source,string $basis,array $data): array {
  $period=$cycle->periods()->findOrFail($data['planning_period_id']);
  $before=$this->build($cycle,$source,$basis);
  if(!isset($before['rows'][$data['material_id']][$period->id]))throw ValidationException::withMessages(['material_id'=>'Material tidak ditemukan pada BOM aktif di siklus/source ini.']);
  $row=$before['rows'][$data['material_id']][$period->id];
  if(!$period->month->equalTo($cycle->base_month)&&$row['po_before']===null)throw ValidationException::withMessages(['initial_po_before'=>'Lengkapi PO/ADD mulai Base Month sebelum mengisi bulan ini.']);
  $after=$this->build($cycle,$source,$basis,[$data['material_id'].':'.$period->id=>$data]);
  $affected=[]; foreach($after['rows'][$data['material_id']] as $id=>$new)if($new['period']->month->gte($period->month))$affected[]=['before'=>$before['rows'][$data['material_id']][$id],'after'=>$new];
  $previousInput=$row['input']??[];
  $previousInput['wh1']=$row['values']['wh1']??null;$previousInput['wh2']=$row['values']['wh2']??null;
  $supplierNames=['before'=>$row['supplier']?->supplier_name,'after'=>empty($data['supplier_id'])?null:\App\Models\Supplier::find($data['supplier_id'])?->supplier_name];
  return ['affected'=>$affected,'revision'=>$cycle->revision,'cycle'=>$cycle,'material'=>$row['material'],'data'=>$data,'source'=>$source,'basis'=>$basis,'previousInput'=>$previousInput,'supplierNames'=>$supplierNames];
 }
 public function commitInput(PlanningCycle $cycle,string $source,string $basis,array $data,int $revision): void {
  DB::transaction(function ()use($cycle,$source,$basis,$data,$revision) {
   $cycle=PlanningCycle::lockForUpdate()->findOrFail($cycle->id);
   if((int)$cycle->revision!==$revision)throw ValidationException::withMessages(['input'=>'Data berubah sejak preview. Ulangi preview.']);
   $preview=$this->previewInput($cycle,$source,$basis,$data);
   $key=['planning_cycle_id'=>$cycle->id,'planning_period_id'=>$data['planning_period_id'],'material_id'=>$data['material_id'],'source'=>$source];
   $old=CalculationInput::where($key)->first();
   $before=$old?->toArray();
   $input=CalculationInput::updateOrCreate($key,[...collect($data)->only(['initial_po_before','po','add','supplier_id'])->all(),'updated_by'=>auth()->id()]);
   foreach(['WH1'=>'wh1','WH2'=>'wh2'] as $code=>$field) {
    $warehouse=Warehouse::active()->where('warehouse_code',$code)->firstOrFail();
    WarehouseStock::updateOrCreate([...$key,'warehouse_id'=>$warehouse->id],['quantity'=>$data[$field]]);
   }
   $cycle->increment('revision');
   $this->audit->record('calculation.input',$input,$before,[...$input->toArray(),'wh1'=>$data['wh1'],'wh2'=>$data['wh2'],'affected_periods'=>array_map(fn($a)=>$a['after']['period']->month->format('Y-m-d'),$preview['affected'])]);
  },3);
 }
 public function run(PlanningCycle $cycle,string $source,string $basis): CalculationRun {
  return DB::transaction(function ()use($cycle,$source,$basis) {
   $cycle=PlanningCycle::lockForUpdate()->findOrFail($cycle->id);
   $result=$this->build($cycle,$source,$basis);
   if(!$result['materials']->count())throw ValidationException::withMessages(['run'=>'Belum ada material untuk SOURCE ini.']);
   if($result['missing'])throw ValidationException::withMessages(['run'=>['Kalkulasi snapshot diblokir: lengkapi input dan masalah data.',...array_slice($result['missing'],0,12)]]);
   $run=CalculationRun::create(['planning_cycle_id'=>$cycle->id,'user_id'=>auth()->id(),'source'=>$source,'demand_basis'=>$basis,'cycle_revision'=>$cycle->revision,'warnings'=>$result['issues'],'formula_version'=>['version'=>1,'working_days'=>21,'rasio_ng_applied'=>false,'zero_denominator'=>0,'percent_unit'=>'percentage_points']]);
   foreach($result['rows'] as $periodRows)foreach($periodRows as $r)$run->items()->create(['planning_period_id'=>$r['period']->id,'material_id'=>$r['material']->id,'supplier_id'=>$r['input']['supplier_id']??null,'po_before_origin'=>$r['origin'],'po_before_period_id'=>$r['origin_period_id'],'values'=>$r['values']]);
   $this->audit->record('calculation.run',$run,null,['source'=>$source,'basis'=>$basis,'revision'=>$cycle->revision]); return $run;
  });
 }
}

