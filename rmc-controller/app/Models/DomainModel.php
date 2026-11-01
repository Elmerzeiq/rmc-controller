<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

abstract class DomainModel extends Model
{
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeCurrent(Builder $query): Builder
    {
        return $query->whereNull('superseded_at');
    }

    public function scopeSource(Builder $query, string $source): Builder
    {
        return $query->where('source', $source);
    }

    /**
     * @param  list<string>  $columns
     */
    public function scopeSearch(Builder $query, ?string $term, array $columns): Builder
    {
        return $query->when(
            $term,
            fn ($query) => $query->where(function ($searchQuery) use ($term, $columns) {
                foreach ($columns as $column) {
                    $searchQuery->orWhere($column, 'like', '%'.addcslashes($term, '%_\\').'%');
                }
            }),
        );
    }
}
