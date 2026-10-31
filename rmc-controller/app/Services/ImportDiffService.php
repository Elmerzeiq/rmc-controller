<?php
namespace App\Services;
use App\Models\{SalesOrderQuantity,BomPeriodValue,ForecastMarketing};
class ImportDiffService {
 public function identity(string $type,array $values): string {
  $keys=match($type){'SO'=>['customer_code','destination','erp_no','part_no','model_code'],'BOM'=>['part_no_fg_erp','part_no_erp','source','supplier_raw'],default=>['part_no_fg_erp']};
  return hash('sha256',json_encode(array_map(fn($k)=>$values[$k]??null,$keys),JSON_UNESCAPED_UNICODE));
 }
 public function existing(string $type,int $cycle,array $months): array {
  $items=match($type) {
   'SO'=>SalesOrderQuantity::current()->with(['row','period'])->whereHas('row',fn($q)=>$q->where('planning_cycle_id',$cycle))->whereHas('period',fn($q)=>$q->whereIn('month',$months))->get(),
   'BOM'=>BomPeriodValue::current()->with(['item','period'])->whereHas('item',fn($q)=>$q->where('planning_cycle_id',$cycle))->whereHas('period',fn($q)=>$q->whereIn('month',$months))->get(),
   default=>ForecastMarketing::current()->with(['partFg','period'])->where('planning_cycle_id',$cycle)->whereHas('period',fn($q)=>$q->whereIn('month',$months))->get()
  };
  $map=[];
  foreach($items as $item) {
   $row=match($type){'SO'=>$item->row->toArray(),'BOM'=>$item->item->toArray(),default=>['part_no_fg_erp'=>$item->partFg->part_no_fg_erp]};
   $key=$this->identity($type,$row); $month=$item->period->month->format('Y-m-d');
   $map[$key]['identity']=array_intersect_key($row,array_flip(['erp_no','customer_code','destination','part_no_fg_erp','part_no_erp','source','supplier_raw']));
   $map[$key]['months'][$month]=$type==='BOM'?['quantity'=>$item->material_requirement,'forecast'=>$item->forecast_fg,'use'=>$item->item->use]:['quantity'=>$type==='SO'?bcadd($map[$key]['months'][$month]['quantity']??'0',$item->quantity,6):$item->quantity];
  }
  return $map;
 }
}

