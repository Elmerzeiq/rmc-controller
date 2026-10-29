<?php
namespace App\Http\Controllers;
use App\Http\Requests\{StoreMaterialRequest,UpdateMaterialRequest};
class MaterialController extends MasterController {
 protected string $key='materials';
 public function store(StoreMaterialRequest $request) { return $this->persist($request->validated()); }
 public function update(UpdateMaterialRequest $request, $record) { return $this->persist($request->validated(),$record); }
}

