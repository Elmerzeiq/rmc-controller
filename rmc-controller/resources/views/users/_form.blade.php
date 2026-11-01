<div class="row g-4">
    <div class="col-lg-7">
        <x-card title="Informasi akun">
            <x-form.input name="name" label="Nama" :value="$user->name" required maxlength="255" />
            <x-form.input name="email" type="email" label="Email" :value="$user->email" required maxlength="255" />
            <div class="row">
                <div class="col-md-6">
                    <x-form.input
                        name="password"
                        label="Password"
                        type="password"
                        :required="!$user->exists"
                        autocomplete="new-password"
                        :help="$user->exists ? 'Kosongkan untuk mempertahankan password.' : 'Minimal 12 karakter, huruf besar/kecil, dan angka.'"
                    />
                </div>
                <div class="col-md-6">
                    <x-form.input
                        name="password_confirmation"
                        label="Ulangi password"
                        type="password"
                        :required="!$user->exists"
                        autocomplete="new-password"
                    />
                </div>
            </div>
            <x-form.select
                name="is_active"
                label="Status akun"
                :options="[1 => 'Aktif', 0 => 'Nonaktif']"
                :value="$user->exists ? (int) $user->is_active : 1"
                :placeholder="null"
                required
            />
            <div class="mb-4">
                <label class="form-label">
                    Role akses
                    <span class="text-danger">*</span>
                </label>
                @foreach ($roles as $role)
                    <div class="form-check mb-2">
                        <input
                            type="checkbox"
                            class="form-check-input"
                            id="role_{{ $role->id }}"
                            name="roles[]"
                            value="{{ $role->id }}"
                            @checked(in_array($role->id, old('roles', $user->exists ? $user->roles->pluck('id')->all() : [])))
                        />
                        <label class="form-check-label small" for="role_{{ $role->id }}">{{ $role->name }}</label>
                    </div>
                @endforeach
            </div>
            <button class="btn btn-primary" type="submit">Simpan pengguna</button>
            <a class="btn btn-light" href="{{ route('users.index') }}">Batal</a>
        </x-card>
    </div>
    <div class="col-lg-5">
        <div class="panel-note">
            Hak akses berlaku pada backend dan tampilan. Hanya Admin yang dapat mengelola akun atau role. Minimal satu
            Admin aktif selalu dipertahankan. Password disimpan dengan hashing Laravel.
        </div>
    </div>
</div>
