<?php

namespace App\Http\Controllers;

use App\Http\Requests\CategoryRequest;
use App\Models\Category;
use App\Services\CategoryManagementService;
use Illuminate\Http\Request;

class CategoryController extends Controller
{
    public function index(Request $request)
    {
        $table = $this->masterTableOptions($request, ['name']);
        $request->validate(['q' => 'nullable|string|max:100']);
        $categories = Category::query()->search($request->input('q'), ['name'])
            ->orderBy($table['sort'], $table['direction'])->orderBy('id')->paginate($table['perPage'])->withQueryString();

        return view('master.categories.index', compact('categories'));
    }

    public function create()
    {
        return view('master.categories.create', ['category' => new Category]);
    }

    public function store(CategoryRequest $request, CategoryManagementService $service)
    {
        $service->save($request->validated());

        return redirect()->route('categories.index')->with('success', 'Kategori berhasil ditambahkan.');
    }

    public function edit(Category $category)
    {
        return view('master.categories.edit', compact('category'));
    }

    public function update(CategoryRequest $request, Category $category, CategoryManagementService $service)
    {
        $service->save($request->validated(), $category);

        return redirect()->route('categories.index')->with('success', 'Kategori berhasil diperbarui.');
    }

    public function destroy(Request $request, Category $category, CategoryManagementService $service)
    {
        $request->validate(['confirmed' => ['required', 'accepted']]);
        $service->delete($category);

        return redirect()->route('categories.index')->with('success', 'Kategori berhasil dihapus.');
    }
}
