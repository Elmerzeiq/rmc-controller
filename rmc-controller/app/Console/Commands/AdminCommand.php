<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class AdminCommand extends Command
{
    protected $signature = 'rmc:admin {--email=} {--name=}';

    protected $description = 'Buat atau reset admin dengan password interaktif (tidak dicetak).';

    public function handle(): int
    {
        $email = $this->option('email') ?: $this->ask('Email admin');
        $name = $this->option('name') ?: $this->ask('Nama admin', 'Administrator');
        $password = $this->secret('Password baru (minimal 12 karakter, huruf besar/kecil dan angka)');
        $confirmation = $this->secret('Ulangi password');
        $validator = Validator::make(
            ['email' => $email, 'name' => $name, 'password' => $password, 'password_confirmation' => $confirmation],
            [
                'email' => 'required|email|max:255',
                'name' => 'required|string|max:255',
                'password' => ['required', 'confirmed', Password::min(12)->mixedCase()->numbers()],
            ],
        );
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }
        DB::transaction(function () use ($email, $name, $password) {
            $user = User::updateOrCreate(
                ['email' => $email],
                ['name' => $name, 'password' => $password, 'is_active' => true],
            );
            $user->roles()->syncWithoutDetaching([Role::where('name', 'Admin')->firstOrFail()->id]);
            app(AuditLogService::class)->record('admin.console', $user, null, ['email' => $email]);
        });
        $this->info('Admin tersimpan. Password tidak dicetak atau dicatat pada audit.');

        return self::SUCCESS;
    }
}
