<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
abstract class DomainModel extends Model {
 public function scopeActive(Builder $query): Builder { return $query->where('is_active', true); }
 public function scopeCurrent(Builder $query): Builder { return $query->whereNull('superseded_at'); }
 public function scopeSource(Builder $query, string $source): Builder { return $query->where('source', $source); }
 public function scopeSearch(Builder $query, ?string $term, array $columns): Builder {
  return $query->when($term, fn ($q) => $q->where(function ($sub) use ($term,$columns) {
   foreach($columns as $column) $sub->orWhere($column,'like','%'.addcslashes($term,'%_\\').'%');
  }));
 }
}

