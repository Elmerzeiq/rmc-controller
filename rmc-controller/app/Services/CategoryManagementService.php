<?php

namespace App\Services;

use App\Models\Category;
use Illuminate\Support\Facades\DB;

class CategoryManagementService
{
    public function save(array $data, ?Category $category = null): Category
    {
        return app(PlanningLockService::class)->masters(
            fn () => DB::transaction(function () use ($data, $category) {
                $category = $category ? Category::lockForUpdate()->findOrFail($category->id) : new Category;
                $before = $category->exists ? $category->toArray() : null;
                $category->fill(['name' => mb_strtoupper(trim($data['name']))])->save();
                app(AuditLogService::class)->record($before ? 'category.update' : 'category.create', $category, $before, $category->toArray());

                return $category;
            }, 3),
        );
    }

    public function delete(Category $category): void
    {
        app(PlanningLockService::class)->masters(
            fn () => DB::transaction(function () use ($category) {
                $category = Category::lockForUpdate()->findOrFail($category->id);
                $before = $category->toArray();
                $category->delete();
                app(AuditLogService::class)->record('category.delete', $category, $before, null);
            }, 3),
        );
    }
}
