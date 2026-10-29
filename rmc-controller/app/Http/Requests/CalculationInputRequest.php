<?php
namespace App\Http\Requests;
use App\Models\{PlanningCycle,PlanningPeriod};
use Illuminate\Validation\Rule;
class CalculationInputRequest extends BaseRequest {
 public function authorize(): bool { return (bool)$this->user()?->hasPermission('calculation.manage'); }
 public function rules(): array {
  $cycle=PlanningCycle::find($this->input('planning_cycle_id'));$period=PlanningPeriod::find($this->input('planning_period_id'));
  $base=$cycle&&$period&&$period->month->equalTo($cycle->base_month);
  $number=['required','numeric','min:0','max:999999999999','decimal:0,6'];
  return ['planning_cycle_id'=>['required',Rule::exists('planning_cycles','id')->where('is_active',true)],
   'planning_period_id'=>['required',Rule::exists('planning_periods','id')->where('planning_cycle_id',$this->input('planning_cycle_id'))],
   'material_id'=>['required',Rule::exists('materials','id')->where('is_active',true)],'supplier_id'=>['nullable',Rule::exists('suppliers','id')->where('is_active',true)],
   'initial_po_before'=>$base?$number:['prohibited'],'po'=>$number,'add'=>$number,'wh1'=>$number,'wh2'=>$number,'basis'=>['required',Rule::in(['SO','BOM','MARKETING'])]];
 }
}

