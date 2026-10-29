<?php
namespace App\Http\Requests;
class CalculationCommitRequest extends BaseRequest {
 public function authorize(): bool { return (bool)$this->user()?->hasPermission('calculation.manage'); }
 public function rules(): array { return ['token'=>['required','uuid'],'confirmed'=>['accepted']]; }
}

