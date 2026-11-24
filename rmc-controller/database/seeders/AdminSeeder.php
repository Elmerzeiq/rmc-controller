<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use RuntimeException;

class AdminSeeder extends Seeder
{
    public function run(): void
    {
        $created = DB::transaction(function () {
            // Share the admin membership lock with the user management screen.
            $role = Role::where('name', 'Admin')->lockForUpdate()->firstOrFail();
            if (User::whereHas('roles', fn ($query) => $query->where('roles.id', $role->id))->exists()) {
                return false;
            }

            $data = [
                'name' => config('rmc.admin_name'),
                'email' => config('rmc.admin_email'),
                'password' => config('rmc.admin_password'),
            ];
            $validator = Validator::make($data, [
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'string', 'email', 'max:255'],
                'password' => ['required', 'string', Password::min(12)->mixedCase()->numbers()],
            ], [
                'name.required' => 'Isi RMC_ADMIN_NAME.',
                'email.required' => 'Isi RMC_ADMIN_EMAIL.',
                'email.email' => 'RMC_ADMIN_EMAIL harus berupa email yang valid.',
                'password.required' => 'Isi RMC_ADMIN_PASSWORD.',
            ]);
            if ($validator->fails()) {
                throw new RuntimeException('Admin awal belum dibuat. Periksa RMC_ADMIN_NAME, RMC_ADMIN_EMAIL, dan RMC_ADMIN_PASSWORD di .env. '.
                    'Password minimal 12 karakter dengan huruf besar, huruf kecil, dan angka. '.$validator->errors()->first());
            }
            if (User::where('email', $data['email'])->exists()) {
                throw new RuntimeException('RMC_ADMIN_EMAIL sudah dipakai akun non-admin. Pilih email admin awal yang lain.');
            }
            $user = User::create([...$data, 'is_active' => true]);
            $user->roles()->attach($role->id);

            return true;
        }, 3);

        $this->command?->info($created
            ? 'Satu admin awal dibuat dari konfigurasi .env. Password tidak ditampilkan.'
            : 'Admin sudah tersedia. Akun dan password yang ada dipertahankan.');
    }
}
