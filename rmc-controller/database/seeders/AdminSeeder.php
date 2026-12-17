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
    // Initial credentials are configured here, not in .env.
    public const INITIAL_ADMIN = [
        'name' => 'Administrator',
        'email' => 'admin@rmc.local',
        'password' => 'RmcA7!bb1c776caec5b40fd257d35c',
    ];

    protected function credentials(): array
    {
        return self::INITIAL_ADMIN;
    }

    public function run(): void
    {
        $created = DB::transaction(function () {
            // Share the admin membership lock with the user management screen.
            $role = Role::where('name', 'Admin')->lockForUpdate()->firstOrFail();
            if (User::whereHas('roles', fn ($query) => $query->where('roles.id', $role->id))->exists()) {
                return false;
            }

            $data = $this->credentials();
            $validator = Validator::make($data, [
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'string', 'email', 'max:255'],
                'password' => ['required', 'string', Password::min(12)->mixedCase()->numbers()],
            ], [
                'name.required' => 'Isi nama admin di AdminSeeder.',
                'email.required' => 'Isi email admin di AdminSeeder.',
                'email.email' => 'email admin di AdminSeeder harus berupa email yang valid.',
                'password.required' => 'Isi password admin di AdminSeeder.',
            ]);
            if ($validator->fails()) {
                throw new RuntimeException('Admin awal belum dibuat. Periksa nama admin di AdminSeeder, email admin di AdminSeeder, dan password admin di AdminSeeder di AdminSeeder. '.
                    'Password minimal 12 karakter dengan huruf besar, huruf kecil, dan angka. '.$validator->errors()->first());
            }
            if (User::where('email', $data['email'])->exists()) {
                throw new RuntimeException('email admin di AdminSeeder sudah dipakai akun non-admin. Pilih email admin awal yang lain.');
            }
            $user = User::create([...$data, 'is_active' => true]);
            $user->roles()->attach($role->id);

            return true;
        }, 3);

        $this->command?->info($created
            ? 'Satu admin awal dibuat dari AdminSeeder. Password tidak ditampilkan.'
            : 'Admin sudah tersedia. Akun dan password yang ada dipertahankan.');
    }
}
