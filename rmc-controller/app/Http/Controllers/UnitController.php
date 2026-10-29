<?php
namespace App\Http\Controllers;
use App\Http\Requests\{StoreUnitRequest,UpdateUnitRequest};
class UnitController extends MasterController {
 protected string $key='units';
 public function store(StoreUnitRequest $request) { return $this->persist($request->validated()); }
 public function update(UpdateUnitRequest $request, $record) { return $this->persist($request->validated(),$record); }
}

