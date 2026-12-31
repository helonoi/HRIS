<?php

// Baru berisi aturan yang dipakai halaman login, pemasangan login dua langkah, profil, dan peran. Aturan lain masih
// tampil dalam bahasa Inggris. Folder ini juga menampung perbaikan terjemahan Filament, di vendor/.

return [
    'current_password' => 'Kata sandi salah.',
    'email' => ':Attribute harus berupa alamat email yang sah.',
    'in' => ':Attribute yang dipilih tidak terdaftar.',
    'max' => [
        'string' => ':Attribute maksimal :max karakter.',
    ],
    'min' => [
        'string' => ':Attribute minimal :min karakter.',
    ],
    'required' => ':Attribute wajib diisi.',
    'required_without' => ':Attribute wajib diisi bila :values kosong.',
    'same' => ':Attribute harus sama dengan :other.',
    'string' => ':Attribute harus berupa teks.',
    'unique' => ':Attribute sudah dipakai.',
];
