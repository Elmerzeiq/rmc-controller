<?php
namespace App\Models;
class Permission extends DomainModel {
 protected $table = 'permissions';
 protected $fillable = ['name','label'];
 protected function casts(): array { return []; }
 public function roles() { return $this->belongsToMany(Role::class); }
}

