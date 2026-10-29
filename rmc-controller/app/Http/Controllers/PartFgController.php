<?php
namespace App\Http\Controllers;
use App\Http\Requests\{StorePartFgRequest,UpdatePartFgRequest};
class PartFgController extends MasterController {
 protected string $key='part_fgs';
 public function store(StorePartFgRequest $request) { return $this->persist($request->validated()); }
 public function update(UpdatePartFgRequest $request, $record) { return $this->persist($request->validated(),$record); }
}

