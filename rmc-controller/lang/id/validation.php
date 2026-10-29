<?php
return [
 'accepted'=>':attribute harus disetujui.','required'=>':attribute wajib diisi.','required_if'=>':attribute wajib diisi untuk pilihan ini.','required_unless'=>':attribute wajib diisi kecuali :other bernilai :values.',
 'string'=>':attribute harus berupa teks.','email'=>'Format :attribute tidak valid.','unique'=>':attribute sudah dipakai.','exists'=>':attribute tidak ditemukan atau tidak aktif.','numeric'=>':attribute harus berupa angka.',
 'integer'=>':attribute harus berupa bilangan bulat.','decimal'=>':attribute maksimal 6 angka desimal.','boolean'=>':attribute harus berupa pilihan yang valid.','array'=>':attribute harus berupa daftar.','in'=>'Pilihan :attribute tidak valid.','distinct'=>':attribute tidak boleh duplikat.',
 'confirmed'=>'Konfirmasi :attribute tidak cocok.','date_format'=>'Format :attribute harus :format.','after_or_equal'=>':attribute harus sama atau setelah :date.',
 'prohibited'=>':attribute tidak boleh diisi pada kondisi ini.','prohibited_if'=>':attribute tidak boleh diisi untuk pilihan ini.',
 'file'=>':attribute harus berupa berkas.','uploaded'=>':attribute gagal diunggah. Periksa batas upload PHP.','mimes'=>':attribute harus berupa file :values.','extensions'=>'Ekstensi :attribute harus :values.','uuid'=>':attribute tidak valid atau preview telah kedaluwarsa.',
 'min'=>['numeric'=>':attribute minimal :min.','string'=>':attribute minimal :min karakter.','array'=>':attribute minimal :min pilihan.','file'=>':attribute minimal :min KB.'],
 'max'=>['numeric'=>':attribute maksimal :max.','string'=>':attribute maksimal :max karakter.','array'=>':attribute maksimal :max pilihan.','file'=>':attribute maksimal :max KB.'],
 'password'=>['mixed'=>':attribute harus berisi huruf besar dan kecil.','numbers'=>':attribute harus berisi angka.','letters'=>':attribute harus berisi huruf.'],
 'attributes'=>['name'=>'Nama','email'=>'Email','password'=>'Password','roles'=>'Role','permissions'=>'Permission','planning_cycle_id'=>'Planning cycle','planning_period_id'=>'Periode','base_month'=>'Base Month','end_month'=>'Bulan akhir','file'=>'File Excel','confirmed'=>'Konfirmasi','initial_po_before'=>'PO BEFORE awal','po'=>'PO bulan berjalan','add'=>'ADD','wh1'=>'Stok WH 1','wh2'=>'Stok WH 2','quantity'=>'Kuantitas','source'=>'SOURCE','part_fg_id'=>'FG ERP','material_id'=>'Material','supplier_id'=>'Supplier','unit_id'=>'UNIT','mode'=>'Mode import','cycle_name'=>'Nama siklus'],
];

