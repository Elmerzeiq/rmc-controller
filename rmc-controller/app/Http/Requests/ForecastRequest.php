<?php
namespace App\Http\Requests;
use Illuminate\Validation\Rule;
class ForecastRequest extends BaseRequest {
 public function authorize(): bool { return (bool)$this->user()?->hasPermission('forecast.manage'); }
 public function rules(): array { return ['planning_cycle_id'=>['required',Rule::exists('planning_cycles','id')->where('is_active',true)],'planning_period_id'=>['required',Rule::exists('planning_periods','id')->where('planning_cycle_id',$this->input('planning_cycle_id'))],'part_fg_id'=>['required',Rule::exists('part_fgs','id')->where('is_active',true)],'quantity'=>['required','numeric','min:0','max:999999999999','decimal:0,6']]; }
}

