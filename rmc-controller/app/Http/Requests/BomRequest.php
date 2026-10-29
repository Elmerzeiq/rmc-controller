<?php
namespace App\Http\Requests;
use Illuminate\Validation\Rule;
use App\Models\PlanningCycle;
class BomRequest extends BaseRequest {
 public function authorize(): bool { return (bool)$this->user()?->hasPermission('master.manage'); }
 public function rules(): array {
  $rules=['bom_id'=>['nullable','integer','exists:bom_items,id'],'planning_cycle_id'=>['required',Rule::exists('planning_cycles','id')->where('is_active',true)],
   'part_fg_id'=>['required',Rule::exists('part_fgs','id')->where('is_active',true)],'material_id'=>['required',Rule::exists('materials','id')->where('is_active',true)],
   'supplier_id'=>['nullable',Rule::exists('suppliers','id')->where('is_active',true)],'unit_id'=>['required',Rule::exists('units','id')->where('is_active',true)],'source'=>['required',Rule::in(['LOCAL','IMPORT'])],
   'use'=>['required','numeric','min:0','max:999999999999','decimal:0,6'],'snp'=>['nullable','numeric','min:0','max:999999999999','decimal:0,6'],'rasio_ng'=>['nullable','numeric','min:0','max:999999999999','decimal:0,6'],'months'=>['required','array']];
  foreach(['no','div','customer','model_name','model_code','part_no_fg','validasi_so','status','category','part_no_old'] as $field)$rules[$field]=['nullable','string','max:255'];
  $cycle=PlanningCycle::find($this->input('planning_cycle_id'));
  if($cycle)foreach($cycle->periods as $p) {
   $rules["months.$p->id.forecast"]=['required','numeric','min:0','max:999999999999','decimal:0,6'];
   $rules["months.$p->id.quantity"]=['required','numeric','min:0','max:999999999999','decimal:0,6'];
  }
  return $rules;
 }
}

