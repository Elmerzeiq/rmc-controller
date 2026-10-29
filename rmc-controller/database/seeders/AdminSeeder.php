<?php
namespace Database\Seeders;
use Illuminate\Database\Seeder;
use App\Models\{User,Role};
class AdminSeeder extends Seeder {
 public function run(): void {
  $password=config('rmc.admin_password');
  if(!$password){$this->command?->warn('Akun admin belum dibuat. Jalankan php artisan rmc:admin atau isi RMC_ADMIN_PASSWORD di .env.');return;}
  if(strlen($password)<12)throw new \RuntimeException('RMC_ADMIN_PASSWORD minimal 12 karakter.');
  $user=User::firstOrCreate(['email'=>config('rmc.admin_email')],['name'=>config('rmc.admin_name'),'password'=>$password,'is_active'=>true]);
  if($user->wasRecentlyCreated)$user->roles()->attach(Role::where('name','Admin')->firstOrFail());
 }
}

