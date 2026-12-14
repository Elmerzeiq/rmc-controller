<?php

namespace App\Http\Controllers;

use App\Http\Requests\UserRequest;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AuditLogService;
use App\Services\UserPasswordService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $users = User::with(['roles', 'warehouse'])
            ->when(
                $request->filled('q'),
                fn ($q) => $q->where(
                    fn ($q) => $q
                        ->where('name', 'like', '%'.$request->q.'%')
                        ->orWhere('email', 'like', '%'.$request->q.'%'),
                ),
            )
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return view('users.index', compact('users'));
    }

    public function create()
    {
        return view('users.create', ['user' => new User, 'roles' => Role::all(),
            'warehouses' => Warehouse::where('is_active', true)->orderBy('code')->get()]);
    }

    public function edit(User $user)
    {
        $user->load('roles');

        return view('users.edit', ['user' => $user, 'roles' => Role::all(),
            'warehouses' => Warehouse::where('is_active', true)->orWhere('id', $user->warehouse_id)->orderBy('code')->get()]);
    }

    public function show(User $user)
    {
        $user->load(['roles.permissions', 'warehouse']);

        return view('users.show', compact('user'));
    }

    public function store(UserRequest $request)
    {
        return $this->save($request);
    }

    public function update(UserRequest $request, User $user)
    {
        return $this->save($request, $user);
    }

    private function save(UserRequest $request, ?User $user = null)
    {
        $user = DB::transaction(function () use ($request, $user) {
            // Serialize administrator membership edits, including last-admin checks.
            Role::where('name', 'Admin')->lockForUpdate()->firstOrFail();
            $data = $request->validated();
            $before = $user?->load('roles')->toArray();
            $roles = Role::whereIn('id', $data['roles'])->get();
            if (! $roles->contains('name', 'Warehouse')) {
                $data['warehouse_id'] = null;
            }
            if ($user && $user->hasRole('Admin') && (! $data['is_active'] || ! $roles->contains('name', 'Admin'))) {
                if (
                    ! User::whereKeyNot($user->id)
                        ->where('is_active', true)
                        ->whereHas('roles', fn ($q) => $q->where('name', 'Admin'))
                        ->exists()
                ) {
                    throw ValidationException::withMessages([
                        'roles' => 'Minimal satu Admin aktif harus dipertahankan.',
                    ]);
                }
            }
            $attributes = collect($data)
                ->except(['roles', 'password_confirmation'])
                ->all();
            if (empty($attributes['password'])) {
                unset($attributes['password']);
            }
            $user ??= new User;
            if ($before && ! empty($attributes['password'])) {
                unset($attributes['password']);
                $user->fill($attributes)->save();
                app(UserPasswordService::class)->reset($user, $data['password']);
            } else {
                $user->fill($attributes)->save();
            }
            $user->roles()->sync($data['roles']);
            $user->unsetRelation('roles');
            app(AuditLogService::class)->record(
                $before ? 'user.update' : 'user.create',
                $user,
                $before,
                $user->load('roles')->toArray(),
            );

            return $user;
        });

        return redirect()->route('users.show', $user)->with('success', 'Pengguna berhasil disimpan.');
    }
}
