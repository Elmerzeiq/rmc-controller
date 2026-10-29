<?php
namespace App\Http\Controllers;
use App\Http\Requests\{StoreWarehouseRequest,UpdateWarehouseRequest};
class WarehouseController extends MasterController {
 protected string $key='warehouses';
 public function store(StoreWarehouseRequest $request) { return $this->persist($request->validated()); }
 public function update(UpdateWarehouseRequest $request, $record) { return $this->persist($request->validated(),$record); }
}

