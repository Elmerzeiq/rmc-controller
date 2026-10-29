<?php
namespace App\Http\Requests;
use Illuminate\Validation\Rule;
class MasterRequest extends BaseRequest {
 public function authorize(): bool { return (bool) $this->user()?->hasPermission('master.manage'); }
 public function rules(): array {
  $key=explode('.',$this->route()->getName())[0]; $config=config("masters.$key");
  $model='App\\Models\\'.$config['model']; $bound=collect($this->route()->parameters())->first();
  $id=is_object($bound)?$bound->id:null; $table=(new $model)->getTable(); $rules=[];
  foreach($config['fields'] as $field=>[$label,$type,$required]) {
   $rules[$field]=[$required?'required':'nullable'];
   if($type==='number') $rules[$field]=[...$rules[$field],'numeric','min:0','max:999999999999','decimal:0,6'];
   elseif($type==='unit') $rules[$field]=[...$rules[$field],Rule::exists('units','id')->where('is_active',true)];
   else $rules[$field]=[...$rules[$field],'string','max:'.($type==='textarea'?2000:255)];
   if($field===$config['code'] || $field==='supplier_code') $rules[$field][]=Rule::unique($table,$field)->ignore($id);
  }
  $rules['is_active']=['required','boolean']; return $rules;
 }
 public function attributes(): array {
  $key=explode('.',$this->route()->getName())[0];
  return collect(config("masters.$key.fields",[]))->map(fn ($f)=>$f[0])->all();
 }
 protected function prepareForValidation(): void {
  foreach($this->all() as $key=>$value) if(is_string($value)) $this->merge([$key=>trim($value)]);
 }
}

